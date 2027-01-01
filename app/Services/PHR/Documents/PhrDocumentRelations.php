<?php

namespace App\Services\PHR\Documents;

use App\Models\PhrDocument;
use App\Models\PhrDocumentRelation;
use App\Models\PhrPatient;
use App\Services\AgentApi\AgentRecordChangeRecorder;
use App\Support\PHR\PhrClinicalNote;
use App\Support\PHR\PhrRowLock;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A document's addendum or amendment link (phr#409), FHIR relatesTo: one per
 * document, to the document it appends to or replaces.
 *
 * A link names a document of the same patient, never the document itself, and
 * never closes a loop. A source reference no document answers to is kept with
 * no target (`related_reference`) rather than guessed, and resolved once the
 * document it names arrives.
 *
 * A link is a row of its own, so changing only it may change none of the document's
 * columns, and within one second fire no event: each change is recorded here, where it
 * is made, as one change of the document in the connected-app change log (#476).
 *
 * The loop check reads other documents' links, so two requests linking A to B and B to
 * A at once could each pass it and together close a loop (#473). Every link write of a
 * patient therefore runs under that patient's row lock, and walks the chain only once it
 * holds it. Relation writes are rare, so serializing them per patient costs little. A
 * caller that locks the document as well takes lock() first: patient, then document, the
 * order a purge and a native restore take.
 */
final class PhrDocumentRelations
{
    /**
     * Link `$document` to `$relatedDocumentId` (a person's or an agent's choice),
     * or remove its link with null. Returns whether anything changed.
     *
     * @param  array{document_id: int, relation: string}|null  $relatesTo
     */
    public function set(PhrDocument $document, ?array $relatesTo): bool
    {
        return $this->serialized($document, fn (): bool => $this->recorder()->around($document, fn (): bool => $this->write($document, $relatesTo)));
    }

    /**
     * Take the lock every link write of a patient holds (the patient's row, or the row of
     * the patient `$of` belongs to), inside the caller's transaction. A caller that then
     * locks the document itself calls this first.
     */
    public function lock(PhrPatient|PhrDocument $of): void
    {
        if ($of instanceof PhrDocument) {
            PhrRowLock::parent($of, 'patient');

            return;
        }
        PhrRowLock::refresh($of);
    }

    /** @param  array{document_id: int, relation: string}|null  $relatesTo */
    private function write(PhrDocument $document, ?array $relatesTo): bool
    {
        $current = self::currentRelation((int) $document->id);
        if ($relatesTo === null) {
            if ($current === null) {
                return false;
            }
            $current->delete();

            return true;
        }

        $targetId = $relatesTo['document_id'];
        $relation = PhrClinicalNote::relation($relatesTo['relation']) ?? throw new UnprocessableEntityHttpException('relates_to.relation must be appends or replaces.');
        $this->assertLinkable($document, $targetId);
        if ($current !== null && $current->related_document_id === $targetId && $current->relation === $relation && $current->related_reference === null) {
            return false;
        }

        PhrDocumentRelation::query()->updateOrCreate(
            ['document_id' => $document->id],
            ['patient_id' => $document->patient_id, 'related_document_id' => $targetId, 'related_reference' => null, 'relation' => $relation],
        );

        return true;
    }

    /**
     * Record what an import read: a relation to the document a source reference
     * names, resolved through `$targetId` when PHR holds it. Returns whether
     * anything changed. An unusable relation code leaves the document unlinked.
     */
    public function setFromSource(PhrDocument $document, string $relation, string $reference, ?int $targetId): bool
    {
        return $this->serialized($document, fn (): bool => $this->recorder()->around($document, fn (): bool => $this->writeFromSource($document, $relation, $reference, $targetId)));
    }

    private function writeFromSource(PhrDocument $document, string $relation, string $reference, ?int $targetId): bool
    {
        $relation = PhrClinicalNote::relation($relation);
        if ($relation === null) {
            return false;
        }
        if ($targetId !== null && ! $this->linkable($document, $targetId)) {
            $targetId = null;
        }
        $reference = mb_substr($reference, 0, 255);
        $current = self::currentRelation((int) $document->id);
        if ($current !== null && $current->relation === $relation && $current->related_reference === $reference
            && ($targetId === null || $current->related_document_id === $targetId)) {
            // Unchanged, or resolved earlier and not contradicted now.
            return false;
        }

        PhrDocumentRelation::query()->updateOrCreate(
            ['document_id' => $document->id],
            ['patient_id' => $document->patient_id, 'related_document_id' => $targetId, 'related_reference' => $reference, 'relation' => $relation],
        );

        return true;
    }

    /**
     * Resolve the patient's kept source references that name a document by this
     * import identity. Returns how many were resolved.
     *
     * @param  callable(string, PhrDocument): ?string  $externalIdFor  the external_id a source reference names, or null
     */
    public function resolvePending(int $patientId, string $importSource, callable $externalIdFor): int
    {
        return DB::transaction(function () use ($patientId, $importSource, $externalIdFor): int {
            // The patient's lock is this transaction's first read: on MariaDB/MySQL a plain read
            // first would fix a REPEATABLE READ snapshot from before another request's link
            // committed, and the walk below would still see the old graph.
            $patient = PhrPatient::query()->whereKey($patientId)->lockForUpdate()->first();
            if (! $patient instanceof PhrPatient) {
                return 0;
            }
            $this->lock($patient);

            return $this->resolvePendingLocked($patientId, $importSource, $externalIdFor);
        });
    }

    /** @param  callable(string, PhrDocument): ?string  $externalIdFor */
    private function resolvePendingLocked(int $patientId, string $importSource, callable $externalIdFor): int
    {
        $resolved = 0;
        $pending = PhrDocumentRelation::query()->where('patient_id', $patientId)->whereNull('related_document_id')->whereNotNull('related_reference')
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($pending as $relation) {
            $document = PhrDocument::query()->where('patient_id', $patientId)->where('import_source', $importSource)->find($relation->document_id);
            if (! $document instanceof PhrDocument) {
                continue;
            }
            $externalId = $externalIdFor((string) $relation->related_reference, $document);
            if ($externalId === null) {
                continue;
            }
            $target = PhrDocument::query()->where('patient_id', $patientId)->where('import_source', $importSource)->where('external_id', $externalId)->value('id');
            if ($target === null || ! $this->linkable($document, (int) $target)) {
                continue;
            }
            $this->recorder()->around($document, static function () use ($relation, $target, $document): void {
                $relation->update(['related_document_id' => (int) $target]);
                // The link is the document's: a client syncing on updated_at sees it resolve.
                $document->touch();
            });
            $resolved++;
        }

        return $resolved;
    }

    /**
     * The link as the API shows it.
     *
     * @return array{document_id: int|null, relation: string, reference: string|null}|null
     */
    public static function payload(PhrDocument $document): ?array
    {
        $relation = self::relationOf($document);
        if (! $relation instanceof PhrDocumentRelation) {
            return null;
        }

        return [
            'document_id' => $relation->related_document_id,
            'relation' => $relation->relation,
            'reference' => $relation->related_reference,
        ];
    }

    /**
     * The link as part of the document's version (phr#430): the link is its own
     * row, so a link-only change leaves the document's columns, and within one
     * second its updated_at, as they were. Null for a document with no link.
     *
     * @return array{id: int, related_document_id: int|null, related_reference: string|null, relation: string}|null
     */
    public static function versionState(PhrDocument $document): ?array
    {
        $relation = self::relationOf($document);
        if (! $relation instanceof PhrDocumentRelation) {
            return null;
        }

        return [
            // The row, so removing a link and adding the same one again is a change too.
            'id' => (int) $relation->id,
            'related_document_id' => $relation->related_document_id,
            'related_reference' => $relation->related_reference,
            'relation' => $relation->relation,
        ];
    }

    /**
     * Run a link write of `$document` under its patient's lock, in a transaction of its
     * own when the caller holds none.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    private function serialized(PhrDocument $document, Closure $write): mixed
    {
        return DB::transaction(function () use ($document, $write): mixed {
            $this->lock($document);

            return $write();
        });
    }

    /** Resolved when used: the recorder is per request, this service may outlive one. */
    private function recorder(): AgentRecordChangeRecorder
    {
        return app(AgentRecordChangeRecorder::class);
    }

    private static function relationOf(PhrDocument $document): ?PhrDocumentRelation
    {
        if ($document->relationLoaded('relatesTo')) {
            return $document->relatesTo;
        }

        return $document->getKey() === null ? null : $document->relatesTo()->first();
    }

    private function assertLinkable(PhrDocument $document, int $targetId): void
    {
        if (! $this->linkable($document, $targetId)) {
            throw new UnprocessableEntityHttpException('relates_to.document_id must name another document of this patient that does not already relate to this one.');
        }
    }

    /**
     * Whether `$document` may link to `$targetId`: another document of the patient whose
     * chain does not lead back to it. Read under the patient's lock (serialized()), so no
     * other link write of the patient can change the chain between this walk and the write.
     */
    private function linkable(PhrDocument $document, int $targetId): bool
    {
        if ($targetId === (int) $document->id) {
            return false;
        }
        // Locked by key, so a delete of the target cannot pass between this check and the link.
        if (PhrDocument::query()->where('patient_id', $document->patient_id)->whereKey($targetId)->lockForUpdate()->first(['id']) === null) {
            return false;
        }

        // Walk the target's chain: a link back to this document would close a loop. Every
        // document is visited once, so a chain of any length is walked to its end, and a loop
        // already stored (written before #473, or by hand) ends the walk instead of repeating.
        // A chain that runs into such a loop is refused too: nothing new is built on it.
        $seen = [(int) $document->id => true];
        $next = $targetId;
        while ($next !== null) {
            if (isset($seen[$next])) {
                return false;
            }
            $seen[$next] = true;
            $related = self::currentRelation($next)?->related_document_id;
            $next = $related === null ? null : (int) $related;
        }

        return true;
    }

    /**
     * A document's relation row as last committed, read with a lock. The patient's lock
     * serializes every link write, but on MariaDB/MySQL a plain read inside a transaction
     * returns that transaction's REPEATABLE READ snapshot, which a caller's earlier read
     * may have fixed before the lock was taken. A locking read always sees the latest
     * committed row, so the loop check and the write decide on the graph as it now is.
     */
    public static function currentRelation(int $documentId): ?PhrDocumentRelation
    {
        return self::currentRelationQuery($documentId)->first();
    }

    /** @return Builder<PhrDocumentRelation> */
    public static function currentRelationQuery(int $documentId): Builder
    {
        return PhrDocumentRelation::query()->where('document_id', $documentId)->lockForUpdate();
    }
}

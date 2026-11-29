<?php

namespace App\Services\PHR\Records;

use App\Models\PhrDocument;
use App\Models\PhrHealthLog;
use App\Models\PhrHealthLogEntry;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrMedicationFillEvidence;
use App\Models\PhrPatient;
use App\Services\PHR\Fills\MedicationFillMedicationLinker;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use App\Support\PHR\PhrDeletedRecordRetention;
use App\Support\PHR\PhrDeletionCascade;
use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\PhrRowLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Brings back a soft-deleted record (#468), for an agent (records.restore) or a person who
 * can edit the patient (the Deleted records page). Every type changes.list follows can be
 * restored.
 *
 * A restore undoes the delete and nothing else: the record's links were never removed, so
 * they count again; it returns pending review, as any change a person has not approved;
 * it reappears in every read, and changes.list reports it as an upsert again (its
 * updated_at moves). What its delete took with it comes back with it, and nothing
 * else: a health log's entries deleted with it, and the medication a fill alone kept
 * alive, each recorded as part of that deletion by its deletion_id (#476);
 * PhrDeletionCascade has the fallback for a deletion made before deletion_id existed. An
 * EOB's claim linking runs again, as for a new import, and the fills a person linked to
 * it show the link again.
 *
 * It is refused, with a reason and with nothing changed, when it would break a rule a
 * standing record now relies on: a health log name since reused, an import identity or a
 * file now held by another record, an entry whose log is itself deleted. It is refused as
 * well (`purged`) once the record was deleted longer ago than the deleted-record retention
 * window (#469): it is then removed for good, or about to be. A record already
 * standing answers unchanged whatever version arrives, so a retried restore settles.
 */
final readonly class PhrRecordRestoreService
{
    public function __construct(
        private AgentClinicalRecordVersion $versions,
        private MedicationFillMedicationLinker $medicationLinker,
    ) {}

    /**
     * @param  string|null  $expectedVersion  the tombstone's version; null only for a person's restore from a page
     */
    public function restore(PhrPatient $patient, string $resourceType, int $recordId, ?string $expectedVersion): RecordRestoreResult
    {
        abort_unless(in_array($resourceType, AgentRecordSearchCatalog::ids(), true), 404);
        /** @var class-string<Model> $modelClass */
        $modelClass = AgentRecordSearchCatalog::definition($resourceType)['model'];

        return DB::transaction(function () use ($patient, $resourceType, $recordId, $expectedVersion, $modelClass): RecordRestoreResult {
            if ($resourceType === 'health-log-entries') {
                $this->lockEntryLog($patient, $recordId);
            }
            // The row is deleted, which PhrRowLock refuses by design, so it is locked by key here.
            /** @var Model|null $record */
            $record = $modelClass::query()
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->where('patient_id', $patient->id)
                ->lockForUpdate()
                ->find($recordId);
            if ($record === null) {
                $this->refuseIfPurged($patient, $resourceType, $recordId);
                abort(404);
            }

            if ($record->getAttribute('deleted_at') === null) {
                return new RecordRestoreResult(RecordRestoreResult::UNCHANGED, $resourceType, $record, $this->versions->for($record));
            }
            if (PhrDeletedRecordRetention::isDue($record->getRawOriginal('deleted_at'))) {
                throw new RecordRestoreRefused(RecordRestoreRefused::PURGED, sprintf(
                    'This record was deleted more than %d days ago and is being permanently removed; it can no longer be restored.',
                    PhrDeletedRecordRetention::days(),
                ));
            }
            if ($expectedVersion !== null && ! hash_equals($this->versions->tombstone($resourceType, $record), $expectedVersion)) {
                throw new ConflictHttpException('The record changed; read its tombstone from changes.list and retry with its current version.');
            }
            $this->refuseConflicts($patient, $resourceType, $record);

            $deletedAt = $record->getRawOriginal('deleted_at');
            $deletionId = $record->getRawOriginal('deletion_id');
            $deletionId = is_string($deletionId) && $deletionId !== '' ? $deletionId : null;
            if (AgentRecordSearchCatalog::definition($resourceType)['review'] !== []) {
                $record->setAttribute('review_status', PhrReviewStatus::PENDING);
            }
            abort_unless(method_exists($record, 'restore'), 404);
            try {
                $record->restore();
            } catch (UniqueConstraintViolationException) {
                // A log of the same name was created since the check above (the unique index holds it).
                throw new RecordRestoreRefused(RecordRestoreRefused::NAME_RESERVED, 'Another health log of this patient now has this name. Rename or delete that log first.');
            }

            $restoredWith = match (true) {
                $record instanceof PhrHealthLog => $this->restoreEntries($record, (string) $deletedAt, $deletionId),
                $record instanceof PhrMedicationFill => $this->restoreMedication($patient, $record, (string) $deletedAt, $deletionId),
                default => [],
            };
            if ($resourceType === 'eobs') {
                $this->touchLinkedFills($record);
            }
            $record->refresh();

            return new RecordRestoreResult(RecordRestoreResult::RESTORED, $resourceType, $record, $this->versions->for($record), $restoredWith);
        }, 3);
    }

    /**
     * A record the deleted-record purge removed for good (#469) is refused with when and why,
     * rather than answered as if it never existed.
     */
    private function refuseIfPurged(PhrPatient $patient, string $resourceType, int $recordId): void
    {
        $purged = DB::table('phr_purged_records')->where('patient_id', $patient->id)
            ->where('resource_type', $resourceType)->where('record_id', $recordId)->first(['deleted_at', 'purged_at']);
        if ($purged === null) {
            return;
        }

        throw new RecordRestoreRefused(RecordRestoreRefused::PURGED, sprintf(
            'This record was permanently removed on %s, once it had been deleted longer than deleted records are kept; it cannot be restored.',
            Carbon::parse((string) $purged->purged_at)->toDateString(),
        ));
    }

    /**
     * An entry's log is locked before the entry, the order every log and entry write takes
     * (PhrRowLock): a log being deleted meanwhile cannot leave a restored entry inside it.
     */
    private function lockEntryLog(PhrPatient $patient, int $entryId): void
    {
        $entry = PhrHealthLogEntry::withTrashed()->where('patient_id', $patient->id)->find($entryId);
        if ($entry === null) {
            return;
        }
        try {
            PhrRowLock::parent($entry, 'healthLog');
        } catch (ModelNotFoundException) {
            throw new RecordRestoreRefused(RecordRestoreRefused::PARENT_DELETED, 'This entry\'s health log is deleted. Restore the log, which brings back the entries deleted with it.');
        }
    }

    private function refuseConflicts(PhrPatient $patient, string $resourceType, Model $record): void
    {
        if ($record instanceof PhrHealthLog) {
            $taken = PhrHealthLog::query()->where('patient_id', $patient->id)->where('name', $record->name)->whereKeyNot($record->getKey())->exists();
            if ($taken) {
                throw new RecordRestoreRefused(RecordRestoreRefused::NAME_RESERVED, 'Another health log of this patient now has this name. Rename or delete that log first.');
            }
        }
        $importSource = $record->getAttribute('import_source');
        $externalId = $record->getAttribute('external_id');
        if (is_string($importSource) && $importSource !== '' && $externalId !== null && $externalId !== '') {
            $taken = $record->newQuery()->where('patient_id', $patient->id)->where('import_source', $importSource)
                ->where('external_id', $externalId)->whereKeyNot($record->getKey())->exists();
            if ($taken) {
                throw new RecordRestoreRefused(RecordRestoreRefused::EXTERNAL_ID_TAKEN, 'Another record of this patient now holds this record\'s import identity.');
            }
        }
        if ($record instanceof PhrDocument && is_string($importSource) && $importSource !== '' && is_string($record->file_hash) && $record->file_hash !== '') {
            $duplicate = PhrDocument::query()->where('patient_id', $patient->id)->where('import_source', $importSource)
                ->where('file_hash', $record->file_hash)->whereKeyNot($record->getKey())->exists();
            if ($duplicate) {
                throw new RecordRestoreRefused(RecordRestoreRefused::DUPLICATE_FILE, 'This patient already has this file as another document from the same source.');
            }
        }
    }

    /**
     * The entries deleted with the log (PhrHealthLog gives them the log's deletion_id). An
     * entry deleted on its own, before the log or in the same second, stays deleted.
     *
     * @return list<array{resource_type: string, id: int}>
     */
    private function restoreEntries(PhrHealthLog $log, string $deletedAt, ?string $deletionId): array
    {
        $ids = PhrDeletionCascade::members(PhrHealthLogEntry::withTrashed()->where('health_log_id', $log->id)->whereNotNull('deleted_at'), 'phr_health_log_entries', $deletionId, $deletedAt)
            ->orderBy('id')->pluck('id')->all();
        foreach (array_chunk($ids, 500) as $chunk) {
            PhrHealthLogEntry::withTrashed()->whereIn('id', $chunk)->update(['deleted_at' => null, 'deletion_id' => null, 'updated_at' => now()]);
        }

        return array_map(static fn (mixed $id): array => ['resource_type' => 'health-log-entries', 'id' => (int) $id], $ids);
    }

    /**
     * The medication the fill's delete released (it holds the fill's deletion_id) comes back
     * with it; a medication someone deleted on its own is not revived, and the fill is linked
     * the way a new fill is.
     *
     * @return list<array{resource_type: string, id: int}>
     */
    private function restoreMedication(PhrPatient $patient, PhrMedicationFill $fill, string $deletedAt, ?string $deletionId): array
    {
        if ($fill->medication_id === null) {
            return [];
        }
        // A deleted row, so locked by key here: PhrRowLock refuses deleted rows.
        $medication = PhrMedication::withTrashed()->where('patient_id', $patient->id)->lockForUpdate()->find($fill->medication_id);
        if ($medication === null || $medication->getAttribute('deleted_at') === null) {
            return [];
        }
        if (PhrDeletionCascade::isMember($medication, $deletionId, $deletedAt) && $medication->import_source === MedicationFillMedicationLinker::IMPORT_SOURCE) {
            $medication->setAttribute('review_status', PhrReviewStatus::PENDING);
            $medication->restore();

            return [['resource_type' => 'medications', 'id' => (int) $medication->id]];
        }
        $this->medicationLinker->reconcile($patient, $fill);

        return [];
    }

    /** As the EOB's delete did (PhrEob), so the fills a person linked to the claim show it again. */
    private function touchLinkedFills(Model $eob): void
    {
        DB::table('phr_medication_fills')
            ->where('patient_id', $eob->getAttribute('patient_id'))
            ->whereIn('id', static fn ($evidence) => $evidence->select('fill_id')->from('phr_medication_fill_evidence')
                ->where('patient_id', $eob->getAttribute('patient_id'))
                ->whereNotIn('source_kind', PhrMedicationFillEvidence::LINKER_KINDS)
                ->whereIn('eob_line_id', static fn ($lines) => $lines->select('id')->from('phr_eob_lines')
                    ->where('patient_id', $eob->getAttribute('patient_id'))->where('eob_id', $eob->getKey())))
            ->update(['updated_at' => now()]);
    }
}

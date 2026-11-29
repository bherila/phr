<?php

namespace App\Support\AgentApi;

use App\Models\PhrDocument;
use App\Models\PhrEob;
use App\Models\PhrHealthLog;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Services\PHR\Documents\PhrDocumentRelations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

final class AgentClinicalRecordVersion
{
    public function for(Model $record): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new LogicException('APP_KEY is required to version clinical records.');
        }

        // A standing record has no deletion, and when its content was last edited is already
        // in the content (#476): neither moves the version, so versions read before the
        // columns existed still match.
        $attributes = $record->getAttributes();
        unset($attributes['deletion_id']);
        if ($record instanceof PhrMedication) {
            unset($attributes['edited_at']);
        }
        if ($record instanceof PhrEob) {
            // Moving legacy snapshots to bounded history rows is representation
            // only. Retain a monotonic revision, including before backfill, so
            // A -> B -> A cannot make a stale EOB version current again.
            $parsed = isset($attributes['parsed_data']) ? json_decode($attributes['parsed_data'], true, flags: JSON_THROW_ON_ERROR) : null;
            $legacy = is_array($parsed) && is_array($parsed['corrections'] ?? null) ? count($parsed['corrections']) : 0;
            $attributes['correction_revision'] = max((int) ($attributes['correction_revision'] ?? 0), $legacy);
            if (is_array($parsed)) {
                unset($parsed['corrections']);
                $attributes['parsed_data'] = json_encode($parsed, JSON_THROW_ON_ERROR);
            }
        }
        // A fill's updated_at also moves when its claim links change, so sync clients see those
        // changes. Links aren't the fill's own columns, so they must not refuse a client's write.
        if ($record instanceof PhrMedicationFill) {
            unset($attributes['updated_at']);
        }
        // A log's version is what the log itself says. A read loads it with its entry count
        // and latest entry time, which are its entries'. Its updated_at also moves whenever an
        // entry is added, edited or deleted (the entry touches its log, so a client syncing on
        // updated_at sees the log change), but that is not the log's own change and must not
        // refuse a client's health_logs.update (#446); an edit of the log's own fields still
        // changes the hash. name_reserved only mirrors deleted_at for the unique index (#444).
        if ($record instanceof PhrHealthLog) {
            unset($attributes['entries_count'], $attributes['latest_entry_at'], $attributes['updated_at'], $attributes['name_reserved']);
        }
        // A document's addendum or amendment link is a row of its own (phr#409) but part of
        // what the document says: a link-only change must move the version, even within
        // the second updated_at resolves (phr#430). A document with no link hashes its
        // columns alone, so its version is what it was before links counted.
        if ($record instanceof PhrDocument) {
            $relation = PhrDocumentRelations::versionState($record);
            if ($relation !== null) {
                $attributes['relates_to'] = $relation;
            }
        }
        ksort($attributes);

        return hash_hmac(
            'sha256',
            json_encode($attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $key,
        );
    }

    /**
     * A deleted record's version, as its tombstone carries it (#468): records.restore takes
     * it, so a restore acts only on the delete the caller saw. It names the record, when it
     * was deleted and which deletion it is (deletion_id, #476), so it changes each time the
     * record is deleted again, even within the second deleted_at resolves; a tombstone
     * computes it from the columns changes.list already reads. A row deleted before
     * deletion_id existed has none, and keeps the version it had.
     */
    public function tombstone(string $resourceType, Model $record): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new LogicException('APP_KEY is required to version clinical records.');
        }
        $deletedAt = $record->getAttribute('deleted_at');
        $deletedAt = $deletedAt === null ? '' : Carbon::parse($deletedAt)->utc()->format('Y-m-d\TH:i:s');
        $parts = ['tombstone', $resourceType, (string) $record->getKey(), $deletedAt];
        $deletionId = $record->getAttribute('deletion_id');
        if (is_string($deletionId) && $deletionId !== '') {
            $parts[] = $deletionId;
        }

        return hash_hmac('sha256', implode('|', $parts), $key);
    }
}

<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A soft delete that names the deletion (#476): every delete sets a new `deletion_id`
 * beside `deleted_at`, and a restore clears it.
 *
 * deleted_at resolves to the second, so it cannot tell one deletion from the next: a
 * record deleted, restored and deleted again within a second, or an entry deleted on its
 * own in the same second as its log, look the same by it. The id tells them apart. A
 * tombstone's version includes it (AgentClinicalRecordVersion::tombstone()), and a
 * cascade records its members with it: deleteWith() deletes a record as part of another
 * record's deletion, so it takes that deletion's id, and a restore of the other record
 * brings back exactly the records holding its id.
 *
 * A row deleted before the column existed has none; see the migration that added it.
 *
 * @property string|null $deletion_id
 */
trait SoftDeletesWithIdentity
{
    use SoftDeletes;

    /** The deletion this delete is part of, while deleteWith() runs. */
    private ?string $joiningDeletion = null;

    public static function bootSoftDeletesWithIdentity(): void
    {
        static::saving(static function (Model $model): void {
            // A restore (or any save that brings the row back) leaves the deletion behind.
            if ($model->isDirty('deleted_at') && $model->getAttribute('deleted_at') === null) {
                $model->setAttribute('deletion_id', null);
            }
        });
    }

    /** It is the record's lifecycle, not what the record says; no read shows it. */
    public function initializeSoftDeletesWithIdentity(): void
    {
        $this->hidden[] = 'deletion_id';
    }

    /**
     * Delete this record as part of `$cause`'s deletion, which must already have happened:
     * it takes that deletion's id, so restoring `$cause` can bring it back.
     */
    public function deleteWith(Model $cause): ?bool
    {
        $deletionId = $cause->getAttribute('deletion_id');
        $this->joiningDeletion = is_string($deletionId) && $deletionId !== '' ? $deletionId : null;
        try {
            return $this->delete();
        } finally {
            $this->joiningDeletion = null;
        }
    }

    /** SoftDeletes' own, with the deletion's id written in the same statement. */
    protected function runSoftDelete(): void
    {
        $query = $this->setKeysForSaveQuery($this->newModelQuery());

        $time = $this->freshTimestamp();
        $deletionId = $this->joiningDeletion ?? (string) Str::uuid();

        $columns = [$this->getDeletedAtColumn() => $this->fromDateTime($time), 'deletion_id' => $deletionId];

        $this->{$this->getDeletedAtColumn()} = $time;
        $this->setAttribute('deletion_id', $deletionId);

        if ($this->usesTimestamps() && ! is_null($this->getUpdatedAtColumn())) {
            $this->{$this->getUpdatedAtColumn()} = $time;

            $columns[$this->getUpdatedAtColumn()] = $this->fromDateTime($time);
        }

        $query->update($columns);

        $this->syncOriginalAttributes(array_keys($columns));

        $this->fireModelEvent('trashed', false);
    }
}

<?php

namespace App\Services\PHR\Records;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** What a restore did: the record as it now stands, and what came back with it. */
final readonly class RecordRestoreResult
{
    public const string RESTORED = 'restored';

    /** The record already stood: a repeated restore, or one that raced another. */
    public const string UNCHANGED = 'unchanged';

    /** @param  list<array{resource_type: string, id: int}>  $restoredWith */
    public function __construct(
        public string $outcome,
        public string $resourceType,
        public Model $record,
        public string $version,
        public array $restoredWith = [],
    ) {}

    /**
     * The record's identity as changes.list now reports it: an upsert again.
     *
     * @return array{resource_type: string, id: int, patient_id: int, change_type: 'upsert', changed_at: string}
     */
    public function change(): array
    {
        return [
            'resource_type' => $this->resourceType,
            'id' => (int) $this->record->getKey(),
            'patient_id' => (int) $this->record->getAttribute('patient_id'),
            'change_type' => 'upsert',
            'changed_at' => Carbon::parse((string) $this->record->getRawOriginal('updated_at'))->toIso8601String(),
        ];
    }
}

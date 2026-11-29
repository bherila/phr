<?php

namespace App\Services\PHR\NativeBackup;

final readonly class PhrNativeRestorePlan
{
    /**
     * @param  array<string, array{create: int, skip: int, block: int}>  $tables
     * @param  array{create: int, skip: int, block: int, bytes: int}  $artifacts
     * @param  list<string>  $blockers
     * @param  array<string, array<string, string>>  $actions
     * @param  array<string, int>  $actorIds
     * @param  array<string, array{record_id: int, history_hash: string, resolutions?: array<string, array{mask: int, bytes: int}>}>  $legacyMigrations
     */
    public function __construct(
        public string $patientNativeId,
        public ?int $targetPatientId,
        public array $tables,
        public array $artifacts,
        public int $accessGrantCount,
        public bool $restoreAccessGrants,
        public array $blockers,
        public string $digest,
        public array $actions,
        public array $actorIds,
        public array $legacyMigrations = [],
        // Records the deleted-record purge removed after the archive was written, with the
        // rows that existed only for them: not recreated (#478).
        public int $purged = 0,
    ) {}

    /** @return array<string, mixed> */
    public function publicPayload(): array
    {
        return [
            'format' => PhrNativeBackupCatalog::FORMAT,
            'schema_version' => PhrNativeBackupCatalog::SCHEMA_VERSION,
            'target' => $this->targetPatientId === null ? 'new_patient' : 'existing_patient',
            'tables' => $this->tables,
            'artifacts' => $this->artifacts,
            'access_grant_count' => $this->accessGrantCount,
            'restore_access_grants' => $this->restoreAccessGrants,
            'blockers' => $this->blockers,
            'purged_count' => $this->purged,
            'plan_digest' => $this->digest,
            'confirmation_text' => 'RESTORE',
        ];
    }
}

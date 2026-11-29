<?php

namespace App\Services\PHR\NativeBackup;

use App\Jobs\PHR\ApplyPhrNativeRestoreJob;
use App\Jobs\PHR\PreviewPhrNativeRestoreJob;
use App\Models\PhrDocument;
use App\Models\PhrEob;
use App\Models\PhrNativeRecordIdentity;
use App\Models\PhrNativeRestoreAttempt;
use App\Services\PHR\Eob\EobCorrectionHistory;
use App\Services\PHR\Records\PhrDeletedRecordPurger;
use App\Services\PHR\Storage\BlobStorageQuota;
use App\Support\PHR\PhrDocumentSource;
use App\Support\PHR\PhrDocumentType;
use App\Support\Storage\PhrStorageKey;
use App\Support\Storage\StagedChunkAppender;
use App\Support\Storage\StagedUpload;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class PhrNativeRestoreService
{
    public function __construct(
        private readonly PhrNativeRestoreArchiveReader $reader,
        private readonly PhrNativeRestorePlanner $planner,
        private readonly PhrNativeIdentityRepository $identities,
        private readonly PhrNativeRestoreRecordWriter $records,
        private readonly PhrDeletedRecordPurger $purger,
    ) {}

    public function createPreview(UploadedFile $upload, int $actorUserId, bool $restoreAccessGrants): PhrNativeRestoreAttempt
    {
        $size = $upload->getSize();
        if (! is_int($size)) {
            throw new NativeRestoreException('invalid_upload');
        }
        $attempt = $this->startUpload($actorUserId, $size, $restoreAccessGrants);
        $attempt = $this->appendChunk($attempt, $actorUserId, $upload, 0);

        return $this->queuePreview($attempt, $actorUserId);
    }

    public function startUpload(int $actorUserId, int $size, bool $restoreAccessGrants): PhrNativeRestoreAttempt
    {
        $maxBytes = (int) config('phr.native_backup_max_uncompressed_bytes');
        if ($size < 1 || $size > $maxBytes) {
            throw new NativeRestoreException('size_limit');
        }
        app(BlobStorageQuota::class)->assertForOwner($actorUserId, $size);
        $storageDisk = 'phr_exports';
        $storagePath = PhrStorageKey::nativeRestoreSource((string) Str::uuid());
        try {
            if (! StagedUpload::create($storageDisk, $storagePath)) {
                throw new NativeRestoreException('source_storage_failed');
            }
        } catch (Throwable $exception) {
            try {
                StagedUpload::discard($storagePath);
                Storage::disk($storageDisk)->delete($storagePath);
            } catch (Throwable) {
                // The generic pruner can reclaim an unreferenced partial key.
            }
            throw $exception instanceof NativeRestoreException ? $exception : new NativeRestoreException('source_storage_failed');
        }

        try {
            return PhrNativeRestoreAttempt::query()->create([
                'actor_user_id' => $actorUserId,
                'source_storage_disk' => $storageDisk,
                'source_storage_path' => $storagePath,
                'source_file_size_bytes' => $size,
                'uploaded_bytes' => 0,
                'access_grant_count' => 0,
                'restore_access_grants' => $restoreAccessGrants,
                'status' => PhrNativeRestoreAttempt::STATUS_UPLOADING,
                'expires_at' => now()->addDays((int) config('phr.native_restore_source_retention_days')),
            ]);
        } catch (Throwable) {
            StagedUpload::discard($storagePath);
            Storage::disk($storageDisk)->delete($storagePath);
            throw new NativeRestoreException('internal_error');
        }
    }

    public function appendChunk(PhrNativeRestoreAttempt $attempt, int $actorUserId, UploadedFile $chunk, int $offset): PhrNativeRestoreAttempt
    {
        $chunkSize = $chunk->getSize();
        $maxChunkBytes = (int) config('phr.native_restore_chunk_bytes');
        if (! $chunk->isValid() || ! is_int($chunkSize) || $chunkSize < 1 || $chunkSize > $maxChunkBytes) {
            throw new NativeRestoreException('invalid_upload_chunk');
        }

        return DB::transaction(function () use ($attempt, $actorUserId, $chunk, $chunkSize, $offset): PhrNativeRestoreAttempt {
            $current = PhrNativeRestoreAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ((int) $current->actor_user_id !== $actorUserId) {
                throw new NativeRestoreException('not_found');
            }
            if ($current->status !== PhrNativeRestoreAttempt::STATUS_UPLOADING
                || $current->source_storage_path === null
                || $current->expires_at->isPast()
                || $offset !== (int) $current->uploaded_bytes
                || $chunkSize > (int) $current->source_file_size_bytes - $offset) {
                throw new NativeRestoreException('upload_state_invalid');
            }

            $outcome = StagedUpload::append($current->source_storage_disk, $current->source_storage_path, (string) $chunk->getRealPath(), $offset, $chunkSize);
            if ($outcome === StagedChunkAppender::STATE_MISMATCH) {
                throw new NativeRestoreException('upload_state_invalid');
            }
            if ($outcome === StagedChunkAppender::STORAGE_FAILED) {
                throw new NativeRestoreException('source_storage_failed');
            }
            $current->update(['uploaded_bytes' => $offset + $chunkSize]);

            return $current;
        }, 3);
    }

    public function queuePreview(PhrNativeRestoreAttempt $attempt, int $actorUserId): PhrNativeRestoreAttempt
    {
        $queued = DB::transaction(function () use ($attempt, $actorUserId): PhrNativeRestoreAttempt {
            $current = PhrNativeRestoreAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ((int) $current->actor_user_id !== $actorUserId) {
                throw new NativeRestoreException('not_found');
            }
            if ($current->status !== PhrNativeRestoreAttempt::STATUS_UPLOADING
                || $current->source_storage_path === null
                || (int) $current->uploaded_bytes !== (int) $current->source_file_size_bytes
                || $current->expires_at->isPast()) {
                throw new NativeRestoreException('upload_incomplete');
            }
            $current->update(['status' => PhrNativeRestoreAttempt::STATUS_PREVIEW_PENDING]);

            return $current;
        });
        try {
            PreviewPhrNativeRestoreJob::dispatch((int) $queued->id);
        } catch (Throwable) {
            $queued->update([
                'status' => PhrNativeRestoreAttempt::STATUS_FAILED,
                'failure_category' => 'preview_queue_failed',
                'completed_at' => now(),
            ]);
        }

        return $queued->refresh();
    }

    public function preview(PhrNativeRestoreAttempt $attempt): PhrNativeRestoreAttempt
    {
        $attempt->update([
            'status' => PhrNativeRestoreAttempt::STATUS_PREVIEW_PROCESSING,
            'failure_category' => null,
            'completed_at' => null,
        ]);
        try {
            if ($attempt->actor_user_id === null
                || $attempt->source_storage_path === null
                || $attempt->expires_at->isPast()) {
                throw new NativeRestoreException('preview_expired');
            }
            try {
                StagedUpload::publish($attempt->source_storage_disk, $attempt->source_storage_path, (int) $attempt->source_file_size_bytes);
            } catch (Throwable) {
                throw new NativeRestoreException('source_storage_failed');
            }
            $archive = $this->reader->openFromStorage($attempt->source_storage_disk, $attempt->source_storage_path);
            $plan = $this->planner->plan($archive, (int) $attempt->actor_user_id, (bool) $attempt->restore_access_grants);
            $attempt->update([
                'archive_sha256' => $archive->sha256,
                'schema_version' => PhrNativeBackupCatalog::SCHEMA_VERSION,
                'patient_native_id' => $plan->patientNativeId,
                'target_patient_root_id' => $plan->targetPatientId,
                'plan_digest' => $plan->digest,
                'plan_counts_json' => [
                    'tables' => $plan->tables,
                    'artifacts' => $plan->artifacts,
                    'blockers' => $plan->blockers,
                    'purged' => $plan->purged,
                ],
                'access_grant_count' => $plan->accessGrantCount,
                'status' => PhrNativeRestoreAttempt::STATUS_PREVIEW_READY,
                'failure_category' => null,
            ]);

            return $attempt->refresh();
        } catch (Throwable $exception) {
            $category = $exception instanceof NativeRestoreException ? $exception->failureCategory : 'invalid_archive';
            $attempt->update([
                'status' => PhrNativeRestoreAttempt::STATUS_FAILED,
                'failure_category' => $category,
                'completed_at' => now(),
            ]);
            throw new NativeRestoreException($category);
        }
    }

    public function markPreviewQueueFailure(int $attemptId): void
    {
        PhrNativeRestoreAttempt::query()
            ->whereKey($attemptId)
            ->whereIn('status', [PhrNativeRestoreAttempt::STATUS_PREVIEW_PENDING, PhrNativeRestoreAttempt::STATUS_PREVIEW_PROCESSING, PhrNativeRestoreAttempt::STATUS_FAILED])
            ->update([
                'status' => PhrNativeRestoreAttempt::STATUS_FAILED,
                'failure_category' => 'preview_queue_failed',
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function queue(PhrNativeRestoreAttempt $attempt, int $actorUserId, string $planDigest, bool $restoreAccessGrants): PhrNativeRestoreAttempt
    {
        $queued = DB::transaction(function () use ($attempt, $actorUserId, $planDigest, $restoreAccessGrants): PhrNativeRestoreAttempt {
            $current = PhrNativeRestoreAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ((int) $current->actor_user_id !== $actorUserId) {
                throw new NativeRestoreException('not_found');
            }
            if ($current->status !== PhrNativeRestoreAttempt::STATUS_PREVIEW_READY
                || $current->source_storage_path === null
                || $current->expires_at->isPast()) {
                throw new NativeRestoreException('preview_expired');
            }
            if ($current->plan_digest === null || ! hash_equals($current->plan_digest, $planDigest)
                || (bool) $current->restore_access_grants !== $restoreAccessGrants) {
                throw new NativeRestoreException('preview_changed');
            }
            $counts = $current->plan_counts_json;
            $hasBlockedRecords = false;
            foreach (($counts['tables'] ?? []) as $tableCounts) {
                if (is_array($tableCounts) && (int) ($tableCounts['block'] ?? 0) > 0) {
                    $hasBlockedRecords = true;
                    break;
                }
            }
            if (($counts['blockers'] ?? []) !== [] || $hasBlockedRecords || (int) ($counts['artifacts']['block'] ?? 0) > 0) {
                throw new NativeRestoreException('restore_blocked');
            }
            $current->update([
                'status' => PhrNativeRestoreAttempt::STATUS_PENDING,
                'failure_category' => null,
                // A confirmation near the end of the upload retention window
                // still gets a full day for the queue to start. Active work is
                // excluded from source purging.
                'expires_at' => $current->expires_at->max(now()->addDay()),
            ]);

            return $current;
        });

        try {
            ApplyPhrNativeRestoreJob::dispatch((int) $queued->id);
        } catch (Throwable) {
            $queued->update([
                'status' => PhrNativeRestoreAttempt::STATUS_FAILED,
                'failure_category' => 'restore_queue_failed',
                'completed_at' => now(),
            ]);
        }

        return $queued->refresh();
    }

    public function apply(PhrNativeRestoreAttempt $attempt): PhrNativeRestoreAttempt
    {
        $written = new PhrNativeRestoreWrittenArtifacts;
        $graphCommitted = $attempt->status === PhrNativeRestoreAttempt::STATUS_FINALIZING;
        try {
            if (! $graphCommitted) {
                $attempt->update([
                    'status' => PhrNativeRestoreAttempt::STATUS_PROCESSING,
                    'failure_category' => null,
                    'completed_at' => null,
                ]);
                if ($attempt->actor_user_id === null
                    || $attempt->source_storage_path === null
                    || $attempt->archive_sha256 === null
                    || $attempt->patient_native_id === null
                    || $attempt->plan_digest === null
                    || $attempt->expires_at->isPast()) {
                    throw new NativeRestoreException('preview_expired');
                }
                $archive = $this->reader->openFromStorage($attempt->source_storage_disk, $attempt->source_storage_path);
                if (! hash_equals($attempt->archive_sha256, $archive->sha256)) {
                    throw new NativeRestoreException('archive_changed');
                }

                try {
                    Cache::lock('phr-native-restore:'.hash('sha256', $attempt->patient_native_id), 3660)->block(30, function () use ($attempt, $archive, $written, &$graphCommitted): void {
                        DB::transaction(function () use ($attempt, $archive, $written): void {
                            $lockedAttempt = PhrNativeRestoreAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                            DB::table('users')->where('id', $lockedAttempt->actor_user_id)->lockForUpdate()->first();
                            if ($lockedAttempt->target_patient_root_id !== null) {
                                DB::table('phr_patients')->where('id', $lockedAttempt->target_patient_root_id)->lockForUpdate()->first();
                            }
                            $plan = $this->planner->plan(
                                $archive,
                                (int) $lockedAttempt->actor_user_id,
                                (bool) $lockedAttempt->restore_access_grants,
                                lockCurrentRows: true,
                            );
                            if (! hash_equals($lockedAttempt->plan_digest, $plan->digest) || $plan->blockers !== []) {
                                throw new NativeRestoreException('preview_changed');
                            }

                            $patientId = $this->applyPlan($archive, $plan, $written, (int) $lockedAttempt->id);
                            $lockedAttempt->update([
                                'target_patient_root_id' => $patientId,
                                // Keep the attempt visibly non-terminal until a
                                // second transaction publishes the ingestion
                                // watermark. Pending identities remain included in
                                // update windows during this brief boundary.
                                'status' => PhrNativeRestoreAttempt::STATUS_FINALIZING,
                                'failure_category' => null,
                                'completed_at' => null,
                            ]);
                        }, 3);
                        $graphCommitted = true;
                        $this->finalizeRestore((int) $attempt->id);
                    });
                } catch (LockTimeoutException) {
                    throw new NativeRestoreException('restore_busy');
                }
            } else {
                // A retry after the graph transaction committed must only publish
                // its pending watermarks; replaying artifact writes could corrupt
                // an otherwise successful restore.
                $this->finalizeRestore((int) $attempt->id);
            }
        } catch (Throwable $exception) {
            if (! $graphCommitted) {
                foreach (array_reverse($written->items) as [$disk, $path]) {
                    try {
                        Storage::disk($disk)->delete($path);
                    } catch (Throwable) {
                        // The fixed failure category remains safe; the source keys are
                        // never copied into logs or audit metadata.
                    }
                }
                $category = $exception instanceof NativeRestoreException ? $exception->failureCategory : 'internal_error';
                try {
                    $attempt->update([
                        'status' => PhrNativeRestoreAttempt::STATUS_FAILED,
                        'failure_category' => $category,
                        'completed_at' => now(),
                    ]);
                } catch (Throwable) {
                    // The worker will invoke markQueueFailure if even the fixed audit
                    // update cannot be persisted.
                }

                throw new NativeRestoreException($category);
            }

            // The patient graph is already durable. Preserve its artifacts and
            // finalizing status so the queue can retry only the atomic watermark.
            throw new NativeRestoreException('internal_error');
        }

        // An archive older than the deleted-record window (#469) can hold records deleted
        // longer ago than it: they were restored as the archive held them, deleted, and are
        // removed for good now, as the scheduled purge would, rather than brought back.
        // Restore refuses them meanwhile (they are due), and the daily purge retries any
        // this pass leaves.
        try {
            $restoredPatientId = $attempt->refresh()->target_patient_root_id;
            if ($restoredPatientId !== null && $attempt->status === PhrNativeRestoreAttempt::STATUS_COMPLETED) {
                $this->purger->run(patientId: (int) $restoredPatientId);
            }
        } catch (Throwable) {
            // Never relabels a committed restore; the scheduled purge finishes the job.
        }

        // Source retention cleanup is deliberately outside the graph transaction
        // and failure path. Once patient rows commit, a source-delete outage must
        // never remove their newly live artifacts or relabel success as failure.
        try {
            if (Storage::disk($attempt->source_storage_disk)->delete($attempt->source_storage_path)) {
                $attempt->update(['source_storage_path' => null]);
            }
        } catch (Throwable) {
            // The daily purger retries this operational copy.
        }

        return $attempt->refresh();
    }

    public function markQueueFailure(int $attemptId): void
    {
        $attempt = PhrNativeRestoreAttempt::query()->find($attemptId);
        if ($attempt?->status === PhrNativeRestoreAttempt::STATUS_FINALIZING) {
            // The graph is already durable; exhausting the worker must not
            // strand its identities in the pending-watermark state or relabel
            // it terminal before publication. The purger retries this handoff.
            $this->finalizePendingRestore($attemptId);

            return;
        }

        PhrNativeRestoreAttempt::query()
            ->whereKey($attemptId)
            ->whereIn('status', [
                PhrNativeRestoreAttempt::STATUS_PENDING,
                PhrNativeRestoreAttempt::STATUS_PROCESSING,
                PhrNativeRestoreAttempt::STATUS_FINALIZING,
                PhrNativeRestoreAttempt::STATUS_FAILED,
            ])
            ->update([
                'status' => PhrNativeRestoreAttempt::STATUS_FAILED,
                'failure_category' => 'queue_failed',
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function finalizePendingRestore(int $attemptId): bool
    {
        try {
            $this->finalizeRestore($attemptId);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function applyPlan(
        PhrNativeRestoreArchive $archive,
        PhrNativeRestorePlan $plan,
        PhrNativeRestoreWrittenArtifacts $written,
        int $restoreAttemptId,
    ): int {
        $patientId = $plan->targetPatientId ?? 0;
        $materialized = [];
        foreach ($plan->legacyMigrations as $proof) {
            // A deleted EOB (#444) restores with its history like any other.
            $eob = PhrEob::withTrashed()->where('patient_id', $patientId)->lockForUpdate()->findOrFail($proof['record_id']);
            $parsed = $eob->parsed_data;
            $legacy = is_array($parsed) ? ($parsed['corrections'] ?? []) : [];
            if (! is_array($legacy) || ! array_is_list($legacy)
                || ! hash_equals($proof['history_hash'], PhrNativeEobCorrectionCompatibility::historyHash($legacy))) {
                throw new NativeRestoreException('preview_changed');
            }
            foreach (app(EobCorrectionHistory::class)->normalize($eob) as $table => $nativeIds) {
                foreach ($nativeIds as $nativeId) {
                    $materialized[$table][$nativeId] = true;
                }
            }
        }
        $artifacts = [];
        foreach ($archive->manifest['artifacts'] as $artifact) {
            if (is_array($artifact) && is_string($artifact['recordNativeId'] ?? null)) {
                $artifacts[$artifact['recordNativeId']] = $artifact;
            }
        }

        foreach (PhrNativeBackupCatalog::included() as $table => $definition) {
            foreach ($archive->recordPages($table) as $page) {
                $references = [$table => array_column($page, 'nativeId')];
                foreach ($page as $record) {
                    foreach ($record['relationships'] as $relationship) {
                        if (is_array($relationship) && $relationship['kind'] === 'record') {
                            $references[$relationship['table']][] = (string) $relationship['nativeId'];
                        }
                    }
                }
                $recordIds = [];
                foreach ($references as $relatedTable => $nativeIds) {
                    $recordIds[$relatedTable] = $this->identities->existingRecordIds($patientId, $relatedTable, $nativeIds);
                }
                $creates = [];
                foreach ($page as $record) {
                    $nativeId = (string) $record['nativeId'];
                    $action = $plan->actions[$table][$nativeId] ?? 'block';
                    if ($action === 'create' && isset($materialized[$table][$nativeId])) {
                        // Only this transaction's verified representation
                        // conversion may satisfy a planned history creation.
                        $action = 'skip';
                    }
                    if ($action === 'omit' || $action === PhrNativeRestorePlanner::PURGED) {
                        continue;
                    }
                    if ($action === 'block') {
                        throw new NativeRestoreException('restore_blocked');
                    }
                    if ($action === 'skip') {
                        if (! isset($recordIds[$table][$nativeId])) {
                            throw new NativeRestoreException('current_identity_missing');
                        }

                        continue;
                    }

                    $data = [];
                    foreach ($record['attributes'] as $column => $value) {
                        $data[$column] = PhrNativeRecordCodec::decodeValue($value);
                    }
                    foreach ($record['relationships'] as $column => $relationship) {
                        if ($relationship === null) {
                            $data[$column] = null;

                            continue;
                        }
                        $relatedNativeId = (string) $relationship['nativeId'];
                        if ($relationship['kind'] === 'actor') {
                            $data[$column] = $plan->actorIds[$relatedNativeId] ?? throw new NativeRestoreException('actor_mapping_missing');
                        } elseif (($plan->actions[$relationship['table']][$relatedNativeId] ?? null) === PhrNativeRestorePlanner::PURGED) {
                            // An optional link to a record purged for good (#478) restores as none,
                            // as the purge left the rows that stood; a required one was not planned.
                            $data[$column] = null;
                        } else {
                            $data[$column] = $recordIds[$relationship['table']][$relatedNativeId] ?? throw new NativeRestoreException('relationship_missing');
                        }
                    }

                    $artifact = $artifacts[$nativeId] ?? null;
                    $this->setOperationalColumns($table, $nativeId, $patientId, $record, $data, is_array($artifact) ? $artifact : null);
                    $creates[] = ['native_id' => $nativeId, 'data' => $data, 'artifact' => $artifact];
                }
                // Catalog relationships point to earlier tables. Resolve and
                // insert this bounded page before publishing its identities;
                // keyed EHI rows can be inserted together without guessing IDs.
                $newIds = $this->records->insertPage($patientId, $table, array_column($creates, 'data'));
                $identityRows = [];
                foreach ($creates as $index => ['native_id' => $nativeId, 'data' => $data, 'artifact' => $artifact]) {
                    $newId = $newIds[$index];
                    if ($table === 'phr_patients') {
                        $patientId = $newId;
                    }
                    $identityData = [
                        'record_id' => $newId,
                        'restored_at' => null,
                        'restore_attempt_id' => $restoreAttemptId,
                        'updated_at' => now(),
                    ];
                    if (isset($recordIds[$table][$nativeId])) {
                        // A durable identity outlives a deleted record. Scope the
                        // update explicitly; a global UUID collision must still
                        // fail an insert, never repoint another patient's identity.
                        DB::table('phr_native_record_identities')->where('patient_id', $patientId)
                            ->where('record_table', $table)->where('native_id', $nativeId)->update($identityData);
                    } else {
                        $identityRows[] = $identityData + [
                            'patient_id' => $patientId,
                            'record_table' => $table,
                            'native_id' => $nativeId,
                            'created_at' => now(),
                        ];
                    }
                    $recordIds[$table][$nativeId] = $newId;
                    $this->markRestoredApiParent($table, $data, $patientId, $restoreAttemptId);

                    if (is_array($artifact)) {
                        [$disk, $path] = match ($table) {
                            'phr_documents' => [PhrDocument::STORAGE_DISK, $data['storage_path']],
                            'phr_ehi_blobs' => [$data['storage_disk'], $data['storage_path']],
                            default => ['phr_dicom', $data['r2_key']],
                        };
                        $written->add($disk, $path);
                        if (! $archive->copyArtifactTo((string) $artifact['path'], $disk, $path)) {
                            throw new NativeRestoreException('artifact_write_failed');
                        }
                    }
                }
                if ($identityRows !== []) {
                    // Existing identities intentionally survive record-level deletion.
                    // Repoint those identities and publish new ones in the same graph
                    // transaction, before the next page can refer to their records.
                    DB::table('phr_native_record_identities')->insert($identityRows);
                }
            }
        }

        foreach ($plan->actorIds as $nativeId => $userId) {
            PhrNativeRecordIdentity::query()->firstOrCreate([
                'patient_id' => $patientId,
                'record_table' => 'users',
                'record_id' => $userId,
            ], ['native_id' => $nativeId]);
        }

        return $patientId;
    }

    /** @param array<string, mixed> $data */
    private function markRestoredApiParent(string $table, array $data, int $patientId, int $restoreAttemptId): void
    {
        $parent = match ($table) {
            'phr_patient_user_access' => ['phr_patients', $patientId],
            'phr_health_log_entries' => ['phr_health_logs', (int) ($data['health_log_id'] ?? 0)],
            default => null,
        };
        if ($parent === null || $parent[1] < 1) {
            return;
        }

        PhrNativeRecordIdentity::query()
            ->where('patient_id', $patientId)
            ->where('record_table', $parent[0])
            ->where('record_id', $parent[1])
            ->update([
                'restored_at' => null,
                'restore_attempt_id' => $restoreAttemptId,
            ]);
    }

    private function finalizeRestore(int $attemptId): void
    {
        DB::transaction(function () use ($attemptId): void {
            $attempt = PhrNativeRestoreAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();
            if ($attempt->status === PhrNativeRestoreAttempt::STATUS_COMPLETED) {
                return;
            }
            if ($attempt->status !== PhrNativeRestoreAttempt::STATUS_FINALIZING) {
                throw new NativeRestoreException('internal_error');
            }

            // This is deliberately sampled after the patient graph transaction
            // committed. Publishing it atomically with terminal status means the
            // timestamp never predates visibility; until then, the null watermark
            // plus restore_attempt_id is treated as pending/new by incremental reads.
            $visibleAt = now();
            PhrNativeRecordIdentity::query()
                ->where('restore_attempt_id', $attemptId)
                ->whereNull('restored_at')
                ->update(['restored_at' => $visibleAt]);
            $attempt->update([
                'status' => PhrNativeRestoreAttempt::STATUS_COMPLETED,
                'failure_category' => null,
                'completed_at' => $visibleAt,
            ]);
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $artifact
     */
    private function setOperationalColumns(string $table, string $nativeId, int $patientId, array $record, array &$data, ?array $artifact): void
    {
        if ($table === 'phr_documents') {
            // This raw insert bypasses the model's guard; the archive has already
            // mapped a legacy source or type (PhrNativeDocumentCompatibility).
            PhrDocumentSource::assertValid($data['source'] ?? null);
            PhrDocumentType::assertValid($data['document_type'] ?? null);
            $data['genai_job_id'] = null;
            $data['storage_disk'] = PhrDocument::STORAGE_DISK;
            $data['storage_path'] = $artifact === null ? null : PhrStorageKey::document($patientId, $nativeId, 'document.bin');
        } elseif ($table === 'phr_dicom_uploads') {
            $data['r2_prefix'] = PhrStorageKey::dicomUpload($patientId, $nativeId);
            $data['error_message'] = null;
        } elseif ($table === 'phr_dicom_files') {
            $uploadNativeId = (string) $record['relationships']['upload_id']['nativeId'];
            $uploadId = $this->identities->existingRecordId($patientId, 'phr_dicom_uploads', $uploadNativeId) ?? throw new NativeRestoreException('relationship_missing');
            $uploadPrefix = DB::table('phr_dicom_uploads')->where('id', $uploadId)->value('r2_prefix');
            if (! is_string($uploadPrefix)) {
                throw new NativeRestoreException('relationship_missing');
            }
            $data['r2_key'] = PhrStorageKey::dicomObject($uploadPrefix, (string) ($data['original_relative_path'] ?? ''));
        } elseif ($table === 'phr_ehi_packages') {
            // A restored package is never mid-intake; its lease and resume state
            // belonged to a worker on the source installation.
            $data['lease_token'] = null;
            $data['lease_expires_at'] = null;
            $data['checkpoint_json'] = null;
        } elseif ($table === 'phr_ehi_blobs') {
            // The reader has already proven the archived bytes hash to this digest.
            $data['storage_disk'] = (string) config('phr.ehi_disk');
            $data['storage_path'] = PhrStorageKey::ehiBlob($patientId, (string) ($data['sha256'] ?? ''));
        }
    }
}

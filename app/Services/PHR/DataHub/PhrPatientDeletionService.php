<?php

namespace App\Services\PHR\DataHub;

use App\Jobs\PHR\CleanupDeletedPhrPatientArtifactsJob;
use App\Models\PhrDicomUpload;
use App\Models\PhrEhiPackage;
use App\Models\PhrExport;
use App\Models\PhrNativeBackup;
use App\Models\PhrPatient;
use App\Models\PhrPatientDeletion;
use App\Models\PhrPatientDeletionArtifact;
use App\Services\PHR\NativeBackup\PhrNativeBackupCatalog;
use App\Support\Storage\StagedUpload;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Builds and applies an owner-scoped aggregate deletion plan.
 *
 * The public preview contains only table counts, aggregate bytes, fixed blocker
 * codes, and a digest. Exact storage keys are persisted only after confirmation
 * so cleanup can be retried after the patient graph (and its references) is gone.
 */
final class PhrPatientDeletionService
{
    private const int ACTIVE_ARTIFACT_LEASE_MINUTES = 15;

    /**
     * Tables whose rows are deleted with the patient and counted in the preview, but left out of
     * its digest: reading the patient adds to them (#492), and a shared person opening a record
     * between the preview and the confirmation is no reason to make the owner start again.
     *
     * @var array<string, true>
     */
    private const array COUNTED_NOT_CONFIRMED = ['phr_patient_access_events' => true];

    /** @var list<string> */
    private const array ALLOWED_DISKS = ['phr_documents', 'phr_dicom', 'phr_exports', 'phr_uploads', StagedUpload::SPOOL_DISK];

    public function preview(PhrPatient $patient): PhrPatientDeletionPlan
    {
        return $this->buildPlan($patient);
    }

    public function delete(
        PhrPatient $patient,
        int $actorUserId,
        string $previewDigest,
        bool $acknowledgeActiveShares,
    ): PhrPatientDeletion {
        $deletion = DB::transaction(function () use ($patient, $actorUserId, $previewDigest, $acknowledgeActiveShares): PhrPatientDeletion {
            $lockedPatient = PhrPatient::query()->whereKey($patient->id)->lockForUpdate()->first();
            if ($lockedPatient === null || (int) $lockedPatient->owner_user_id !== $actorUserId) {
                throw (new ModelNotFoundException)->setModel(PhrPatient::class, [$patient->id]);
            }

            $plan = $this->buildPlan($lockedPatient);
            if (! hash_equals($plan->digest, $previewDigest)) {
                throw new PhrPatientDeletionException('preview_changed');
            }
            if ($plan->blockers !== []) {
                throw new PhrPatientDeletionException($plan->blockers[0]);
            }
            if ($plan->activeShareCount > 0 && ! $acknowledgeActiveShares) {
                throw new PhrPatientDeletionException('active_shares_unacknowledged');
            }

            $deletion = PhrPatientDeletion::query()->create([
                'actor_user_id' => $actorUserId,
                'patient_root_id' => $lockedPatient->id,
                'preview_digest' => $plan->digest,
                'record_counts_json' => $plan->recordCounts,
                'active_share_count' => $plan->activeShareCount,
                'artifact_count' => count($plan->artifacts),
                'artifact_bytes' => $plan->artifactBytes,
                'status' => PhrPatientDeletion::STATUS_PENDING,
                'failure_category' => null,
                'deleted_at' => now(),
            ]);

            foreach ($plan->artifacts as $artifact) {
                PhrPatientDeletionArtifact::query()->create([
                    'deletion_id' => $deletion->id,
                    'storage_disk' => $artifact['disk'],
                    'storage_key' => $artifact['key'],
                    'storage_key_hash' => hash('sha256', $artifact['key']),
                    'expected_bytes' => $artifact['bytes'],
                    'status' => PhrPatientDeletionArtifact::STATUS_PENDING,
                ]);
            }

            // The patient's document links go before the patient. Its cascade deletes the
            // documents, and on MariaDB that sets a link's target to NULL first; InnoDB then
            // checks the link's patient key, which shares an index with the target, against
            // the patient being deleted, and refuses the whole delete.
            DB::table('phr_withdrawal_documents')->where('patient_id', $lockedPatient->id)->delete();
            DB::table('phr_document_relations')->where('patient_id', $lockedPatient->id)->delete();
            $lockedPatient->delete();

            return $deletion;
        }, 3);

        try {
            CleanupDeletedPhrPatientArtifactsJob::dispatch($deletion->id);
        } catch (Throwable) {
            $deletion->refresh();
            if ($deletion->status !== PhrPatientDeletion::STATUS_FAILED) {
                $deletion->update([
                    'status' => PhrPatientDeletion::STATUS_FAILED,
                    'failure_category' => 'dispatch_failed',
                ]);
            }
        }

        return $deletion->refresh();
    }

    public function latestForActorAndPatient(int $actorUserId, int $patientId): ?PhrPatientDeletion
    {
        return PhrPatientDeletion::query()
            ->where('actor_user_id', $actorUserId)
            ->where('patient_root_id', $patientId)
            ->latest('id')
            ->first();
    }

    private function buildPlan(PhrPatient $patient): PhrPatientDeletionPlan
    {
        $patientId = (int) $patient->id;
        $recordCounts = [];
        foreach (PhrNativeBackupCatalog::included() + PhrNativeBackupCatalog::excluded() as $table => $definition) {
            $query = DB::table($table);
            if ($table === 'phr_patients') {
                $query->where('id', $patientId);
            } else {
                $query->where($definition['patient_column'], $patientId);
            }
            $recordCounts[$table] = $query->count();
        }
        ksort($recordCounts);

        $activeShareCount = DB::table('phr_patient_user_access')
            ->where('patient_id', $patientId)
            ->where('user_id', '<>', (int) $patient->owner_user_id)
            ->count();

        $blockers = [];
        // A deletion is only complete once no signed write URL can still land this patient's
        // bytes: the store honours a URL until it expires, whatever the application decided
        // since. So each upload that issues one holds deletion back while it lives. The
        // sites are enumerated by SignedWriteUrlsHoldDeletionTest.
        if (PhrDicomUpload::query()
            ->where('patient_id', $patientId)
            ->where(fn ($query) => $query
                ->where('status', PhrDicomUpload::STATUS_PENDING)
                ->orWhere('signed_url_expires_at', '>', now()))
            ->exists()) {
            // An upload may have stored bytes before its per-file row commits.
            // Wait for finalization (or scheduled stale-upload recovery) so the
            // exact-key cleanup ledger cannot miss an in-flight object.
            $blockers[] = 'dicom_upload_in_progress';
        }
        if (PhrExport::query()
            ->where('patient_id', $patientId)
            ->where('status', PhrExport::STATUS_PROCESSING)
            ->where(function ($query): void {
                $query->whereNull('updated_at')
                    ->orWhere('updated_at', '>', now()->subMinutes(self::ACTIVE_ARTIFACT_LEASE_MINUTES));
            })
            ->exists()) {
            $blockers[] = 'clinical_export_in_progress';
        }
        if (PhrNativeBackup::query()
            ->where('patient_id', $patientId)
            ->where('status', PhrNativeBackup::STATUS_PROCESSING)
            ->where(function ($query): void {
                $query->whereNull('updated_at')
                    ->orWhere('updated_at', '>', now()->subMinutes(self::ACTIVE_ARTIFACT_LEASE_MINUTES));
            })
            ->exists()) {
            $blockers[] = 'native_backup_in_progress';
        }
        if (PhrEhiPackage::query()
            ->where('patient_id', $patientId)
            ->where('lease_expires_at', '>', now())
            ->exists()) {
            // A live intake may have stored blob bytes whose rows have not
            // committed, which the exact-key ledger below would miss. An expired
            // lease belongs to a dead worker and no longer blocks.
            $blockers[] = 'ehi_intake_in_progress';
        }

        if (DB::table('phr_ehi_uploads')->where('patient_id', $patientId)->where('part_url_expires_at', '>', now())->exists()) {
            $blockers[] = 'ehi_upload_in_progress';
        }

        if (DB::table('phr_document_uploads')->where('patient_id', $patientId)
            ->where(fn ($query) => $query->where('status', 'receiving')->orWhere(fn ($query) => $query
                ->where('transport', 's3')->where('expires_at', '>', now())))->exists()) {
            $blockers[] = 'document_upload_in_progress';
        }

        $artifacts = $this->artifacts($patientId, $blockers);
        usort($artifacts, static fn (array $left, array $right): int => [$left['disk'], $left['key']] <=> [$right['disk'], $right['key']]);
        $artifactBytes = array_sum(array_map(static fn (array $artifact): int => $artifact['bytes'] ?? 0, $artifacts));
        sort($blockers);

        $digestArtifacts = array_map(
            static fn (array $artifact): array => [$artifact['disk'], hash('sha256', $artifact['key']), $artifact['bytes']],
            $artifacts,
        );
        $digest = hash('sha256', (string) json_encode([
            'patient_id' => $patientId,
            'record_counts' => array_diff_key($recordCounts, self::COUNTED_NOT_CONFIRMED),
            'active_share_count' => $activeShareCount,
            'artifacts' => $digestArtifacts,
            'blockers' => $blockers,
        ], JSON_THROW_ON_ERROR));

        return new PhrPatientDeletionPlan(
            $patientId,
            $recordCounts,
            $activeShareCount,
            $artifacts,
            $artifactBytes,
            $blockers,
            $digest,
        );
    }

    /**
     * @param  list<string>  $blockers
     * @return list<array{disk: string, key: string, bytes: int|null}>
     */
    private function artifacts(int $patientId, array &$blockers): array
    {
        /** @var array<string, array{disk: string, key: string, bytes: int|null}> $artifacts */
        $artifacts = [];
        $collect = function (string $disk, ?string $key, ?int $bytes) use ($patientId, &$artifacts, &$blockers): void {
            if ($key === null || $key === '') {
                return;
            }
            if (! in_array($disk, self::ALLOWED_DISKS, true) || ! $this->validStoredKey($key)) {
                $blockers[] = 'invalid_storage_reference';

                return;
            }
            if ($this->referencedByAnotherPatient($disk, $key, $patientId)) {
                $blockers[] = 'shared_storage_reference';

                return;
            }
            $identity = $disk."\0".$key;
            $artifacts[$identity] ??= ['disk' => $disk, 'key' => $key, 'bytes' => $bytes];
            if ($bytes !== null && ($artifacts[$identity]['bytes'] === null || $bytes > $artifacts[$identity]['bytes'])) {
                $artifacts[$identity]['bytes'] = $bytes;
            }
        };

        DB::table('phr_documents')->where('patient_id', $patientId)->whereNotNull('storage_path')
            ->orderBy('id')->each(fn ($row) => $collect((string) $row->storage_disk, (string) $row->storage_path, (int) $row->byte_size));
        DB::table('phr_dicom_files')->where('patient_id', $patientId)->whereNotNull('r2_key')
            ->orderBy('id')->each(fn ($row) => $collect('phr_dicom', (string) $row->r2_key, (int) $row->file_size_bytes));
        DB::table('phr_ehi_blobs')->where('patient_id', $patientId)
            ->orderBy('id')->each(fn ($row) => $collect((string) $row->storage_disk, (string) $row->storage_path, (int) $row->byte_size));
        DB::table('phr_ehi_uploads')->where('patient_id', $patientId)->whereNotNull('storage_path')
            ->orderBy('id')->each(function ($row) use ($collect): void {
                $collect((string) $row->storage_disk, (string) $row->storage_path, null);
                // On an object store, chunks that are still arriving are local at the same key.
                if (Storage::disk(StagedUpload::SPOOL_DISK)->exists((string) $row->storage_path)) {
                    $collect(StagedUpload::SPOOL_DISK, (string) $row->storage_path, null);
                }
            });
        DB::table('phr_document_uploads')->where('patient_id', $patientId)->whereNotNull('staging_path')
            ->orderBy('id')->each(fn ($row) => $collect((string) $row->storage_disk, (string) $row->staging_path, null));
        DB::table('phr_exports')->where('patient_id', $patientId)->whereNotNull('storage_path')
            ->orderBy('id')->each(fn ($row) => $collect((string) $row->storage_disk, (string) $row->storage_path, is_numeric($row->file_size_bytes) ? (int) $row->file_size_bytes : null));
        DB::table('phr_native_backups')->where('patient_id', $patientId)->whereNotNull('storage_path')
            ->orderBy('id')->each(fn ($row) => $collect((string) $row->storage_disk, (string) $row->storage_path, is_numeric($row->file_size_bytes) ? (int) $row->file_size_bytes : null));
        DB::table('phr_blob_migrations')->where('patient_id', $patientId)->orderBy('id')->each(function ($row) use ($collect): void {
            if ($row->legacy_deleted_at === null) {
                $collect((string) $row->storage_disk, (string) $row->source_key, (int) $row->source_size_bytes);
            }
            $collect((string) $row->storage_disk, (string) $row->destination_key, (int) $row->source_size_bytes);
        });

        return array_values($artifacts);
    }

    private function referencedByAnotherPatient(string $disk, string $key, int $patientId): bool
    {
        if (DB::table('phr_documents')
            ->where('patient_id', '<>', $patientId)->where('storage_disk', $disk)->where('storage_path', $key)->exists()) {
            return true;
        }
        if ($disk === 'phr_dicom' && DB::table('phr_dicom_files')
            ->where('patient_id', '<>', $patientId)->where('r2_key', $key)->exists()) {
            return true;
        }
        if (DB::table('phr_ehi_blobs')
            ->where('patient_id', '<>', $patientId)->where('storage_disk', $disk)->where('storage_path', $key)->exists()
            || DB::table('phr_ehi_uploads')->where('patient_id', '<>', $patientId)
                ->where('storage_disk', $disk)->where('storage_path', $key)->exists()) {
            return true;
        }
        if (DB::table('phr_document_uploads')->where('storage_disk', $disk)
            ->where('patient_id', '<>', $patientId)->where('staging_path', $key)->exists()) {
            return true;
        }
        if (DB::table('phr_exports')
            ->where('patient_id', '<>', $patientId)->where('storage_disk', $disk)->where('storage_path', $key)->exists()
            || DB::table('phr_native_backups')->where('patient_id', '<>', $patientId)
                ->where('storage_disk', $disk)->where('storage_path', $key)->exists()) {
            return true;
        }

        return DB::table('phr_blob_migrations')
            ->where('patient_id', '<>', $patientId)
            ->where('storage_disk', $disk)
            ->where(function ($query) use ($key): void {
                $query->where('source_key', $key)->orWhere('destination_key', $key);
            })->exists();
    }

    private function validStoredKey(string $key): bool
    {
        if ($key === '' || strlen($key) > 1024 || str_starts_with($key, '/') || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            return false;
        }

        $segments = explode('/', str_replace('\\', '/', $key));

        return ! in_array('', $segments, true)
            && ! in_array('.', $segments, true)
            && ! in_array('..', $segments, true);
    }
}

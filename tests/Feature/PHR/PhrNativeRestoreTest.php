<?php

namespace Tests\Feature\PHR;

use App\Jobs\PHR\ApplyPhrNativeRestoreJob;
use App\Jobs\PHR\PreviewPhrNativeRestoreJob;
use App\Models\PhrDocument;
use App\Models\PhrDocumentRelation;
use App\Models\PhrEob;
use App\Models\PhrEobLine;
use App\Models\PhrGoal;
use App\Models\PhrGoalPlanItem;
use App\Models\PhrHealthLog;
use App\Models\PhrHealthLogEntry;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrMedicationFillEvidence;
use App\Models\PhrNativeRecordIdentity;
use App\Models\PhrNativeRestoreAttempt;
use App\Models\PhrOfficeVisit;
use App\Models\PhrOfficeVisitParticipant;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\PhrRespiratoryEvent;
use App\Models\PhrSinusEnrollment;
use App\Models\PhrSinusEventFeedback;
use App\Models\User;
use App\Services\PHR\Encounters\PhrEncounterLinks;
use App\Services\PHR\Encounters\PhrEpisodeLinks;
use App\Services\PHR\Fills\FillEobLinker;
use App\Services\PHR\Fills\FillEobLinkPlanner;
use App\Services\PHR\Import\PhrFhirImporter;
use App\Services\PHR\NativeBackup\NativeRestoreException;
use App\Services\PHR\NativeBackup\PhrNativeBackupService;
use App\Services\PHR\NativeBackup\PhrNativeLifecycleCompatibility;
use App\Services\PHR\NativeBackup\PhrNativeRecordCodec;
use App\Services\PHR\NativeBackup\PhrNativeRestorePlanner;
use App\Services\PHR\NativeBackup\PhrNativeRestoreService;
use App\Services\PHR\NativeBackup\PhrNativeTableCompatibility;
use App\Support\PHR\PhrReviewStatus;
use App\Support\Storage\PhrStorageKey;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;
use ZipArchive;

final class PhrNativeRestoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('phr_documents');
        Storage::fake('phr_dicom');
        Storage::fake('phr_exports');
        Queue::fake();
    }

    public function test_restore_pages_preserve_relationships_and_stable_identities_across_page_boundaries(): void
    {
        // Three document records to a page: a page's bytes hold a chunk of them.
        config(['phr.native_backup_chunk_size' => 3, 'phr.native_page_bytes' => 4500]);
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $documents = [];
        for ($index = 0; $index < 11; $index++) {
            $documents[] = PhrDocument::create(['patient_id' => $patient->id, 'user_id' => $owner->id,
                'title' => 'Synthetic paged document '.$index, 'document_type' => 'other', 'source' => 'manual_upload', 'byte_size' => 0]);
        }
        foreach ([$documents[0], $documents[10]] as $document) {
            PhrEob::create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'source_document_id' => $document->id,
                'import_source' => 'synthetic', 'external_id' => 'paged-'.$document->id, 'claim_type' => 'medical', 'review_status' => 'confirmed']);
        }
        $archive = $this->archiveCopy($patient, (int) $owner->id);
        $identities = PhrNativeRecordIdentity::query()->where('patient_id', $patient->id)->where('record_table', 'phr_documents')->pluck('native_id')->sort()->values()->all();
        // Keep durable identities, but remove their records. The restore must
        // recreate them instead of allocating replacement archive identities.
        DB::table('phr_eobs')->where('patient_id', $patient->id)->delete();
        DB::table('phr_documents')->where('patient_id', $patient->id)->delete();
        $service = app(PhrNativeRestoreService::class);
        $attempt = $service->preview($service->createPreview($this->upload($archive), (int) $owner->id, false));
        self::assertSame([], $attempt->plan_counts_json['blockers']);
        $restored = $service->apply($attempt);
        self::assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $restored->status);
        self::assertSame($identities, PhrNativeRecordIdentity::query()->where('patient_id', $patient->id)->where('record_table', 'phr_documents')->pluck('native_id')->sort()->values()->all());
        self::assertSame(11, PhrDocument::where('patient_id', $patient->id)->count());
        self::assertSame(['Synthetic paged document 0', 'Synthetic paged document 10'], DB::table('phr_eobs')->join('phr_documents', 'phr_documents.id', '=', 'phr_eobs.source_document_id')->where('phr_eobs.patient_id', $patient->id)->orderBy('phr_eobs.id')->pluck('phr_documents.title')->all());
        self::assertSame(0, PhrNativeRecordIdentity::where('patient_id', $patient->id)->whereNull('restored_at')->whereNotNull('restore_attempt_id')->count());

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $service->preview($service->createPreview($this->upload($archive), (int) $owner->id, false));
        $identityInserts = 0;
        DB::listen(static function (QueryExecuted $event) use (&$identityInserts): void {
            if (str_starts_with(str_replace(['"', '`'], '', $event->sql), 'insert into phr_native_record_identities ')) {
                $identityInserts++;
            }
        });
        $restored = $service->apply($attempt);
        self::assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $restored->status);
        self::assertNotSame($patient->id, $restored->target_patient_root_id);
        self::assertSame($identities, PhrNativeRecordIdentity::where('patient_id', $restored->target_patient_root_id)->where('record_table', 'phr_documents')->pluck('native_id')->sort()->values()->all());
        self::assertLessThanOrEqual(8, $identityInserts, 'Fresh identities are inserted once per bounded page, not once per record.');
        self::assertSame(2, DB::table('phr_eobs')->join('phr_documents', 'phr_documents.id', '=', 'phr_eobs.source_document_id')->where('phr_eobs.patient_id', $restored->target_patient_root_id)->count());
        @unlink($archive);
    }

    public function test_restore_identity_collision_rolls_back_without_repointing_another_patient(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $document = PhrDocument::create(['patient_id' => $patient->id, 'user_id' => $owner->id,
            'title' => 'Synthetic collision document', 'document_type' => 'other', 'source' => 'manual_upload', 'byte_size' => 0]);
        $archive = $this->archiveCopy($patient, (int) $owner->id);
        $nativeId = PhrNativeRecordIdentity::where('patient_id', $patient->id)->where('record_table', 'phr_documents')->where('record_id', $document->id)->value('native_id');
        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $otherPatient = $this->patientWithOwnerGrant((int) $owner->id);
        $otherDocument = PhrDocument::create(['patient_id' => $otherPatient->id, 'user_id' => $owner->id,
            'title' => 'Synthetic unrelated document', 'document_type' => 'other', 'source' => 'manual_upload', 'byte_size' => 0]);
        $identity = PhrNativeRecordIdentity::where('patient_id', $otherPatient->id)->where('record_table', 'phr_documents')->where('record_id', $otherDocument->id)->firstOrFail();
        $identity->update(['native_id' => $nativeId]);
        $before = $identity->getRawOriginal();
        $service = app(PhrNativeRestoreService::class);
        $attempt = $service->preview($service->createPreview($this->upload($archive), (int) $owner->id, false));
        try {
            $service->apply($attempt);
            self::fail('A UUID collision must fail the whole restore transaction.');
        } catch (NativeRestoreException $exception) {
            self::assertSame('internal_error', $exception->failureCategory);
        }
        self::assertSame($before, $identity->fresh()->getRawOriginal());
        self::assertSame(1, PhrPatient::where('owner_user_id', $owner->id)->count());
        self::assertSame(1, PhrDocument::where('patient_id', $otherPatient->id)->count());
        self::assertSame(PhrNativeRestoreAttempt::STATUS_FAILED, $attempt->fresh()->status);
        @unlink($archive);
    }

    public function test_queue_retry_window_exceeds_native_restore_timeouts(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');

        $this->assertGreaterThan((new PreviewPhrNativeRestoreJob(1))->timeout, $retryAfter);
        $this->assertGreaterThan((new ApplyPhrNativeRestoreJob(1))->timeout, $retryAfter);
    }

    public function test_owner_can_preview_restore_into_empty_database_apply_and_reimport_idempotently(): void
    {
        $owner = $this->createUser();
        $reviewer = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $reviewer->id,
            'access_level' => PhrPatientUserAccess::LEVEL_VIEWER,
            'granted_by_user_id' => $owner->id,
            'granted_at' => now(),
        ]);
        $documentBytes = 'synthetic native restore artifact';
        Storage::disk('phr_documents')->put('fixtures/native-restore-source.bin', $documentBytes);
        PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'uploaded_by_user_id' => $owner->id,
            'title' => 'Synthetic restore source',
            'document_type' => 'other',
            'original_filename' => 'synthetic-source.bin',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => 'fixtures/native-restore-source.bin',
            'mime_type' => 'application/octet-stream',
            'byte_size' => strlen($documentBytes),
            'file_hash' => hash('sha256', $documentBytes),
            'source' => 'manual_upload',
        ]);
        $dicomBytes = 'synthetic dicom bytes';
        Storage::disk('phr_dicom')->put('fixtures/dicom/SERIES/IMAGE1.dcm', $dicomBytes);
        $uploadId = DB::table('phr_dicom_uploads')->insertGetId([
            'patient_id' => $patient->id,
            'uploaded_by_user_id' => $owner->id,
            'status' => 'processed',
            'total_files' => 1,
            'stored_files' => 1,
            'total_bytes' => strlen($dicomBytes),
            'stored_bytes' => strlen($dicomBytes),
            'r2_prefix' => 'fixtures/dicom',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('phr_dicom_files')->insert([
            'patient_id' => $patient->id,
            'upload_id' => $uploadId,
            'file_kind' => 'dicom',
            'r2_key' => 'fixtures/dicom/SERIES/IMAGE1.dcm',
            'original_relative_path' => 'SERIES/IMAGE1.dcm',
            'original_path_hash' => hash('sha256', 'SERIES/IMAGE1.dcm'),
            'original_filename' => 'IMAGE1.dcm',
            'mime_type' => 'application/dicom',
            'file_size_bytes' => strlen($dicomBytes),
            'sha256' => hash('sha256', $dicomBytes),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $archiveSize = filesize($archivePath);
        $this->assertIsInt($archiveSize);

        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $upload = $this->actingAs($owner)->postJson('/api/phr/data-hub/native-restores/uploads', [
            'source_file_size_bytes' => $archiveSize,
            'restore_access_grants' => false,
        ])->assertCreated()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('restore.status', PhrNativeRestoreAttempt::STATUS_UPLOADING)
            ->assertJsonPath('restore.uploaded_bytes', 0);
        $this->assertStringContainsString('"tables":{}', (string) $upload->getContent());
        $attemptId = (int) $upload->json('restore.id');

        $this->actingAs($owner)->post("/api/phr/data-hub/native-restores/{$attemptId}/chunks", [
            'chunk' => $this->upload($archivePath),
            'offset' => 0,
        ])->assertOk()->assertJsonPath('restore.uploaded_bytes', $archiveSize);
        $queuedPreview = $this->actingAs($owner)->postJson("/api/phr/data-hub/native-restores/{$attemptId}/preview")
            ->assertAccepted()
            ->assertJsonPath('restore.status', PhrNativeRestoreAttempt::STATUS_PREVIEW_PENDING)
            ->assertJsonPath('restore.target', null);
        $this->assertStringContainsString('"tables":{}', (string) $queuedPreview->getContent());

        Queue::assertPushed(PreviewPhrNativeRestoreJob::class, fn (PreviewPhrNativeRestoreJob $job): bool => $job->attemptId === $attemptId);
        app(PhrNativeRestoreService::class)->preview(PhrNativeRestoreAttempt::query()->findOrFail($attemptId));
        $preview = $this->actingAs($owner)->getJson("/api/phr/data-hub/native-restores/{$attemptId}")
            ->assertOk()
            ->assertJsonPath('restore.status', PhrNativeRestoreAttempt::STATUS_PREVIEW_READY)
            ->assertJsonPath('restore.target', 'new_patient')
            ->assertJsonPath('restore.blockers', []);

        $digest = (string) $preview->json('restore.plan_digest');
        $this->assertSame(1, $preview->json('restore.tables.phr_patients.create'));
        $this->assertSame(1, $preview->json('restore.tables.phr_documents.create'));
        $this->assertSame(2, $preview->json('restore.artifacts.create'));
        $this->assertSame(1, $preview->json('restore.tables.phr_patient_user_access.create'));
        $this->assertSame(1, $preview->json('restore.tables.phr_patient_user_access.skip'));
        $this->assertSame(1, $preview->json('restore.access_grant_count'));

        $this->actingAs($owner)->postJson("/api/phr/data-hub/native-restores/{$attemptId}/apply", [
            'confirmation' => 'RESTORE',
            'plan_digest' => $digest,
            'restore_access_grants' => false,
        ])->assertAccepted()
            ->assertJsonPath('restore.status', PhrNativeRestoreAttempt::STATUS_PENDING);
        Queue::assertPushed(ApplyPhrNativeRestoreJob::class, fn (ApplyPhrNativeRestoreJob $job): bool => $job->attemptId === $attemptId);

        $attempt = PhrNativeRestoreAttempt::query()->findOrFail($attemptId);
        app(PhrNativeRestoreService::class)->apply($attempt);
        $attempt->refresh();
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->status);
        $this->assertNotNull($attempt->target_patient_root_id);
        $this->assertNull($attempt->source_storage_path);
        $this->assertDatabaseHas('phr_patient_user_access', [
            'patient_id' => $attempt->target_patient_root_id,
            'user_id' => $owner->id,
            'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
        ]);
        $this->assertDatabaseMissing('phr_patient_user_access', [
            'patient_id' => $attempt->target_patient_root_id,
            'user_id' => $reviewer->id,
        ]);
        $this->assertGreaterThan(
            0,
            PhrNativeRecordIdentity::query()
                ->where('patient_id', $attempt->target_patient_root_id)
                ->whereNotNull('restored_at')
                ->count(),
        );
        $restoredDocument = PhrDocument::withTrashed()->where('patient_id', $attempt->target_patient_root_id)->sole();
        $this->assertSame($documentBytes, Storage::disk(PhrDocument::STORAGE_DISK)->get((string) $restoredDocument->storage_path));
        $restoredDicom = DB::table('phr_dicom_files')->where('patient_id', $attempt->target_patient_root_id)->sole();
        $this->assertStringEndsWith('/SERIES/IMAGE1.dcm', $restoredDicom->r2_key);
        $this->assertSame($dicomBytes, Storage::disk('phr_dicom')->get($restoredDicom->r2_key));

        $secondAttempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $second = $this->actingAs($owner)->getJson("/api/phr/data-hub/native-restores/{$secondAttempt->id}")
            ->assertOk()
            ->assertJsonPath('restore.target', 'existing_patient')
            ->assertJsonPath('restore.blockers', []);
        $this->assertSame(1, $second->json('restore.tables.phr_patients.skip'));
        $this->assertSame(1, $second->json('restore.tables.phr_documents.skip'));
        $this->assertSame(2, $second->json('restore.artifacts.skip'));
        $this->assertSame(2, $second->json('restore.tables.phr_patient_user_access.skip'));

        @unlink($archivePath);
    }

    public function test_attempts_are_actor_scoped_and_changed_data_fails_before_mutation(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $attemptId = (int) $attempt->id;

        $this->actingAs($other)->getJson("/api/phr/data-hub/native-restores/{$attemptId}")->assertNotFound();
        $this->actingAs($other)->postJson("/api/phr/data-hub/native-restores/{$attemptId}/apply", [
            'confirmation' => 'RESTORE',
            'plan_digest' => $attempt->plan_digest,
            'restore_access_grants' => false,
        ])->assertNotFound();

        $patient->update(['relationship' => 'synthetic-updated']);
        $attempt->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING]);
        try {
            app(PhrNativeRestoreService::class)->apply($attempt);
            $this->fail('Expected a changed preview to fail closed.');
        } catch (NativeRestoreException $exception) {
            $this->assertSame('preview_changed', $exception->failureCategory);
        }
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_FAILED, $attempt->refresh()->status);
        $this->assertSame('synthetic-updated', $patient->refresh()->relationship);

        @unlink($archivePath);
    }

    public function test_chunk_upload_is_actor_scoped_ordered_and_must_be_complete_before_preview(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $started = $this->actingAs($owner)->postJson('/api/phr/data-hub/native-restores/uploads', [
            'source_file_size_bytes' => 2,
            'restore_access_grants' => false,
        ])->assertCreated();
        $attemptId = (int) $started->json('restore.id');

        $this->actingAs($other)->post("/api/phr/data-hub/native-restores/{$attemptId}/chunks", [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'ab'),
            'offset' => 0,
        ])->assertNotFound();
        $this->actingAs($owner)->post("/api/phr/data-hub/native-restores/{$attemptId}/chunks", [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'b'),
            'offset' => 1,
        ])->assertConflict()->assertJsonPath('error', 'upload_state_invalid');
        $this->actingAs($owner)->postJson("/api/phr/data-hub/native-restores/{$attemptId}/preview")
            ->assertConflict()->assertJsonPath('error', 'upload_incomplete');

        $this->actingAs($owner)->post("/api/phr/data-hub/native-restores/{$attemptId}/chunks", [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'ab'),
            'offset' => 0,
        ])->assertOk()->assertJsonPath('restore.uploaded_bytes', 2);
        $this->actingAs($owner)->postJson("/api/phr/data-hub/native-restores/{$attemptId}/preview")
            ->assertAccepted()->assertJsonPath('restore.status', PhrNativeRestoreAttempt::STATUS_PREVIEW_PENDING);
    }

    public function test_bytes_of_an_append_that_never_committed_are_dropped_so_the_resend_succeeds(): void
    {
        $owner = $this->createUser();
        $attemptId = (int) $this->actingAs($owner)->postJson('/api/phr/data-hub/native-restores/uploads', [
            'source_file_size_bytes' => 4,
            'restore_access_grants' => false,
        ])->assertCreated()->json('restore.id');
        $chunks = "/api/phr/data-hub/native-restores/{$attemptId}/chunks";
        $this->actingAs($owner)->post($chunks, ['chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'ab'), 'offset' => 0])->assertOk();
        $attempt = PhrNativeRestoreAttempt::query()->findOrFail($attemptId);
        $path = Storage::disk($attempt->source_storage_disk)->path((string) $attempt->source_storage_path);
        // A second append reached the file, but its row update rolled back.
        file_put_contents($path, 'cd', FILE_APPEND);

        $this->actingAs($owner)->post($chunks, ['chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'cd'), 'offset' => 2])
            ->assertOk()->assertJsonPath('restore.uploaded_bytes', 4);
        $this->assertSame('abcd', file_get_contents($path));
    }

    public function test_records_created_after_a_backup_remain_outside_its_conflict_set(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        DB::table('phr_conditions')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'name' => 'Synthetic newer condition',
            'clinical_status' => 'active',
            'verification_status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $preview = $this->actingAs($owner)->getJson("/api/phr/data-hub/native-restores/{$attempt->id}")
            ->assertOk()->assertJsonPath('restore.blockers', []);

        $this->assertSame(0, $preview->json('restore.tables.phr_conditions.create'));
        $this->assertDatabaseHas('phr_conditions', ['name' => 'Synthetic newer condition']);
        @unlink($archivePath);
    }

    public function test_a_record_deleted_after_backup_is_planned_and_recreated_with_its_stable_identity(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $healthLogId = DB::table('phr_health_logs')->insertGetId([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'created_by_user_id' => $owner->id,
            'name' => 'Synthetic archived health log',
            'kind' => 'custom',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $healthLogUpdatedAt = DB::table('phr_health_logs')->where('id', $healthLogId)->value('updated_at');
        $healthLogEntryId = DB::table('phr_health_log_entries')->insertGetId([
            'health_log_id' => $healthLogId,
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'recorded_by_user_id' => $owner->id,
            'occurred_at' => now(),
            'title' => 'Synthetic archived health entry',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conditionId = DB::table('phr_conditions')->insertGetId([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'name' => 'Synthetic archived condition',
            'clinical_status' => 'active',
            'verification_status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $nativeId = DB::table('phr_native_record_identities')
            ->where('patient_id', $patient->id)
            ->where('record_table', 'phr_conditions')
            ->where('record_id', $conditionId)
            ->value('native_id');
        $this->assertIsString($nativeId);
        DB::table('phr_conditions')->where('id', $conditionId)->delete();
        DB::table('phr_health_log_entries')->where('id', $healthLogEntryId)->delete();

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame([], $attempt->plan_counts_json['blockers']);
        $this->assertSame(1, $attempt->plan_counts_json['tables']['phr_conditions']['create']);
        $this->assertSame(1, $attempt->plan_counts_json['tables']['phr_health_log_entries']['create']);
        $attempt->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING]);
        app(PhrNativeRestoreService::class)->apply($attempt);

        $restoredId = DB::table('phr_conditions')->where('patient_id', $patient->id)->value('id');
        $this->assertIsInt($restoredId);
        $this->assertDatabaseHas('phr_native_record_identities', [
            'patient_id' => $patient->id,
            'record_table' => 'phr_conditions',
            'record_id' => $restoredId,
            'native_id' => $nativeId,
        ]);
        $this->assertNotNull(
            PhrNativeRecordIdentity::query()
                ->where('patient_id', $patient->id)
                ->where('record_table', 'phr_conditions')
                ->where('record_id', $restoredId)
                ->value('restored_at'),
        );
        $attempt->refresh();
        $healthLogIdentity = PhrNativeRecordIdentity::query()
            ->where('patient_id', $patient->id)
            ->where('record_table', 'phr_health_logs')
            ->where('record_id', $healthLogId)
            ->sole();
        $this->assertSame($attempt->id, $healthLogIdentity->restore_attempt_id);
        $this->assertSame(
            $attempt->completed_at?->toDateTimeString(),
            $healthLogIdentity->restored_at?->toDateTimeString(),
        );
        $this->assertSame(
            (string) $healthLogUpdatedAt,
            (string) DB::table('phr_health_logs')->where('id', $healthLogId)->value('updated_at'),
        );
        @unlink($archivePath);
    }

    public function test_expired_sources_are_purged_without_pruning_active_attempt_metadata(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $storedPath = (string) $attempt->source_storage_path;
        $attempt->update(['expires_at' => now()->subMinute()]);

        $this->artisan('phr:native-restores:purge')->assertSuccessful();

        Storage::disk('phr_exports')->assertMissing($storedPath);
        $this->assertNull($attempt->refresh()->source_storage_path);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_FAILED, $attempt->status);
        $this->assertSame('preview_expired', $attempt->failure_category);
        @unlink($archivePath);
    }

    public function test_purge_publishes_a_stale_finalizing_watermark_before_expiring_its_source(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $storedPath = (string) $attempt->source_storage_path;
        $identity = PhrNativeRecordIdentity::query()
            ->where('patient_id', $patient->id)
            ->where('record_table', 'phr_patients')
            ->where('record_id', $patient->id)
            ->sole();
        $identity->update([
            'restore_attempt_id' => $attempt->id,
            'restored_at' => null,
        ]);
        $attempt->update([
            'status' => PhrNativeRestoreAttempt::STATUS_FINALIZING,
            'expires_at' => now()->subMinute(),
        ]);
        DB::table('phr_native_restore_attempts')->where('id', $attempt->id)->update([
            'updated_at' => now()->subHours(3),
        ]);

        $this->artisan('phr:native-restores:purge')->assertSuccessful();

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status);
        $this->assertNotNull($attempt->completed_at);
        $this->assertNotNull($identity->refresh()->restored_at);
        $this->assertNull($attempt->source_storage_path);
        Storage::disk('phr_exports')->assertMissing($storedPath);
        @unlink($archivePath);
    }

    public function test_object_storage_failure_rolls_back_the_entire_patient_graph(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $bytes = 'synthetic rollback artifact';
        Storage::disk('phr_documents')->put('fixtures/rollback-source.bin', $bytes);
        PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'title' => 'Synthetic rollback source',
            'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => 'fixtures/rollback-source.bin',
            'byte_size' => strlen($bytes),
            'file_hash' => hash('sha256', $bytes),
            'source' => 'manual_upload',
        ]);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $attempt->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING]);

        $exportsDisk = Storage::disk('phr_exports');
        $failingDisk = Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('put')->andReturn(false);
        $failingDisk->shouldReceive('delete')->andReturn(true);
        Storage::shouldReceive('disk')->with('phr_exports')->andReturn($exportsDisk);
        Storage::shouldReceive('disk')->with(PhrDocument::STORAGE_DISK)->andReturn($failingDisk);

        try {
            app(PhrNativeRestoreService::class)->apply($attempt);
            $this->fail('Expected synthetic object storage failure.');
        } catch (NativeRestoreException $exception) {
            $this->assertSame('artifact_write_failed', $exception->failureCategory);
        }

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_FAILED, $attempt->refresh()->status);
        $this->assertSame('artifact_write_failed', $attempt->failure_category);
        $this->assertDatabaseCount('phr_patients', 0);
        $this->assertDatabaseCount('phr_documents', 0);
        @unlink($archivePath);
    }

    public function test_future_schema_and_unexpected_zip_entries_fail_closed_with_fixed_audit_categories(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $futurePath = $this->archiveCopy($patient, (int) $owner->id);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($futurePath));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest['schemaVersion'] = 2;
        $zip->deleteName('manifest.json');
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();

        $future = app(PhrNativeRestoreService::class)->createPreview($this->upload($futurePath), (int) $owner->id, false);
        try {
            app(PhrNativeRestoreService::class)->preview($future);
            $this->fail('Future schemas must fail closed.');
        } catch (NativeRestoreException $exception) {
            $this->assertSame('unsupported_schema', $exception->failureCategory);
        }
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_FAILED, $future->refresh()->status);
        $this->assertSame('unsupported_schema', $future->failure_category);

        $extraPath = $this->archiveCopy($patient, (int) $owner->id);
        $this->assertTrue($zip->open($extraPath));
        $zip->addFromString('../synthetic.txt', 'synthetic');
        $zip->close();
        $extra = app(PhrNativeRestoreService::class)->createPreview($this->upload($extraPath), (int) $owner->id, false);
        try {
            app(PhrNativeRestoreService::class)->preview($extra);
            $this->fail('Unexpected ZIP entries must fail closed.');
        } catch (NativeRestoreException $exception) {
            $this->assertSame('invalid_archive', $exception->failureCategory);
        }
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_FAILED, $extra->refresh()->status);
        $this->assertSame('invalid_archive', $extra->failure_category);

        @unlink($futurePath);
        @unlink($extraPath);
    }

    public function test_file_backed_document_without_its_artifact_fails_closed(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $bytes = 'synthetic required document bytes';
        Storage::disk('phr_documents')->put('fixtures/required-document.bin', $bytes);
        PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'title' => 'Synthetic required document',
            'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => 'fixtures/required-document.bin',
            'byte_size' => strlen($bytes),
            'file_hash' => hash('sha256', $bytes),
            'source' => 'manual_upload',
        ]);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archivePath));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $artifact = collect($manifest['artifacts'])->firstWhere('kind', 'document');
        $this->assertIsArray($artifact);
        $this->assertTrue($zip->deleteName((string) $artifact['path']));
        $manifest['artifacts'] = array_values(array_filter(
            $manifest['artifacts'],
            static fn (array $candidate): bool => $candidate['path'] !== $artifact['path'],
        ));
        $this->assertTrue($zip->deleteName('manifest.json'));
        $this->assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        $zip->close();

        $attempt = app(PhrNativeRestoreService::class)->createPreview($this->upload($archivePath), (int) $owner->id, false);
        try {
            app(PhrNativeRestoreService::class)->preview($attempt);
            $this->fail('A file-backed document must retain its artifact.');
        } catch (NativeRestoreException $exception) {
            $this->assertSame('invalid_archive', $exception->failureCategory);
        }
        $this->assertSame('invalid_archive', $attempt->refresh()->failure_category);
        @unlink($archivePath);
    }

    public function test_non_owner_share_cannot_be_restored_with_owner_access(): void
    {
        $owner = $this->createUser();
        $reviewer = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $reviewer->id,
            'access_level' => PhrPatientUserAccess::LEVEL_VIEWER,
            'granted_by_user_id' => $owner->id,
            'granted_at' => now(),
        ]);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_patient_user_access', static function (array $record): array {
            if (($record['attributes']['access_level'] ?? null) === PhrPatientUserAccess::LEVEL_VIEWER) {
                $record['attributes']['access_level'] = PhrPatientUserAccess::LEVEL_OWNER;
            }

            return $record;
        });

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id, true);
        $this->assertContains('invalid_access_grant', $attempt->plan_counts_json['blockers']);
        $this->assertSame(1, $attempt->plan_counts_json['tables']['phr_patient_user_access']['block']);
        @unlink($archivePath);
    }

    public function test_apply_dispatch_failure_moves_the_attempt_to_a_terminal_state(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        Queue::getFacadeRoot()->beforePushing(static function (object $job): void {
            if ($job instanceof ApplyPhrNativeRestoreJob) {
                throw new \RuntimeException('Synthetic queue outage.');
            }
        });

        $queued = app(PhrNativeRestoreService::class)->queue(
            $attempt,
            (int) $owner->id,
            (string) $attempt->plan_digest,
            false,
        );

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_FAILED, $queued->status);
        $this->assertSame('restore_queue_failed', $queued->failure_category);
        $this->assertNotNull($queued->completed_at);
        @unlink($archivePath);
    }

    public function test_source_cleanup_failure_cannot_reverse_a_committed_restore(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $bytes = 'synthetic committed artifact';
        Storage::disk('phr_documents')->put('fixtures/committed-source.bin', $bytes);
        PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'title' => 'Synthetic committed source',
            'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => 'fixtures/committed-source.bin',
            'byte_size' => strlen($bytes),
            'file_hash' => hash('sha256', $bytes),
            'source' => 'manual_upload',
        ]);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $attempt->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING]);

        $exportsDisk = Storage::disk('phr_exports');
        $documentsDisk = Storage::disk('phr_documents');
        $sourceStream = $exportsDisk->readStream((string) $attempt->source_storage_path);
        $this->assertIsResource($sourceStream);
        $failingCleanupDisk = Mockery::mock(Filesystem::class);
        $failingCleanupDisk->shouldReceive('readStream')->andReturn($sourceStream);
        $failingCleanupDisk->shouldReceive('delete')->andReturn(false);
        Storage::shouldReceive('disk')->with('phr_exports')->andReturn($failingCleanupDisk);
        Storage::shouldReceive('disk')->with(PhrDocument::STORAGE_DISK)->andReturn($documentsDisk);

        $completed = app(PhrNativeRestoreService::class)->apply($attempt);

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $completed->status);
        $this->assertNotNull($completed->source_storage_path);
        $restoredDocument = PhrDocument::withTrashed()->where('patient_id', $completed->target_patient_root_id)->sole();
        $this->assertSame($bytes, $documentsDisk->get((string) $restoredDocument->storage_path));
        @unlink($archivePath);
    }

    public function test_restore_audit_schema_has_no_free_text_or_clinical_columns(): void
    {
        $columns = Schema::getColumnListing('phr_native_restore_attempts');
        sort($columns);
        $expected = [
            'access_grant_count', 'actor_user_id', 'archive_sha256', 'completed_at', 'created_at',
            'expires_at', 'failure_category', 'id', 'patient_native_id', 'plan_counts_json',
            'plan_digest', 'restore_access_grants', 'schema_version', 'source_file_size_bytes',
            'source_storage_disk', 'source_storage_path', 'status', 'target_patient_root_id', 'updated_at',
            'uploaded_bytes',
        ];
        sort($expected);
        $this->assertSame($expected, $columns);
    }

    public function test_restore_audit_retention_prunes_terminal_metadata_and_anonymizes_recent_actor(): void
    {
        $owner = $this->createUser();
        $old = now()->subDays(3000);
        $oldSuccess = $this->restoreAudit((int) $owner->id, PhrNativeRestoreAttempt::STATUS_COMPLETED, $old);
        $oldFailure = $this->restoreAudit((int) $owner->id, PhrNativeRestoreAttempt::STATUS_FAILED, $old);
        $recent = $this->restoreAudit((int) $owner->id, PhrNativeRestoreAttempt::STATUS_COMPLETED, now()->subDay());

        $this->artisan('phr:data-hub:prune-audits', ['--dry-run' => true])
            ->expectsOutputToContain('restore_success=1 restore_failure=1')
            ->assertSuccessful();
        $this->artisan('phr:data-hub:prune-audits')->assertSuccessful();
        $this->assertDatabaseMissing('phr_native_restore_attempts', ['id' => $oldSuccess->id]);
        $this->assertDatabaseMissing('phr_native_restore_attempts', ['id' => $oldFailure->id]);
        $this->assertDatabaseHas('phr_native_restore_attempts', ['id' => $recent->id]);

        $owner->delete();
        $this->assertDatabaseHas('phr_native_restore_attempts', ['id' => $recent->id, 'actor_user_id' => null]);
    }

    public function test_an_archive_written_before_the_record_lifecycle_still_restores(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        DB::table('phr_lab_results')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'test_name' => 'Synthetic legacy panel',
            'analyte' => 'WBC',
            'value' => '5.5',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        // Forge the pre-lifecycle shape: an archive downloaded before the
        // columns existed has no deleted_at or retracted_at at all, and its
        // content hash was taken over that smaller attribute set. A round trip
        // cannot reproduce this, because it always writes and reads the same
        // schema -- which is exactly why the regression was invisible.
        $this->mutateTableRecords($archivePath, 'phr_lab_results', static function (array $record): array {
            unset($record['attributes']['deleted_at'], $record['attributes']['retracted_at']);

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);

        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);

        $restored = DB::table('phr_lab_results')->where('analyte', 'WBC')->first();
        $this->assertNotNull($restored);
        // The absent attributes restore as the value such a row always had.
        $this->assertNull($restored->deleted_at);
        $this->assertNull($restored->retracted_at);
    }

    public function test_a_legacy_archive_recognises_an_unchanged_row_instead_of_conflicting(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        DB::table('phr_lab_results')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'test_name' => 'Synthetic legacy panel',
            'analyte' => 'HGB',
            'value' => '13.1',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_lab_results', static function (array $record): array {
            unset($record['attributes']['deleted_at'], $record['attributes']['retracted_at']);

            return $record;
        });

        // Nothing changed since the backup. The archive hashes its record over a
        // smaller attribute set than the current row projects, so without
        // normalizing the absent lifecycle values to null every legacy record
        // would read as a conflict against the very row it came from.
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $plan = $attempt->refresh()->plan_counts_json;
        $this->assertIsArray($plan);
        $this->assertSame(0, $plan['tables']['phr_lab_results']['block'] ?? -1);
        $this->assertSame(1, $plan['tables']['phr_lab_results']['skip'] ?? 0);
    }

    public function test_a_legacy_archive_conflicts_with_a_row_that_has_since_been_deleted(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        DB::table('phr_lab_results')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'test_name' => 'Synthetic legacy panel',
            'analyte' => 'RBC',
            'value' => '4.2',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_lab_results', static function (array $record): array {
            unset($record['attributes']['deleted_at'], $record['attributes']['retracted_at']);

            return $record;
        });

        // The person deleted the record after taking the backup. Restoring must
        // report a conflict rather than quietly bringing it back.
        DB::table('phr_lab_results')->where('analyte', 'RBC')->update(['deleted_at' => now()]);

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $plan = $attempt->refresh()->plan_counts_json;
        $this->assertIsArray($plan);
        $this->assertSame(1, $plan['tables']['phr_lab_results']['block'] ?? 0);
        $this->assertSame(0, $plan['tables']['phr_lab_results']['skip'] ?? -1);
    }

    public function test_an_archived_legacy_document_source_restores_as_an_allowed_source(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        foreach (['Synthetic legacy upload', 'Synthetic legacy fhir'] as $title) {
            $this->metadataOnlyDocument($patient, (int) $owner->id, $title);
        }

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        // An archive taken before the source rule holds the free-text values
        // that rows then had. Refusing it would make the backup unrestorable.
        $this->mutateTableRecords($archivePath, 'phr_documents', static function (array $record): array {
            $record['attributes']['source'] = $record['attributes']['title'] === 'Synthetic legacy fhir'
                ? 'fhir'
                : 'outlook_email_attachment';

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);

        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $this->assertSame(
            ['Synthetic legacy fhir' => 'fhir_import', 'Synthetic legacy upload' => 'manual_upload'],
            DB::table('phr_documents')->orderBy('title')->pluck('source', 'title')->all(),
        );
    }

    public function test_an_archived_legacy_document_source_matches_its_migrated_row_instead_of_conflicting(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->metadataOnlyDocument($patient, (int) $owner->id, 'Synthetic migrated upload');

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_documents', static function (array $record): array {
            $record['attributes']['source'] = 'onedrive_manual_review';

            return $record;
        });

        // The current row is what the data migration made of the archived one,
        // so the archived record must read as unchanged, not as a conflict.
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $plan = $attempt->refresh()->plan_counts_json;
        $this->assertIsArray($plan);
        $this->assertSame(0, $plan['tables']['phr_documents']['block'] ?? -1);
        $this->assertSame(1, $plan['tables']['phr_documents']['skip'] ?? 0);
    }

    public function test_an_archived_legacy_document_type_restores_as_an_allowed_type(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        foreach (['Synthetic legacy general', 'Synthetic legacy spaced'] as $title) {
            $this->metadataOnlyDocument($patient, (int) $owner->id, $title);
        }

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        // A raw insert that omitted the column stored the old `general`
        // default; restore writes rows the same raw way, so it must map the
        // value rather than bring it back or refuse the archive.
        $this->mutateTableRecords($archivePath, 'phr_documents', static function (array $record): array {
            $record['attributes']['document_type'] = $record['attributes']['title'] === 'Synthetic legacy spaced'
                ? 'Lab Report'
                : 'general';

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);

        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $this->assertSame(
            ['Synthetic legacy general' => 'other', 'Synthetic legacy spaced' => 'lab_report'],
            DB::table('phr_documents')->orderBy('title')->pluck('document_type', 'title')->all(),
        );
    }

    public function test_an_archived_legacy_document_type_matches_its_mapped_row_instead_of_conflicting(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->metadataOnlyDocument($patient, (int) $owner->id, 'Synthetic mapped type');
        $this->assertSame('other', DB::table('phr_documents')->value('document_type'));

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_documents', static function (array $record): array {
            $record['attributes']['document_type'] = 'general';

            return $record;
        });

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $plan = $attempt->refresh()->plan_counts_json;
        $this->assertIsArray($plan);
        $this->assertSame(0, $plan['tables']['phr_documents']['block'] ?? -1);
        $this->assertSame(1, $plan['tables']['phr_documents']['skip'] ?? 0);
    }

    public function test_a_stored_legacy_document_type_matches_its_own_unchanged_archive_instead_of_conflicting(): void
    {
        // No migration rewrites stored types, so a row can still hold the old
        // `general` default. Restore maps the archived copy; it must map the
        // current row the same way before comparing, or an unchanged backup of
        // that row would block the whole restore.
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->metadataOnlyDocument($patient, (int) $owner->id, 'Synthetic stored legacy type');
        DB::table('phr_documents')->where('patient_id', $patient->id)->update(['document_type' => 'general']);

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $plan = $attempt->refresh()->plan_counts_json;
        $this->assertIsArray($plan);
        $this->assertSame(0, $plan['tables']['phr_documents']['block'] ?? -1);
        $this->assertSame(1, $plan['tables']['phr_documents']['skip'] ?? 0);
    }

    public function test_an_archived_doubled_lab_reference_range_restores_once(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        foreach (['Synthetic screen' => 'NEG', 'Synthetic count' => '11', 'Synthetic protein' => '13.6 - 17.5', 'Synthetic fraction' => '4.3 - 5.6 PERCENT'] as $analyte => $range) {
            $this->labWithRange($patient, (int) $owner->id, $analyte, $range);
        }
        DB::table('phr_lab_results')->where('analyte', 'Synthetic fraction')->update(['range_unit' => 'PERCENT']);

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        // An archive taken before the repair migration holds the doubled text
        // the one-off load wrote.
        $this->mutateTableRecords($archivePath, 'phr_lab_results', static function (array $record): array {
            if ($record['attributes']['reference_range_text'] === 'NEG') {
                $record['attributes']['reference_range_text'] = 'NEGNEG';
            }
            if ($record['attributes']['reference_range_text'] === '4.3 - 5.6 PERCENT') {
                $record['attributes']['reference_range_text'] = '4.3 - 5.6 PERCENTPERCENTPERCENT';
            }

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);

        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);

        $this->assertSame(
            ['Synthetic count' => '11', 'Synthetic fraction' => '4.3 - 5.6 PERCENT', 'Synthetic protein' => '13.6 - 17.5', 'Synthetic screen' => 'NEG'],
            DB::table('phr_lab_results')->orderBy('analyte')->pluck('reference_range_text', 'analyte')->all(),
        );
    }

    public function test_an_archived_doubled_lab_reference_range_matches_its_repaired_row_instead_of_conflicting(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->labWithRange($patient, (int) $owner->id, 'Synthetic organism', 'Not Detected');

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_lab_results', static function (array $record): array {
            $record['attributes']['reference_range_text'] = 'Not DetectedNot Detected';

            return $record;
        });

        // The current row is what the repair migration made of the archived
        // one, updated_at included, so the archived record must read as
        // unchanged, not as a conflict.
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $plan = $attempt->refresh()->plan_counts_json;
        $this->assertIsArray($plan);
        $this->assertSame(0, $plan['tables']['phr_lab_results']['block'] ?? -1);
        $this->assertSame(1, $plan['tables']['phr_lab_results']['skip'] ?? 0);
    }

    public function test_real_names_survive_a_round_trip_and_an_older_archive_restores_without_them(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $patient->update(['real_names' => ['Synthetic Real Name', 'Synthetic Other Name']]);

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        // An archive downloaded before the attribute existed has none.
        $this->mutateTableRecords($older, 'phr_patients', static function (array $record): array {
            unset($record['attributes']['real_names']);

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $target = (int) $attempt->refresh()->target_patient_root_id;
        $this->assertSame(['Synthetic Real Name', 'Synthetic Other Name'], PhrPatient::query()->findOrFail($target)->real_names);

        DB::table('phr_patients')->where('id', $target)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $this->assertNull(PhrPatient::query()->findOrFail((int) $olderAttempt->refresh()->target_patient_root_id)->real_names);
    }

    public function test_lab_bound_inclusiveness_survives_a_round_trip_and_an_older_archive_restores_without_it(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        foreach (['Synthetic at most' => [null, true], 'Synthetic above' => [false, null], 'Synthetic unstated' => [null, null]] as $analyte => [$minInclusive, $maxInclusive]) {
            DB::table('phr_lab_results')->insert([
                'patient_id' => $patient->id,
                'user_id' => $owner->id,
                'analyte' => $analyte,
                'value' => '3',
                'range_min' => $minInclusive === null ? null : '1',
                'range_max' => $maxInclusive === null ? null : '5',
                'range_min_inclusive' => $minInclusive,
                'range_max_inclusive' => $maxInclusive,
                'review_status' => PhrReviewStatus::CONFIRMED,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $flags = fn (int $patientId): array => DB::table('phr_lab_results')->where('patient_id', $patientId)->orderBy('analyte')->get()
            ->mapWithKeys(static fn (object $row): array => [$row->analyte => [
                $row->range_min_inclusive === null ? null : (bool) $row->range_min_inclusive,
                $row->range_max_inclusive === null ? null : (bool) $row->range_max_inclusive,
            ]])->all();

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        // An archive downloaded before the attributes existed has none.
        $this->mutateTableRecords($older, 'phr_lab_results', static function (array $record): array {
            unset($record['attributes']['range_min_inclusive'], $record['attributes']['range_max_inclusive']);

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $target = (int) $attempt->refresh()->target_patient_root_id;
        $this->assertSame([
            'Synthetic above' => [false, null],
            'Synthetic at most' => [null, true],
            'Synthetic unstated' => [null, null],
        ], $flags($target));

        // Against the restored rows, the older archive's records match the one
        // whose bounds said nothing and conflict with the two that now say more.
        $plan = $this->readyAttempt($older, (int) $owner->id)->refresh()->plan_counts_json;
        $this->assertIsArray($plan);
        $this->assertSame(['block' => 2, 'skip' => 1], [
            'block' => $plan['tables']['phr_lab_results']['block'] ?? -1,
            'skip' => $plan['tables']['phr_lab_results']['skip'] ?? -1,
        ]);

        DB::table('phr_patients')->where('id', $target)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $this->assertSame([
            'Synthetic above' => [null, null],
            'Synthetic at most' => [null, null],
            'Synthetic unstated' => [null, null],
        ], $flags((int) $olderAttempt->refresh()->target_patient_root_id));
        @unlink($current);
        @unlink($older);
    }

    public function test_an_ehi_package_restores_with_its_bytes_at_the_new_content_address(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        [$bytes, $digest] = $this->seedEhiPackage($patient, (int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame(1, $attempt->plan_counts_json['tables']['phr_ehi_blobs']['create']);
        $this->assertSame(1, $attempt->plan_counts_json['artifacts']['create']);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $restoredPatientId = (int) $attempt->refresh()->target_patient_root_id;
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->status);
        $blob = DB::table('phr_ehi_blobs')->where('patient_id', $restoredPatientId)->sole();
        $this->assertSame(config('phr.ehi_disk'), $blob->storage_disk);
        $this->assertSame(PhrStorageKey::ehiBlob($restoredPatientId, $digest), $blob->storage_path);
        $this->assertSame($bytes, Storage::disk((string) $blob->storage_disk)->get((string) $blob->storage_path));
        $package = DB::table('phr_ehi_packages')->where('patient_id', $restoredPatientId)->sole();
        $this->assertNull($package->lease_token);
        $this->assertNull($package->lease_expires_at);
        $this->assertNull($package->checkpoint_json);
        $this->assertSame(1, DB::table('phr_ehi_package_members')->where('blob_id', $blob->id)->where('package_id', $package->id)->count());
        $this->assertSame([], $this->foreignKeyViolations());

        // Re-reading the same archive recognises the restored rows and bytes.
        $second = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame([], $second->plan_counts_json['blockers']);
        $this->assertSame(1, $second->plan_counts_json['tables']['phr_ehi_blobs']['skip']);
        $this->assertSame(1, $second->plan_counts_json['artifacts']['skip']);

        // Bytes changed under a live row are a conflict, never silently skipped.
        Storage::disk((string) $blob->storage_disk)->put((string) $blob->storage_path, 'synthetic replaced bytes');
        $third = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertContains('artifact_conflict', $third->plan_counts_json['blockers']);
        @unlink($archivePath);
    }

    /**
     * The archive is a real one: synthetic rows that MariaDB 10.11 stored and PHR wrote out, so it
     * proves what a move between engines relies on. It also stands in for an older archive once
     * the schema moves on.
     */
    public function test_an_archive_written_by_mariadb_restores_on_this_engine(): void
    {
        $owner = $this->createUser();
        $archive = tempnam(sys_get_temp_dir(), 'phr-restore-test-');
        $this->assertIsString($archive);
        $this->assertTrue(copy(base_path('tests/Fixtures/native-backup/mariadb-10.11-synthetic.zip'), $archive));

        $attempt = $this->readyAttempt($archive, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $patientId = (int) $attempt->refresh()->target_patient_root_id;

        $patient = PhrPatient::query()->findOrFail($patientId);
        $this->assertSame('Synthetic MariaDB Patient', $patient->display_name);
        $this->assertSame(['Synthetic Person'], $patient->real_names);

        $enrollment = PhrSinusEnrollment::query()->where('phr_patient_id', $patientId)->sole();
        $this->assertSame("\x00\xFF\xFE\x5C\x27syntheticuu", $enrollment->client_enrollment_uuid);
        $this->assertSame("\x00\xFF\x5C\x27\xC3\x28\x00\x80\x3F\x00\x00\x00", $enrollment->embedding);
        $this->assertFalse($enrollment->is_negative);
        $this->assertTrue($enrollment->negative_scoped);
        $this->assertSame(0.5, $enrollment->similarity);
        $this->assertSame('2026-01-02 03:04:05', $enrollment->captured_at->format('Y-m-d H:i:s'));

        $lab = PhrLabResult::query()->where('patient_id', $patientId)->sole();
        $this->assertSame("Unicode \u{00E9} \u{1F600} and a 'quote'", $lab->notes);
        $this->assertEqualsWithDelta(95.5, (float) $lab->value_numeric, 0.0001);

        $fill = PhrMedicationFill::query()->where('patient_id', $patientId)->sole();
        $this->assertSame(['Synthetic Substance'], $fill->substance_names);
        $this->assertEqualsWithDelta(30.0, (float) $fill->quantity, 0.0001);
        $this->assertSame('2026-01-05', substr((string) $fill->getRawOriginal('filled_on'), 0, 10));
        // Written before visits had a care team (#412): its visits restore with none.
        $this->assertSame(0, PhrOfficeVisitParticipant::query()->where('patient_id', $patientId)->count());
        $this->assertSame([], $this->foreignKeyViolations());
    }

    public function test_a_new_blob_whose_digest_the_patient_already_holds_is_a_conflict(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        [, $digest] = $this->seedEhiPackage($patient, (int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        // A later intake re-created the same bytes under a fresh identity.
        $blob = DB::table('phr_ehi_blobs')->where('patient_id', $patient->id)->sole();
        DB::table('phr_ehi_blobs')->where('id', $blob->id)->delete();
        DB::table('phr_ehi_blobs')->insert(Arr::except((array) $blob, 'id'));

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertContains('record_conflict', $attempt->plan_counts_json['blockers']);
        $this->assertSame(1, $attempt->plan_counts_json['tables']['phr_ehi_blobs']['block']);
        $this->assertSame(1, DB::table('phr_ehi_blobs')->where('patient_id', $patient->id)->where('sha256', $digest)->count());
        @unlink($archivePath);
    }

    public function test_a_source_label_or_package_manifest_the_patient_already_holds_is_a_conflict(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->seedEhiPackage($patient, (int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        // A later binding and intake re-created the same label and manifest under
        // fresh identities; applying the archived rows would hit the unique keys.
        $source = DB::table('phr_ehi_sources')->where('patient_id', $patient->id)->sole();
        $package = DB::table('phr_ehi_packages')->where('patient_id', $patient->id)->sole();
        DB::table('phr_ehi_packages')->where('id', $package->id)->delete();
        DB::table('phr_ehi_sources')->where('id', $source->id)->delete();
        $newSourceId = DB::table('phr_ehi_sources')->insertGetId(Arr::except((array) $source, 'id'));
        DB::table('phr_ehi_packages')->insert([...Arr::except((array) $package, 'id'), 'source_id' => $newSourceId]);

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertContains('record_conflict', $attempt->plan_counts_json['blockers']);
        $this->assertSame(1, $attempt->plan_counts_json['tables']['phr_ehi_sources']['block']);
        $this->assertSame(1, $attempt->plan_counts_json['tables']['phr_ehi_packages']['block']);
        @unlink($archivePath);
    }

    public function test_a_tampered_or_missing_ehi_blob_fails_closed(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        [$bytes] = $this->seedEhiPackage($patient, (int) $owner->id);
        $replacement = str_repeat('X', strlen($bytes));

        // Bytes swapped inside the ZIP only.
        $swapped = $this->archiveCopy($patient, (int) $owner->id);
        $this->rewriteEhiArtifact($swapped, static fn (array $artifact): array => [$artifact, $replacement]);
        $this->assertPreviewFails($swapped, (int) $owner->id, 'archive_hash_mismatch');

        // Bytes swapped with a self-consistent manifest: the blob row's digest still disagrees.
        $forged = $this->archiveCopy($patient, (int) $owner->id);
        $this->rewriteEhiArtifact($forged, static fn (array $artifact): array => [
            [...$artifact, 'sha256' => hash('sha256', $replacement), 'size' => strlen($replacement)],
            $replacement,
        ]);
        $this->assertPreviewFails($forged, (int) $owner->id, 'archive_hash_mismatch');

        // A blob row without its bytes.
        $missing = $this->archiveCopy($patient, (int) $owner->id);
        $this->rewriteEhiArtifact($missing, static fn (array $artifact): array => [null, null]);
        $this->assertPreviewFails($missing, (int) $owner->id, 'invalid_archive');

        @unlink($swapped);
        @unlink($forged);
        @unlink($missing);
    }

    public function test_an_archive_written_before_the_ehi_tables_still_restores(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        DB::table('phr_lab_results')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'test_name' => 'Synthetic pre-EHI panel',
            'analyte' => 'PLT',
            'value' => '250',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        // Forge the pre-EHI shape: an archive downloaded before these tables
        // existed has no manifest entry and no record file for any of them. A
        // round trip always writes the current catalog, so it cannot catch this.
        $this->removeTables($archivePath, [
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['ehi_tables'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['ehi_evidence'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_fills'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_fill_evidence'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['eob_corrections'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['encounter_links'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['visit_participants'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['document_relations'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents'],
        ]);
        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame([], $attempt->plan_counts_json['blockers']);
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0], $attempt->plan_counts_json['tables']['phr_ehi_packages']);

        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status);
        $this->assertDatabaseHas('phr_lab_results', ['patient_id' => $attempt->target_patient_root_id, 'analyte' => 'PLT']);
        $this->assertSame(0, DB::table('phr_ehi_packages')->count());
        @unlink($archivePath);
    }

    public function test_an_archive_written_before_the_ehi_evidence_tables_still_restores(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->seedEhiPackage($patient, (int) $owner->id);
        DB::table('phr_immunizations')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'vaccine_name' => 'Synthetic M1-era vaccine',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        // Forge the M1-era shape: EHI preservation tables present, but no
        // evidence/proposal tables and no immunization provenance columns, with
        // record hashes taken over that smaller attribute set.
        $this->removeTables($archivePath, [
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['ehi_evidence'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_fills'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_fill_evidence'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['eob_corrections'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['encounter_links'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['visit_participants'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['document_relations'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents'],
        ]);
        $this->mutateTableRecords($archivePath, 'phr_immunizations', static function (array $record): array {
            foreach (PhrNativeLifecycleCompatibility::TABLE_COLUMNS['phr_immunizations'] as $column) {
                unset($record['attributes'][$column]);
            }

            return $record;
        });

        // Unchanged since the backup: the legacy record is recognised, not a conflict.
        $unchanged = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $unchanged->status, (string) $unchanged->failure_category);
        $this->assertSame(1, $unchanged->plan_counts_json['tables']['phr_immunizations']['skip']);
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0], $unchanged->plan_counts_json['tables']['phr_ehi_proposals']);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame([], $attempt->plan_counts_json['blockers']);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status);
        $restored = DB::table('phr_immunizations')->where('patient_id', $attempt->target_patient_root_id)->sole();
        $this->assertSame('Synthetic M1-era vaccine', $restored->vaccine_name);
        foreach (PhrNativeLifecycleCompatibility::TABLE_COLUMNS['phr_immunizations'] as $column) {
            $this->assertNull($restored->{$column});
        }
        $this->assertSame(1, DB::table('phr_ehi_packages')->where('patient_id', $attempt->target_patient_root_id)->count());
        $this->assertSame(0, DB::table('phr_ehi_proposals')->count());
        @unlink($archivePath);
    }

    public function test_an_archive_written_before_decision_uncertainty_still_restores(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $event = [
            'phr_patient_id' => $patient->id,
            'event_type' => 'cough',
            'occurred_at' => now(),
            'tz_offset_min' => 0,
            'confidence' => 0.5,
            'burst_count' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::table('phr_respiratory_events')->insert([...$event, 'client_event_uuid' => 'synthetic-older-event']);
        $columns = PhrNativeLifecycleCompatibility::TABLE_COLUMNS['phr_respiratory_events'];

        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_respiratory_events', static function (array $record) use ($columns): array {
            foreach ($columns as $column) {
                unset($record['attributes'][$column]);
            }

            return $record;
        });

        // Unchanged since the backup: the older record is recognised, not a conflict.
        $unchanged = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $unchanged->status, (string) $unchanged->failure_category);
        $this->assertSame(1, $unchanged->plan_counts_json['tables']['phr_respiratory_events']['skip']);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status);
        $restored = DB::table('phr_respiratory_events')->where('phr_patient_id', $attempt->target_patient_root_id)->sole();
        $this->assertSame('synthetic-older-event', $restored->client_event_uuid);
        foreach ($columns as $column) {
            $this->assertNull($restored->{$column});
        }
        @unlink($archivePath);
    }

    public function test_an_archive_carries_decision_uncertainty(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        DB::table('phr_respiratory_events')->insert([
            'phr_patient_id' => $patient->id,
            'client_event_uuid' => 'synthetic-contested-event',
            'event_type' => 'cough',
            'occurred_at' => now(),
            'tz_offset_min' => 0,
            'confidence' => 0.5,
            'burst_count' => 1,
            'runner_up_class' => 'sniffle',
            'runner_up_score' => 0.25,
            'decision_margin' => 0.25,
            'win_source' => 'native',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $restored = DB::table('phr_respiratory_events')->where('phr_patient_id', $attempt->refresh()->target_patient_root_id)->sole();
        $this->assertSame('sniffle', $restored->runner_up_class);
        $this->assertSame(0.25, (float) $restored->runner_up_score);
        $this->assertSame(0.25, (float) $restored->decision_margin);
        $this->assertSame('native', $restored->win_source);
        @unlink($archivePath);
    }

    public function test_an_archive_written_before_lab_and_encounter_context_still_restores(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->seedEhiLink($patient, (int) $owner->id);
        $labId = DB::table('phr_lab_results')->insertGetId([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'analyte' => 'Synthetic older result',
            'value' => '1',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('phr_office_visits')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'visit_type' => 'Synthetic older visit',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_office_visits', static function (array $record): array {
            foreach (PhrNativeLifecycleCompatibility::TABLE_COLUMNS['phr_office_visits'] as $column) {
                unset($record['attributes'][$column]);
            }

            return $record;
        });
        $absent = PhrNativeLifecycleCompatibility::TABLE_COLUMNS['phr_lab_results'];
        // Forge the shape of an archive written before these columns existed, with
        // hashes over that smaller set, and with records that really hold links.
        $this->mutateTableRecords($archivePath, 'phr_lab_results', static function (array $record) use ($absent): array {
            foreach ($absent as $column) {
                if ($column !== 'range_min_inclusive' && $column !== 'range_max_inclusive') {
                    unset($record['attributes'][$column]);
                }
            }

            return $record;
        });
        foreach (['phr_ehi_record_links', 'phr_ehi_proposal_decisions'] as $table) {
            $this->mutateTableRecords($archivePath, $table, static function (array $record) use ($table): array {
                foreach (PhrNativeLifecycleCompatibility::TABLE_COLUMNS[$table] ?? [] as $column) {
                    unset($record['attributes'][$column]);
                }
                foreach (PhrNativeLifecycleCompatibility::TABLE_RELATIONSHIPS[$table] as $column) {
                    unset($record['relationships'][$column]);
                }

                return $record;
            });
        }

        // Unchanged since the backup: every row is recognised, not a conflict.
        $unchanged = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $unchanged->status, (string) $unchanged->failure_category);
        $this->assertSame(1, $unchanged->plan_counts_json['tables']['phr_lab_results']['skip']);
        $this->assertSame(1, $unchanged->plan_counts_json['tables']['phr_office_visits']['skip']);
        $this->assertSame(0, $unchanged->plan_counts_json['tables']['phr_ehi_record_links']['block']);
        $this->assertSame(0, $unchanged->plan_counts_json['tables']['phr_ehi_record_links']['create']);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $this->assertFalse(DB::table('phr_lab_results')->where('id', $labId)->exists());
        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status);
        $restoredPatient = $attempt->target_patient_root_id;
        $restored = DB::table('phr_lab_results')->where('patient_id', $restoredPatient)->sole();
        $this->assertSame('Synthetic older result', $restored->analyte);
        $this->assertNull($restored->value_comparator);
        $visit = DB::table('phr_office_visits')->where('patient_id', $restoredPatient)->sole();
        $this->assertSame('Synthetic older visit', $visit->visit_type);
        $this->assertNull($visit->encounter_category);
        $this->assertNull($visit->encounter_diagnoses);
        $links = DB::table('phr_ehi_record_links')->where('patient_id', $restoredPatient)->get();
        $this->assertNotEmpty($links);
        foreach ($links as $link) {
            $this->assertNull($link->lab_result_id);
            $this->assertNull($link->office_visit_id);
            $this->assertNull($link->bridge_version);
        }
        $this->assertNull(DB::table('phr_ehi_proposal_decisions')->where('patient_id', $restoredPatient)->value('linked_lab_result_id'));
        $this->assertNull(DB::table('phr_ehi_proposal_decisions')->where('patient_id', $restoredPatient)->value('linked_office_visit_id'));
        @unlink($archivePath);
    }

    public function test_coded_encounter_facts_survive_a_round_trip_and_an_archive_written_before_them_restores_with_none(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        DB::table('phr_office_visits')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'visit_type' => 'Synthetic hospital admission',
            'visit_date' => '2026-02-09',
            'encounter_class' => 'IMP',
            'encounter_state' => 'in-progress',
            'location' => '6 North Telemetry',
            'admit_source' => 'emd',
            'admit_source_text' => 'Emergency department',
            'discharge_disposition' => null,
            'discharge_disposition_text' => null,
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        // An archive downloaded before #410 has none of the columns, with its hash over the smaller set.
        $this->mutateTableRecords($older, 'phr_office_visits', static function (array $record): array {
            foreach (['encounter_class', 'encounter_state', 'location', 'admit_source', 'admit_source_text', 'discharge_disposition', 'discharge_disposition_text'] as $column) {
                unset($record['attributes'][$column]);
            }

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $restored = DB::table('phr_office_visits')->where('patient_id', $attempt->refresh()->target_patient_root_id)->sole();
        $this->assertSame(['IMP', 'in-progress', '6 North Telemetry', 'emd', 'Emergency department'], [$restored->encounter_class, $restored->encounter_state, $restored->location, $restored->admit_source, $restored->admit_source_text]);

        DB::table('phr_patients')->where('id', $attempt->target_patient_root_id)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $legacy = DB::table('phr_office_visits')->where('patient_id', $olderAttempt->refresh()->target_patient_root_id)->sole();
        $this->assertSame('Synthetic hospital admission', $legacy->visit_type);
        foreach (['encounter_class', 'encounter_state', 'location', 'admit_source', 'admit_source_text', 'discharge_disposition', 'discharge_disposition_text'] as $column) {
            $this->assertNull($legacy->{$column}, $column);
        }

        // The restored older row, unchanged since, is recognised rather than a conflict.
        $again = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $again->status, (string) $again->failure_category);
        $this->assertSame(1, $again->plan_counts_json['tables']['phr_office_visits']['skip']);
        @unlink($current);
        @unlink($older);
    }

    public function test_restored_fhir_versions_ignore_late_withdrawals_and_keep_their_evidence_separate(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->metadataOnlyDocument($patient, (int) $owner->id, 'Synthetic source');
        $lab = ['resourceType' => 'Observation', 'id' => 'shared', 'status' => 'final', 'code' => ['text' => 'Synthetic sodium'], 'valueInteger' => 142];
        $bundle = static fn (int $day, string $status): array => ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [['resource' => [
            ...$lab, 'status' => $status, 'meta' => ['lastUpdated' => "2026-01-0{$day}T08:00:00Z"],
        ]]]];
        app(PhrFhirImporter::class)->importBundle($bundle(5, 'final'), $patient, $owner->id);
        $archive = $this->archiveCopy($patient, $owner->id);
        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($archive, $owner->id);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), $owner->id);
        $target = PhrPatient::query()->findOrFail($attempt->refresh()->target_patient_root_id);
        $source = PhrDocument::query()->where('patient_id', $target->id)->sole();
        $restored = PhrLabResult::query()->where('patient_id', $target->id)->sole();

        app(PhrFhirImporter::class)->importBundle($bundle(4, 'cancelled'), $target, $owner->id, $source);
        $this->assertNull($restored->refresh()->result_status);
        $this->assertDatabaseCount('phr_withdrawal_documents', 0);
        app(PhrFhirImporter::class)->importBundle($bundle(6, 'cancelled'), $target, $owner->id, $source);
        $this->assertSame('cancelled', $restored->refresh()->result_status);
        $this->assertDatabaseHas('phr_withdrawal_documents', ['lab_result_id' => $restored->id, 'document_id' => $source->id]);
        @unlink($archive);
    }

    public function test_encounter_links_survive_a_round_trip_and_an_archive_written_before_them_restores_with_none(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $now = now();
        $visitId = DB::table('phr_office_visits')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'visit_type' => 'Synthetic hospital admission', 'visit_date' => '2026-02-09', 'encounter_class' => 'IMP', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $labId = DB::table('phr_lab_results')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'test_name' => 'BMP', 'analyte' => 'Creatinine', 'value' => '1.8', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $vitalId = DB::table('phr_patient_vitals')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'vital_name' => 'Heart rate', 'vital_value' => '88', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $medicationId = DB::table('phr_medications')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'name' => 'ceftriaxone', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $procedureId = DB::table('phr_procedures')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'name' => 'Synthetic chest radiograph', 'status' => 'completed', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $this->metadataOnlyDocument($patient, (int) $owner->id, 'Daily Progress Note');
        $documentId = (int) DB::table('phr_documents')->where('patient_id', $patient->id)->value('id');
        $links = app(PhrEncounterLinks::class);
        foreach (['lab-result' => $labId, 'vital' => $vitalId, 'medication' => $medicationId, 'procedure' => $procedureId, 'document' => $documentId] as $type => $recordId) {
            $links->link((int) $patient->id, $visitId, $type, (int) $recordId);
        }

        DB::table('phr_withdrawal_documents')->insert(['patient_id' => $patient->id, 'document_id' => $documentId, 'lab_result_id' => $labId]);
        DB::table('phr_withdrawal_documents')->insert(['patient_id' => $patient->id, 'document_id' => $documentId, 'vital_id' => $vitalId]);
        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        // An archive from before the link tables also predates every later generation.
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['encounter_links'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['visit_participants'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['document_relations'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);

        // The lab moved to a visit made after the backup: restoring the archived link would
        // put it on two encounters, so it is a conflict.
        DB::table('phr_office_visit_lab_results')->where('lab_result_id', $labId)->delete();
        $laterVisit = DB::table('phr_office_visits')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'visit_date' => '2026-03-01', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $links->link((int) $patient->id, $laterVisit, 'lab-result', $labId);
        $moved = $this->readyAttempt($current, (int) $owner->id);
        $this->assertContains('record_conflict', $moved->plan_counts_json['blockers']);
        $this->assertSame(1, $moved->plan_counts_json['tables']['phr_office_visit_lab_results']['block']);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame(['create' => 1, 'skip' => 0, 'block' => 0], $attempt->plan_counts_json['tables']['phr_office_visit_procedures']);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $target = (int) $attempt->refresh()->target_patient_root_id;
        $restoredVisit = (int) DB::table('phr_office_visits')->where('patient_id', $target)->sole()->id;
        $restored = $links->counts($target, [$restoredVisit])[$restoredVisit];
        $this->assertSame(['lab_results' => 1, 'vitals' => 1, 'medications' => 1, 'procedures' => 1, 'documents' => 1], $restored);
        $restoredLab = (int) DB::table('phr_lab_results')->where('patient_id', $target)->sole()->id;
        $this->assertSame([$restoredLab => $restoredVisit], $links->encounterIds($target, 'lab-result', [$restoredLab]));
        $restoredDoc = DB::table('phr_documents')->where('patient_id', $target)->sole()->id;
        $this->assertTrue(DB::table('phr_withdrawal_documents')->where('document_id', $restoredDoc)->where('patient_id', $target)->where('lab_result_id', $restoredLab)->exists());
        $this->assertSame(2, DB::table('phr_withdrawal_documents')->where('document_id', $restoredDoc)->count());
        $again = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(2, $again->plan_counts_json['tables']['phr_withdrawal_documents']['skip']);
        $this->assertSame([], $this->foreignKeyViolations());

        // One downloaded before the link tables existed restores the records without links.
        DB::table('phr_patients')->where('id', $target)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0], $olderAttempt->plan_counts_json['tables']['phr_office_visit_lab_results']);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $olderTarget = (int) $olderAttempt->refresh()->target_patient_root_id;
        $this->assertSame(1, DB::table('phr_lab_results')->where('patient_id', $olderTarget)->count());
        foreach (PhrNativeTableCompatibility::LATER_GENERATIONS['encounter_links'] as $table) {
            $this->assertSame(0, DB::table($table)->where('patient_id', $olderTarget)->count(), $table);
        }
        @unlink($current);
        @unlink($older);
    }

    public function test_episodes_survive_a_round_trip_and_an_archive_written_before_them_restores_with_none(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $now = now();
        $earlier = DB::table('phr_office_visits')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'visit_type' => 'Synthetic hospital admission', 'facility_name' => 'Other Community Hospital', 'visit_date' => '2025-11-03', 'encounter_class' => 'IMP', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $current = DB::table('phr_office_visits')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'visit_type' => 'Synthetic hospital admission', 'facility_name' => 'Example General Hospital', 'visit_date' => '2026-02-09', 'encounter_class' => 'IMP', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $episode = DB::table('phr_episodes')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'import_source' => 'agent-client:synthetic', 'external_id' => 'synthetic-episode-pneumonia', 'title' => 'Community-acquired pneumonia', 'kind' => 'illness', 'started_at' => '2025-11-03 00:00:00', 'review_status' => PhrReviewStatus::PENDING, 'created_at' => $now, 'updated_at' => $now]);
        $links = app(PhrEpisodeLinks::class);
        $links->link((int) $patient->id, $episode, $earlier);
        $links->link((int) $patient->id, $episode, $current);

        $archive = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($archive, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame(['create' => 2, 'skip' => 0, 'block' => 0], $attempt->plan_counts_json['tables']['phr_episode_encounters']);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $target = (int) $attempt->refresh()->target_patient_root_id;
        $restored = DB::table('phr_episodes')->where('patient_id', $target)->sole();
        $this->assertSame(['Community-acquired pneumonia', 'illness', PhrReviewStatus::PENDING, 'synthetic-episode-pneumonia'], [$restored->title, $restored->kind, $restored->review_status, $restored->external_id]);
        $visits = DB::table('phr_office_visits')->where('patient_id', $target)->orderBy('visit_date')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $this->assertSame([(int) $restored->id => $visits], $links->encounterIds($target, [(int) $restored->id]));
        $this->assertSame([], $this->foreignKeyViolations());

        // One downloaded before episodes existed restores the visits and no episode.
        DB::table('phr_patients')->where('id', $target)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0], $olderAttempt->plan_counts_json['tables']['phr_episodes']);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $olderTarget = (int) $olderAttempt->refresh()->target_patient_root_id;
        $this->assertSame(2, DB::table('phr_office_visits')->where('patient_id', $olderTarget)->count());
        foreach (PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'] as $table) {
            $this->assertSame(0, DB::table($table)->where('patient_id', $olderTarget)->count(), $table);
        }
        @unlink($archive);
        @unlink($older);
    }

    public function test_medication_transitions_survive_a_round_trip_and_an_archive_written_before_them_restores_with_none(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $now = now();
        $base = ['patient_id' => $patient->id, 'user_id' => $owner->id, 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now];
        $visitId = DB::table('phr_office_visits')->insertGetId([...$base, 'visit_type' => 'Synthetic hospital admission', 'visit_date' => '2026-02-09', 'encounter_class' => 'IMP']);
        $medication = static fn (string $name, ?string $category): int => DB::table('phr_medications')->insertGetId([...$base, 'name' => $name, 'status' => 'active', 'category' => $category]);
        $lisinopril = $medication('lisinopril 10 mg oral tablet', 'community');
        $metformin = $medication('metformin 500 mg oral tablet', 'community');
        $insulin = $medication('insulin lispro sliding scale', 'inpatient');
        $ceftriaxone = $medication('ceftriaxone 1 g IV', 'inpatient');
        // The synthetic stay's admission (#414): lisinopril held, metformin changed to insulin, ceftriaxone new.
        foreach ([
            ['lisinopril-held', $lisinopril, null, 'held'],
            ['metformin-changed', $metformin, $insulin, 'changed'],
            ['ceftriaxone-new', null, $ceftriaxone, 'new'],
        ] as [$externalId, $home, $order, $action]) {
            DB::table('phr_medication_transitions')->insert([...$base, 'office_visit_id' => $visitId, 'home_medication_id' => $home, 'order_medication_id' => $order, 'phase' => 'admission', 'action' => $action, 'import_source' => 'synthetic', 'external_id' => $externalId, 'note' => $action === 'held' ? 'Held for acute kidney injury' : null]);
        }

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame(['create' => 3, 'skip' => 0, 'block' => 0], $attempt->plan_counts_json['tables']['phr_medication_transitions']);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $target = (int) $attempt->refresh()->target_patient_root_id;
        $restoredVisit = (int) DB::table('phr_office_visits')->where('patient_id', $target)->sole()->id;
        $names = DB::table('phr_medications')->where('patient_id', $target)->pluck('name', 'id');
        $restored = DB::table('phr_medication_transitions')->where('patient_id', $target)->orderBy('external_id')->get()
            ->map(static fn (object $row): array => [$row->external_id, $row->office_visit_id === $restoredVisit, $names[$row->home_medication_id] ?? null, $names[$row->order_medication_id] ?? null, $row->action, $row->note])
            ->all();
        $this->assertSame([
            ['ceftriaxone-new', true, null, 'ceftriaxone 1 g IV', 'new', null],
            ['lisinopril-held', true, 'lisinopril 10 mg oral tablet', null, 'held', 'Held for acute kidney injury'],
            ['metformin-changed', true, 'metformin 500 mg oral tablet', 'insulin lispro sliding scale', 'changed', null],
        ], $restored);
        $this->assertSame([], $this->foreignKeyViolations());

        // Restoring the same archive again recognises every transition.
        $again = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(['create' => 0, 'skip' => 3, 'block' => 0], $again->plan_counts_json['tables']['phr_medication_transitions']);

        // One downloaded before the table existed restores the stay and medications without transitions.
        DB::table('phr_patients')->where('id', $target)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0], $olderAttempt->plan_counts_json['tables']['phr_medication_transitions']);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $olderTarget = (int) $olderAttempt->refresh()->target_patient_root_id;
        $this->assertSame(4, DB::table('phr_medications')->where('patient_id', $olderTarget)->count());
        $this->assertSame(0, DB::table('phr_medication_transitions')->where('patient_id', $olderTarget)->count());
        @unlink($current);
        @unlink($older);
    }

    public function test_connected_app_changes_survive_a_round_trip_without_record_ids_and_an_older_archive_restores_with_none(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $now = now();
        $allergyId = DB::table('phr_allergies')->insertGetId(['patient_id' => $patient->id, 'user_id' => $owner->id, 'substance' => 'Synthetic substance', 'review_status' => PhrReviewStatus::PENDING, 'created_at' => $now, 'updated_at' => $now]);
        // What a synthetic connected app did (#468): it created the allergy, then deleted it.
        foreach (['created', 'deleted'] as $action) {
            DB::table('phr_agent_record_changes')->insert([
                'patient_id' => $patient->id, 'resource_type' => 'allergies', 'record_id' => $allergyId, 'action' => $action,
                'oauth_client_id' => '00000000-0000-4000-8000-000000000468', 'client_name' => 'Synthetic Assistant', 'acting_user_id' => $owner->id,
                'version_before' => $action === 'deleted' ? str_repeat('a', 64) : null, 'version_after' => str_repeat('b', 64),
                'request_id' => '00000000-0000-4000-8000-00000000000'.($action === 'created' ? '1' : '2'), 'created_at' => $now,
            ]);
        }

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame(['create' => 2, 'skip' => 0, 'block' => 0], $attempt->plan_counts_json['tables']['phr_agent_record_changes']);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $target = (int) $attempt->refresh()->target_patient_root_id;
        $restored = DB::table('phr_agent_record_changes')->where('patient_id', $target)->orderBy('action')->get()
            ->map(static fn (object $row): array => [$row->resource_type, $row->record_id, $row->action, $row->client_name, (int) $row->acting_user_id === (int) $owner->id])
            ->all();
        // Which record is not portable, so it is not restored; who did what to which type is.
        $this->assertSame([['allergies', null, 'created', 'Synthetic Assistant', true], ['allergies', null, 'deleted', 'Synthetic Assistant', true]], $restored);
        $this->assertSame([], $this->foreignKeyViolations());

        // An archive written before the change log restores the record without any.
        DB::table('phr_patients')->where('id', $target)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $olderTarget = (int) $olderAttempt->refresh()->target_patient_root_id;
        $this->assertSame(1, DB::table('phr_allergies')->where('patient_id', $olderTarget)->count());
        $this->assertSame(0, DB::table('phr_agent_record_changes')->where('patient_id', $olderTarget)->count());
        @unlink($current);
        @unlink($older);
    }

    public function test_sinus_event_feedback_survives_a_round_trip_and_an_older_archive_restores_with_none(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $event = PhrRespiratoryEvent::query()->create([
            'phr_patient_id' => $patient->id, 'client_event_uuid' => 'synthetic-event', 'event_type' => 'cough',
            'occurred_at' => now(), 'tz_offset_min' => 0, 'burst_count' => 1,
        ]);
        $document = [
            'state' => 'corrected', 'target_class' => 'sneeze', 'embedding' => pack('g*', 0.25, -0.5), 'embedding_dim' => 2,
            'model_version' => 'synthetic@1', 'peak_dbfs' => -14.5, 'capture_device_id' => 'device-a', 'actor_device_id' => 'device-b',
            'feedback_updated_at' => '2026-07-01T09:00:00.123456Z', 'server_revision' => 3,
        ];
        PhrSinusEventFeedback::query()->create([...$document, 'phr_patient_id' => $patient->id, 'respiratory_event_id' => $event->id]);

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $restored = PhrSinusEventFeedback::query()->sole();
        $this->assertEquals($document, $restored->only(array_keys($document)));
        $this->assertSame('synthetic-event', $restored->respiratoryEvent->client_event_uuid);
        $this->assertSame([], $this->foreignKeyViolations());

        // An archive written before the table restores the event without feedback.
        DB::table('phr_patients')->where('id', (int) $attempt->refresh()->target_patient_root_id)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $this->assertSame(1, PhrRespiratoryEvent::query()->count());
        $this->assertSame(0, PhrSinusEventFeedback::query()->count());
        @unlink($current);
        @unlink($older);
    }

    public function test_goals_and_their_plans_survive_a_round_trip_and_an_older_archive_restores_with_none(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $medication = PhrMedication::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'name' => 'Synthetic Statin', 'status' => 'active']);
        $goal = PhrGoal::query()->create([
            // Set by someone the record is shared with, who has no account where it is restored.
            'patient_id' => $patient->id, 'created_by_user_id' => User::factory()->create()->id, 'measure' => PhrGoal::LAB, 'analyte' => 'ldl',
            'name' => 'LDL cholesterol', 'unit' => 'mg/dL', 'direction' => PhrGoal::UNDER, 'target_high' => 100, 'clinician_name' => 'Synthetic Doctor',
            'set_on' => '2026-01-05', 'recheck_every' => '6_months', 'status' => PhrGoal::ACTIVE, 'visit_note' => 'Synthetic note',
        ]);
        foreach ([['medication_id' => $medication->id], ['body' => 'Synthetic walk']] as $position => $item) {
            PhrGoalPlanItem::query()->create([...$item, 'patient_id' => $patient->id, 'goal_id' => $goal->id, 'position' => $position]);
        }

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $this->assertSame(0, PhrGoal::query()->count() + PhrGoalPlanItem::query()->count());
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $restored = PhrGoal::query()->sole();
        $this->assertSame(['ldl', '100.000000', 'Synthetic Doctor', '6_months', 'Synthetic note'], array_values($restored->only(['analyte', 'target_high', 'clinician_name', 'recheck_every', 'visit_note'])));
        $this->assertSame('2026-01-05', $restored->set_on->toDateString());
        $this->assertNull($restored->created_by_user_id);
        $this->assertSame(['Synthetic Statin', 'Synthetic walk'], $restored->planItems->map(static fn (PhrGoalPlanItem $item): ?string => $item->medication->name ?? $item->body)->all());
        $this->assertSame([], $this->foreignKeyViolations());

        DB::table('phr_patients')->where('id', (int) $attempt->refresh()->target_patient_root_id)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $this->assertSame(1, PhrMedication::query()->count());
        $this->assertSame(0, PhrGoal::query()->count());
        @unlink($current);
        @unlink($older);
    }

    /** The Goals page allows one goal in progress for each measurement, and so does a restore (#548). */
    public function test_an_archived_goal_in_progress_is_not_restored_beside_another_for_its_measurement(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $pulse = ['patient_id' => $patient->id, 'measure' => PhrGoal::VITAL, 'name' => 'Resting Pulse', 'unit' => 'bpm', 'direction' => PhrGoal::UNDER, 'target_high' => 70, 'set_on' => '2026-01-05', 'status' => PhrGoal::ACTIVE];
        $archived = PhrGoal::query()->create($pulse);
        PhrGoal::query()->create([...$pulse, 'name' => 'Heart Rate Variability']);
        $archive = $this->archiveCopy($patient, (int) $owner->id);
        PhrGoal::query()->where('patient_id', $patient->id)->delete();
        $current = PhrGoal::query()->create([...$pulse, 'name' => 'resting  pulse', 'target_high' => 60, 'status' => PhrGoal::PAUSED]);

        $blocked = $this->readyAttempt($archive, (int) $owner->id);
        $this->assertSame([PhrNativeRestorePlanner::GOAL_IN_PROGRESS], $blocked->plan_counts_json['blockers']);
        $this->assertSame(['create' => 1, 'skip' => 0, 'block' => 1], $blocked->plan_counts_json['tables']['phr_goals']);
        try {
            app(PhrNativeRestoreService::class)->queue($blocked, (int) $owner->id, (string) $blocked->plan_digest, false);
            $this->fail('A blocked restore was queued.');
        } catch (NativeRestoreException $exception) {
            $this->assertSame('restore_blocked', $exception->failureCategory);
        }
        $this->assertSame([[$current->id, PhrGoal::PAUSED, '60.000000']], PhrGoal::query()->get()->map(static fn (PhrGoal $goal): array => [$goal->id, $goal->status, $goal->target_high])->all());

        // Finished, it no longer stands in the way; and one taken up again after the preview does.
        $current->update(['status' => PhrGoal::FINISHED, 'finished_on' => '2026-02-01']);
        $ready = $this->readyAttempt($archive, (int) $owner->id);
        $this->assertSame([], $ready->plan_counts_json['blockers']);
        $current->update(['status' => PhrGoal::ACTIVE, 'finished_on' => null]);
        try {
            app(PhrNativeRestoreService::class)->apply($ready->refresh());
            $this->fail('A goal was restored beside another in progress.');
        } catch (NativeRestoreException $exception) {
            $this->assertSame('preview_changed', $exception->failureCategory);
        }
        $this->assertSame([$current->id], PhrGoal::query()->pluck('id')->all());

        $current->update(['status' => PhrGoal::FINISHED, 'finished_on' => '2026-02-01']);
        app(PhrNativeRestoreService::class)->apply($this->readyAttempt($archive, (int) $owner->id));
        $this->assertSame(PhrGoal::FINISHED, $current->refresh()->status);
        $restored = PhrGoal::query()->where('status', PhrGoal::ACTIVE)->orderBy('id')->pluck('name')->all();
        $this->assertSame([$archived->name, 'Heart Rate Variability'], $restored);
        @unlink($archive);
    }

    public function test_a_visits_care_team_survives_a_round_trip_and_an_archive_written_before_it_restores_with_none(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        PhrOfficeVisit::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'visit_type' => 'Synthetic hospital admission',
            'visit_date' => '2026-02-09',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'participants' => [
                ['name' => 'Alex Attending', 'credentials' => 'MD', 'role_code' => 'ATND', 'is_primary' => true, 'period_start' => '2026-02-09 14:20:00'],
                ['name' => 'Taylor Tech', 'role_label' => 'Technician', 'period_start' => '2026-02-09 15:00:00', 'period_end' => '2026-02-10 07:00:00'],
            ],
        ]);

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        // An archive downloaded before #412 has neither the table nor the visit's digest of it.
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['visit_participants'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['document_relations'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);
        $this->mutateTableRecords($older, 'phr_office_visits', static function (array $record): array {
            unset($record['attributes']['participants_digest']);

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $restored = PhrOfficeVisit::query()->where('patient_id', $attempt->refresh()->target_patient_root_id)->sole();
        $this->assertSame('Alex Attending, MD', $restored->provider_name);
        $this->assertSame(
            [['Alex Attending', 'ATND', true, null], ['Taylor Tech', 'PART', false, '2026-02-10 07:00:00']],
            $restored->participants->map(static fn (PhrOfficeVisitParticipant $member): array => [$member->name, $member->role_code, $member->is_primary, $member->period_end?->toDateTimeString()])->all(),
        );
        $this->assertSame((int) $attempt->target_patient_root_id, $restored->participants->first()?->patient_id);
        $this->assertNotNull($restored->participants_digest);
        $this->assertSame([], $this->foreignKeyViolations());

        DB::table('phr_patients')->where('id', $attempt->target_patient_root_id)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0], $olderAttempt->plan_counts_json['tables']['phr_office_visit_participants']);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $legacy = PhrOfficeVisit::query()->where('patient_id', $olderAttempt->refresh()->target_patient_root_id)->sole();
        $this->assertSame('Alex Attending, MD', $legacy->provider_name, 'the provider the visit named is kept');
        $this->assertNull($legacy->participants_digest);
        $this->assertSame(0, $legacy->participants()->count());

        // The restored older row, unchanged since, is recognised rather than a conflict.
        $again = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $again->status, (string) $again->failure_category);
        $this->assertSame(1, $again->plan_counts_json['tables']['phr_office_visits']['skip']);
        @unlink($current);
        @unlink($older);
    }

    public function test_medication_settings_survive_a_round_trip_and_an_archive_written_before_them_restores_as_the_migration_set_them(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $row = static fn (array $attributes): array => [
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'status' => 'active',
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ];
        // The synthetic stay's saline order, and a home medication a person entered (#413).
        DB::table('phr_medications')->insert($row([
            'name' => 'sodium chloride 0.9% injection',
            'import_source' => 'fhir',
            'external_id' => 'inpatient:MedicationRequest/mr-saline',
            'category' => 'inpatient',
            'as_needed' => false,
            'rate' => '75 mL/h',
            'started_at' => '2026-02-09 14:40:00',
            'review_flags' => json_encode([['code' => 'possible_duplicate', 'message' => 'Synthetic flag', 'external_id' => 'MedicationStatement/ms-saline']]),
        ]));
        DB::table('phr_medications')->insert($row([
            'name' => 'lisinopril 10 mg oral tablet',
            'category' => 'community',
            'as_needed' => null,
        ]));

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        // An archive downloaded before #413 has none of the columns, with its hash over the smaller set.
        $this->mutateTableRecords($older, 'phr_medications', static function (array $record): array {
            foreach (PhrMedication::SETTING as $column) {
                unset($record['attributes'][$column]);
            }

            return $record;
        });

        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $restored = DB::table('phr_medications')->where('patient_id', $attempt->refresh()->target_patient_root_id)->orderBy('name')->get()->keyBy('name');
        $saline = $restored['sodium chloride 0.9% injection'];
        $this->assertSame(['inpatient', '75 mL/h', '2026-02-09 14:40:00'], [$saline->category, $saline->rate, (string) $saline->started_at]);
        $this->assertSame('possible_duplicate', json_decode((string) $saline->review_flags, true)[0]['code']);
        $this->assertSame('community', $restored['lisinopril 10 mg oral tablet']->category);

        DB::table('phr_patients')->where('id', $attempt->target_patient_root_id)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $legacy = DB::table('phr_medications')->where('patient_id', $olderAttempt->refresh()->target_patient_root_id)->get()->keyBy('name');
        // A row a person entered is a home medication, as the migration made it; an import's is unknown.
        $this->assertSame('community', $legacy['lisinopril 10 mg oral tablet']->category);
        $this->assertNull($legacy['sodium chloride 0.9% injection']->category);
        foreach (array_diff(PhrMedication::SETTING, ['category']) as $column) {
            $this->assertNull($legacy['sodium chloride 0.9% injection']->{$column}, $column);
        }

        // The restored older rows, unchanged since, are recognised rather than conflicts.
        $again = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $again->status, (string) $again->failure_category);
        $this->assertSame(2, $again->plan_counts_json['tables']['phr_medications']['skip']);
        @unlink($current);
        @unlink($older);
    }

    public function test_only_a_known_later_relationship_may_be_absent_from_an_archive(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $this->seedEhiLink($patient, (int) $owner->id);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->mutateTableRecords($archivePath, 'phr_ehi_record_links', static function (array $record): array {
            unset($record['relationships']['immunization_id']);

            return $record;
        });

        try {
            $this->readyAttempt($archivePath, (int) $owner->id);
            $this->fail('an absent relationship no release added later must be refused');
        } catch (NativeRestoreException $refused) {
            $this->assertSame('invalid_archive', $refused->getMessage());
        } finally {
            @unlink($archivePath);
        }
    }

    public function test_an_archive_written_before_prescription_fills_still_restores_and_a_current_one_carries_them(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $medication = PhrMedication::factory()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'name' => 'Synthetic pre-fills medication']);
        PhrMedicationFill::factory()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'medication_id' => $medication->id, 'external_id' => 'fill-1', 'import_source' => 'synthetic']);

        // A current archive round-trips the fill.
        $current = $this->archiveCopy($patient, (int) $owner->id);
        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $currentAttempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $currentAttempt->status, (string) $currentAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($currentAttempt->refresh());
        $restoredFill = DB::table('phr_medication_fills')->where('patient_id', $currentAttempt->refresh()->target_patient_root_id)->sole();
        $this->assertSame('fill-1', $restoredFill->external_id);
        $this->assertNotNull($restoredFill->medication_id, 'the link to the restored medication survives');

        // One downloaded before fills existed has no entry or record file for them.
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        PhrMedication::factory()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'name' => 'Synthetic older medication']);
        $archivePath = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($archivePath, [
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_fills'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_fill_evidence'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['eob_corrections'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['encounter_links'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['visit_participants'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['document_relations'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'],
            ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents'],
        ]);
        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($archivePath, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame([], $attempt->plan_counts_json['blockers']);
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0], $attempt->plan_counts_json['tables']['phr_medication_fills']);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status);
        $this->assertDatabaseHas('phr_medications', ['patient_id' => $attempt->target_patient_root_id, 'name' => 'Synthetic older medication']);
        $this->assertSame(0, DB::table('phr_medication_fills')->where('patient_id', $attempt->target_patient_root_id)->count());
        @unlink($current);
        @unlink($archivePath);
    }

    public function test_automatic_fill_links_flags_and_a_persons_dismissal_survive_a_round_trip_and_a_rerun_changes_nothing(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $claim = static function (string $number, string $day, string $charge) use ($owner, $patient): PhrEob {
            $eob = PhrEob::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'import_source' => 'synthetic', 'external_id' => "eob-{$number}", 'claim_number' => $number, 'claim_type' => 'pharmacy', 'total_charges' => $charge, 'processed_date' => $day, 'review_status' => 'pending_review']);
            foreach ([1, 2] as $line) {
                PhrEobLine::query()->create(['eob_id' => $eob->id, 'patient_id' => $patient->id, 'line_number' => $line, 'procedure_code' => "L{$line}", 'service_start' => $day, 'service_end' => $day]);
            }

            return $eob;
        };
        $fill = static fn (string $id, string $day, string $drug) => PhrMedicationFill::factory()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'external_id' => $id, 'import_source' => 'synthetic', 'filled_on' => $day, 'ndc_11' => null, 'drug_as_printed' => $drug, 'review_status' => 'confirmed']);

        // One automatic link on two lines, one fill flagged, and one a person dismissed.
        $fill('linked', '2026-01-05', 'Synthetic alpha');
        $claim('C-1', '2026-01-05', '100.00');
        $fill('flagged', '2026-01-06', 'Synthetic alpha');
        $fill('dismissed', '2026-01-06', 'Synthetic beta');
        $fill('other', '2026-01-06', 'Synthetic gamma');
        $claim('C-2', '2026-01-06', '200.00');
        $claim('C-3', '2026-01-06', '300.00');
        $claim('C-4', '2026-01-06', '400.00');
        $dismissed = PhrMedicationFill::query()->where('external_id', 'dismissed')->sole();
        PhrMedicationFillEvidence::query()->create(['patient_id' => $patient->id, 'fill_id' => $dismissed->id, 'source_kind' => PhrMedicationFillEvidence::KIND_EOB_LINK_DISMISSED, 'evidence_key' => str_repeat('d', 40)]);
        app(FillEobLinker::class)->recompute((int) $patient->id);

        $describe = static function (int $patientId): array {
            return DB::table('phr_medication_fill_evidence as evidence')
                ->join('phr_medication_fills as fills', 'fills.id', '=', 'evidence.fill_id')
                ->leftJoin('phr_eob_lines as lines', 'lines.id', '=', 'evidence.eob_line_id')
                ->leftJoin('phr_eobs as eobs', 'eobs.id', '=', 'lines.eob_id')
                ->where('evidence.patient_id', $patientId)
                ->orderBy('fills.external_id')->orderBy('eobs.claim_number')->orderBy('lines.line_number')
                ->get(['fills.external_id as fill', 'evidence.source_kind as kind', 'evidence.source_locator as locator', 'eobs.claim_number as claim', 'lines.line_number as line'])
                ->map(static fn (object $row): array => (array) $row)->all();
        };
        $before = $describe((int) $patient->id);
        $this->assertSame([
            ['fill' => 'dismissed', 'kind' => 'eob_link_dismissed', 'locator' => null, 'claim' => null, 'line' => null],
            ['fill' => 'flagged', 'kind' => 'eob_link_open', 'locator' => FillEobLinkPlanner::REASON_UNDECIDED, 'claim' => null, 'line' => null],
            ['fill' => 'linked', 'kind' => 'auto_eob_link', 'locator' => FillEobLinkPlanner::RULE_SOLE_PAIR, 'claim' => 'C-1', 'line' => 1],
            ['fill' => 'linked', 'kind' => 'auto_eob_link', 'locator' => FillEobLinkPlanner::RULE_SOLE_PAIR, 'claim' => 'C-1', 'line' => 2],
            ['fill' => 'other', 'kind' => 'eob_link_open', 'locator' => FillEobLinkPlanner::REASON_UNDECIDED, 'claim' => null, 'line' => null],
        ], $before);

        $archive = $this->archiveCopy($patient, (int) $owner->id);
        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($archive, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());
        $target = (int) $attempt->refresh()->target_patient_root_id;

        $this->assertSame($before, $describe($target));

        // The rows keep an evidence_key derived from the old ids. A rerun must recognise them, not add twins.
        $rows = DB::table('phr_medication_fill_evidence')->where('patient_id', $target)->orderBy('id')->get()->all();
        $counts = app(FillEobLinker::class)->recompute($target);
        $this->assertEquals($rows, DB::table('phr_medication_fill_evidence')->where('patient_id', $target)->orderBy('id')->get()->all());
        foreach (['links_added', 'links_removed', 'links_relabelled', 'flags_added', 'flags_removed', 'flags_relabelled'] as $name) {
            $this->assertSame(0, $counts[$name], $name);
        }
        @unlink($archive);
    }

    public function test_fill_evidence_and_the_eob_review_status_survive_a_round_trip_and_an_older_archive_restores_without_them(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $document = PhrDocument::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'uploaded_by_user_id' => $owner->id, 'document_type' => 'other', 'source' => 'manual_upload', 'storage_disk' => PhrDocument::STORAGE_DISK, 'byte_size' => 0]);
        $eob = PhrEob::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'import_source' => 'synthetic', 'external_id' => 'eob-1', 'claim_type' => 'pharmacy', 'review_status' => 'pending_review']);
        $line = PhrEobLine::query()->create(['eob_id' => $eob->id, 'patient_id' => $patient->id, 'line_number' => 1, 'procedure_code' => 'X']);
        $fill = PhrMedicationFill::factory()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'external_id' => 'fill-1', 'import_source' => 'synthetic']);
        $twin = PhrMedicationFill::factory()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'external_id' => 'fill-2', 'import_source' => 'synthetic']);
        PhrMedicationFillEvidence::query()->create(['patient_id' => $patient->id, 'fill_id' => $twin->id, 'related_fill_id' => $fill->id, 'source_kind' => 'possible_duplicate', 'evidence_key' => str_repeat('b', 40)]);
        PhrMedicationFillEvidence::query()->create(['patient_id' => $patient->id, 'fill_id' => $fill->id, 'document_id' => $document->id, 'eob_line_id' => $line->id, 'source_kind' => 'eob', 'evidence_key' => str_repeat('a', 40)]);

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_fill_evidence'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['eob_corrections'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['encounter_links'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['visit_participants'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['document_relations'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);
        // An EOB archived before it had a review status has no such attribute, and was confirmed.
        $this->mutateTableRecords($older, 'phr_eobs', static function (array $record): array {
            unset($record['attributes']['review_status'], $record['attributes']['lines_digest']);

            return $record;
        });
        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());
        $target = $attempt->refresh()->target_patient_root_id;
        $restoredFill = DB::table('phr_medication_fills')->where('patient_id', $target)->where('external_id', 'fill-1')->sole();
        $evidence = DB::table('phr_medication_fill_evidence')->where('patient_id', $target)->where('source_kind', 'eob')->sole();
        $this->assertSame($restoredFill->id, $evidence->fill_id);
        $this->assertSame(DB::table('phr_eob_lines')->where('patient_id', $target)->value('id'), $evidence->eob_line_id);
        $this->assertSame($document->file_hash, DB::table('phr_documents')->where('id', $evidence->document_id)->value('file_hash'));
        $this->assertSame('pending_review', DB::table('phr_eobs')->where('patient_id', $target)->value('review_status'));
        $flag = DB::table('phr_medication_fill_evidence')->where('patient_id', $target)->where('source_kind', 'possible_duplicate')->sole();
        $this->assertSame($restoredFill->id, $flag->related_fill_id, 'a possible-duplicate flag points at the restored fill, not the old ID');
        $this->assertNotSame($flag->fill_id, $flag->related_fill_id);

        // An archive downloaded before fill evidence existed has no such table, and restores.
        DB::table('phr_patients')->where('id', $target)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh());
        $this->assertSame(2, DB::table('phr_medication_fills')->where('patient_id', $olderAttempt->refresh()->target_patient_root_id)->count());
        $this->assertSame(0, DB::table('phr_medication_fill_evidence')->where('patient_id', $olderAttempt->target_patient_root_id)->count());
        $this->assertSame('confirmed', DB::table('phr_eobs')->where('patient_id', $olderAttempt->target_patient_root_id)->value('review_status'));
        @unlink($current);
        @unlink($older);
    }

    public function test_a_document_review_status_survives_a_round_trip_and_an_older_archive_restores_documents_as_confirmed(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        foreach ([PhrReviewStatus::PENDING => 'Synthetic pending note', PhrReviewStatus::REJECTED => 'Synthetic rejected note', PhrReviewStatus::CONFIRMED => 'Synthetic confirmed note'] as $status => $title) {
            PhrDocument::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'title' => $title, 'document_type' => 'office_visit_note', 'storage_disk' => PhrDocument::STORAGE_DISK, 'byte_size' => 0, 'source' => 'agent_upload', 'review_status' => $status]);
        }

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        // A document archived before documents had a review status has no such attribute,
        // with a content hash over the smaller set, and was confirmed.
        $this->mutateTableRecords($older, 'phr_documents', static function (array $record): array {
            unset($record['attributes']['review_status']);

            return $record;
        });

        // Unchanged since that older backup, a confirmed document is recognised, not a conflict;
        // a document that has since gone to review differs from the confirmed one archived.
        $unchanged = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $unchanged->status, (string) $unchanged->failure_category);
        $this->assertSame(1, $unchanged->plan_counts_json['tables']['phr_documents']['skip']);
        DB::table('phr_patients')->where('id', $patient->id)->delete();

        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());
        $target = $attempt->refresh()->target_patient_root_id;
        $this->assertSame(
            ['Synthetic confirmed note' => PhrReviewStatus::CONFIRMED, 'Synthetic pending note' => PhrReviewStatus::PENDING, 'Synthetic rejected note' => PhrReviewStatus::REJECTED],
            DB::table('phr_documents')->where('patient_id', $target)->orderBy('title')->pluck('review_status', 'title')->all(),
        );

        DB::table('phr_patients')->where('id', $target)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh());
        $this->assertSame(
            [PhrReviewStatus::CONFIRMED],
            DB::table('phr_documents')->where('patient_id', $olderAttempt->refresh()->target_patient_root_id)->distinct()->pluck('review_status')->all(),
            'every document of an archive written before the review status restores confirmed',
        );
        $this->assertSame(3, DB::table('phr_documents')->where('patient_id', $olderAttempt->target_patient_root_id)->count());
        @unlink($current);
        @unlink($older);
    }

    public function test_note_metadata_and_an_addendum_link_survive_a_round_trip_and_an_older_archive_restores_without_them(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $note = PhrDocument::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'title' => 'Daily Progress Note', 'document_type' => 'progress_note', 'storage_disk' => PhrDocument::STORAGE_DISK, 'byte_size' => 0, 'source' => 'fhir_import',
            'loinc_code' => '11506-3', 'source_type_label' => 'Daily Progress Note', 'author_name' => 'Jordan Fellow, MD', 'author_role' => 'Nephrology fellow', 'cosigner_name' => 'Casey Consultant, MD',
            'authored_at' => '2026-02-11 14:30:00', 'signed_at' => '2026-02-11 21:05:00', 'doc_status' => 'final']);
        $addendum = PhrDocument::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'title' => 'Addendum', 'document_type' => 'progress_note', 'storage_disk' => PhrDocument::STORAGE_DISK, 'byte_size' => 0, 'source' => 'fhir_import', 'signed_at' => '2026-02-11 23:10:00']);
        PhrDocument::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'title' => 'Consent for treatment', 'document_type' => 'consent', 'storage_disk' => PhrDocument::STORAGE_DISK, 'byte_size' => 0, 'source' => 'manual_upload', 'patient_signature_status' => 'signed', 'patient_signed_at' => '2026-02-09 15:00:00']);
        PhrDocumentRelation::query()->create(['patient_id' => $patient->id, 'document_id' => $addendum->id, 'related_document_id' => $note->id, 'relation' => 'appends']);
        // A source reference PHR could not resolve is restored as it was.
        PhrDocumentRelation::query()->create(['patient_id' => $patient->id, 'document_id' => $note->id, 'related_document_id' => null, 'related_reference' => 'DocumentReference/synthetic-older-note', 'relation' => 'replaces']);

        $current = $this->archiveCopy($patient, (int) $owner->id);
        $older = $this->archiveCopy($patient, (int) $owner->id);
        // An archive written before #409: no relation table, no note columns.
        $this->removeTables($older, [...PhrNativeTableCompatibility::LATER_GENERATIONS['document_relations'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['episodes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['medication_transitions'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['agent_record_changes'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['sinus_event_feedback'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['goals'], ...PhrNativeTableCompatibility::LATER_GENERATIONS['withdrawal_documents']]);
        $this->mutateTableRecords($older, 'phr_documents', static function (array $record): array {
            foreach (['loinc_code', 'source_type_label', 'author_name', 'author_role', 'cosigner_name', 'authored_at', 'signed_at', 'doc_status', 'patient_signature_status', 'patient_signed_at'] as $column) {
                unset($record['attributes'][$column]);
            }

            return $record;
        });
        $this->deletePatientWithDocumentLinks((int) $patient->id);

        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh());
        $target = (int) $attempt->refresh()->target_patient_root_id;
        $restored = PhrDocument::query()->where('patient_id', $target)->get()->keyBy('title');
        $this->assertSame('11506-3', $restored['Daily Progress Note']->loinc_code);
        $this->assertSame('Casey Consultant, MD', $restored['Daily Progress Note']->cosigner_name);
        $this->assertSame('2026-02-11 21:05:00', $restored['Daily Progress Note']->signed_at?->toDateTimeString());
        $this->assertSame('signed', $restored['Consent for treatment']->patient_signature_status);
        $this->assertSame(
            [[$restored['Addendum']->id, $restored['Daily Progress Note']->id, null, 'appends'], [$restored['Daily Progress Note']->id, null, 'DocumentReference/synthetic-older-note', 'replaces']],
            PhrDocumentRelation::query()->where('patient_id', $target)->orderBy('id')->get()->map(static fn (PhrDocumentRelation $relation): array => [$relation->document_id, $relation->related_document_id, $relation->related_reference, $relation->relation])->all(),
        );

        $this->deletePatientWithDocumentLinks($target);
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0], $olderAttempt->plan_counts_json['tables']['phr_document_relations']);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh());
        $olderTarget = (int) $olderAttempt->refresh()->target_patient_root_id;
        $this->assertSame(3, PhrDocument::query()->where('patient_id', $olderTarget)->count());
        $this->assertSame([null], PhrDocument::query()->where('patient_id', $olderTarget)->distinct()->pluck('loinc_code')->all(), 'an older archive states no note metadata');
        $this->assertSame(0, PhrDocumentRelation::query()->where('patient_id', $olderTarget)->count());
        @unlink($current);
        @unlink($older);
    }

    public function test_deleted_eobs_and_health_logs_survive_a_round_trip_and_an_older_archive_restores_without_their_columns(): void
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $patient = $this->patientWithOwnerGrant((int) $owner->id);
        $base = ['patient_id' => $patient->id, 'user_id' => $owner->id];
        $visit = PhrOfficeVisit::query()->create([...$base, 'visit_date' => '2026-02-09', 'review_status' => PhrReviewStatus::CONFIRMED]);
        $eob = PhrEob::query()->create([...$base, 'import_source' => 'synthetic', 'external_id' => 'eob-1', 'claim_type' => 'medical', 'review_status' => PhrReviewStatus::CONFIRMED]);
        PhrEobLine::query()->create(['eob_id' => $eob->id, 'patient_id' => $patient->id, 'line_number' => 1, 'procedure_code' => '99213']);
        DB::table('phr_office_visit_eobs')->insert(['patient_id' => $patient->id, 'office_visit_id' => $visit->id, 'eob_id' => $eob->id, 'created_at' => now(), 'updated_at' => now()]);
        $eob->delete();
        // A deleted log and a standing one of the same name (#444), each with an entry.
        $deletedLog = PhrHealthLog::query()->create([...$base, 'name' => 'Synthetic log', 'kind' => 'custom']);
        PhrHealthLogEntry::query()->create([...$base, 'health_log_id' => $deletedLog->id, 'occurred_at' => '2026-02-01 09:30:00']);
        $deletedLog->delete();
        $standingLog = PhrHealthLog::query()->create([...$base, 'name' => 'Synthetic log', 'kind' => 'symptom']);
        PhrHealthLogEntry::query()->create([...$base, 'health_log_id' => $standingLog->id, 'occurred_at' => '2026-02-02 09:30:00']);

        $current = $this->archiveCopy($patient, (int) $owner->id);
        DB::table('phr_patients')->where('id', $patient->id)->delete();
        $attempt = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($attempt->refresh(), (int) $owner->id);
        $target = (int) $attempt->refresh()->target_patient_root_id;

        $restoredEob = DB::table('phr_eobs')->where('patient_id', $target)->sole();
        $this->assertNotNull($restoredEob->deleted_at);
        $this->assertSame(1, DB::table('phr_eob_lines')->where('eob_id', $restoredEob->id)->count());
        $this->assertSame(1, DB::table('phr_office_visit_eobs')->where('eob_id', $restoredEob->id)->count());
        $logs = DB::table('phr_health_logs')->where('patient_id', $target)->orderBy('kind')->get();
        $this->assertSame([['custom', true, false], ['symptom', false, true]], $logs->map(static fn (object $log): array => [$log->kind, $log->deleted_at !== null, $log->name_reserved !== null])->all());
        $entries = DB::table('phr_health_log_entries')->where('patient_id', $target)->orderBy('occurred_at')->pluck('deleted_at');
        $this->assertNotNull($entries[0]);
        $this->assertNull($entries[1]);
        $this->assertSame([], $this->foreignKeyViolations());
        // Restoring it again recognises every row.
        $again = $this->readyAttempt($current, (int) $owner->id);
        $this->assertSame(['create' => 0, 'skip' => 2, 'block' => 0], $again->plan_counts_json['tables']['phr_health_logs']);
        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $again->plan_counts_json['tables']['phr_eobs']);

        // An archive written before #444 has no deleted_at on these tables and no name_reserved:
        // every row it holds stood, and restores standing.
        $olderPatient = $this->patientWithOwnerGrant((int) $owner->id);
        $olderBase = ['patient_id' => $olderPatient->id, 'user_id' => $owner->id];
        PhrEob::query()->create([...$olderBase, 'import_source' => 'synthetic', 'external_id' => 'eob-older', 'claim_type' => 'medical', 'review_status' => PhrReviewStatus::CONFIRMED]);
        $olderLog = PhrHealthLog::query()->create([...$olderBase, 'name' => 'Synthetic older log', 'kind' => 'custom']);
        PhrHealthLogEntry::query()->create([...$olderBase, 'health_log_id' => $olderLog->id, 'occurred_at' => '2026-02-01 09:30:00']);
        $older = $this->archiveCopy($olderPatient, (int) $owner->id);
        foreach (['phr_eobs' => ['deleted_at'], 'phr_health_logs' => ['deleted_at', 'name_reserved'], 'phr_health_log_entries' => ['deleted_at']] as $table => $columns) {
            $this->mutateTableRecords($older, $table, static function (array $record) use ($columns): array {
                foreach ($columns as $column) {
                    unset($record['attributes'][$column]);
                }

                return $record;
            });
        }
        // Unchanged rows are recognised rather than conflicting...
        $recognised = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $recognised->status, (string) $recognised->failure_category);
        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $recognised->plan_counts_json['tables']['phr_health_logs']);
        // ...and restore as they stood.
        DB::table('phr_patients')->where('id', $olderPatient->id)->delete();
        $olderAttempt = $this->readyAttempt($older, (int) $owner->id);
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $olderAttempt->status, (string) $olderAttempt->failure_category);
        app(PhrNativeRestoreService::class)->apply($olderAttempt->refresh(), (int) $owner->id);
        $olderTarget = (int) $olderAttempt->refresh()->target_patient_root_id;
        $this->assertNull(DB::table('phr_eobs')->where('patient_id', $olderTarget)->sole()->deleted_at);
        $restoredLog = DB::table('phr_health_logs')->where('patient_id', $olderTarget)->sole();
        $this->assertNull($restoredLog->deleted_at);
        $this->assertTrue((bool) $restoredLog->name_reserved);
        $this->assertNull(DB::table('phr_health_log_entries')->where('patient_id', $olderTarget)->sole()->deleted_at);
        @unlink($current);
        @unlink($older);
    }

    public function test_only_a_whole_later_table_generation_may_be_absent(): void
    {
        $owner = $this->createUser();
        $patient = $this->patientWithOwnerGrant((int) $owner->id);

        // Part of a generation: written by no build, so damaged or forged.
        $partial = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($partial, ['phr_ehi_findings']);
        $this->assertPreviewFails($partial, (int) $owner->id, 'invalid_archive');

        // A later generation without the earlier one it depends on.
        $skipped = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($skipped, PhrNativeTableCompatibility::LATER_GENERATIONS['ehi_tables']);
        $this->assertPreviewFails($skipped, (int) $owner->id, 'invalid_archive');

        // A table that every v1 archive has always contained.
        $original = $this->archiveCopy($patient, (int) $owner->id);
        $this->removeTables($original, ['phr_lab_results']);
        $this->assertPreviewFails($original, (int) $owner->id, 'invalid_archive');

        // A table the catalog has never heard of.
        $unknown = $this->archiveCopy($patient, (int) $owner->id);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($unknown));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest['tables']['phr_synthetic_future'] = ['path' => 'records/phr_synthetic_future.ndjson', 'count' => 0, 'sha256' => hash('sha256', '')];
        $this->assertTrue($zip->addFromString('records/phr_synthetic_future.ndjson', ''));
        $this->assertTrue($zip->deleteName('manifest.json'));
        $this->assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        $zip->close();
        $this->assertPreviewFails($unknown, (int) $owner->id, 'invalid_archive');

        @unlink($partial);
        @unlink($skipped);
        @unlink($original);
        @unlink($unknown);
    }

    /** @return array{string, string} the blob bytes and their digest */
    /** One evidence link and decision on an immunization, under a seeded package. */
    private function seedEhiLink(PhrPatient $patient, int $ownerId): void
    {
        $this->seedEhiPackage($patient, $ownerId);
        $now = now();
        $sourceId = DB::table('phr_ehi_sources')->where('patient_id', $patient->id)->value('id');
        $packageId = DB::table('phr_ehi_packages')->where('patient_id', $patient->id)->value('id');
        $immunizationId = DB::table('phr_immunizations')->insertGetId(['patient_id' => $patient->id, 'user_id' => $ownerId, 'vaccine_name' => 'Synthetic linked vaccine', 'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => $now, 'updated_at' => $now]);
        $entityId = DB::table('phr_ehi_entities')->insertGetId(['patient_id' => $patient->id, 'source_id' => $sourceId, 'table_name' => 'IMMUNE', 'key_digest' => str_repeat('a', 64), 'key_json' => '{"IMMUNE_ID":"1"}', 'created_at' => $now, 'updated_at' => $now]);
        $revisionId = DB::table('phr_ehi_revisions')->insertGetId(['patient_id' => $patient->id, 'entity_id' => $entityId, 'first_package_id' => $packageId, 'content_digest' => str_repeat('b', 64), 'values_json' => '{"IMMUNE_ID":"1"}', 'created_at' => $now, 'updated_at' => $now]);
        $proposalId = DB::table('phr_ehi_proposals')->insertGetId(['patient_id' => $patient->id, 'package_id' => $packageId, 'mapping' => 'immunization', 'mapping_version' => 'synthetic-1', 'subject_key' => str_repeat('c', 64), 'revision_digest' => str_repeat('d', 64), 'kind' => 'create', 'status' => 'accepted', 'preview_digest' => str_repeat('e', 64), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('phr_ehi_proposal_decisions')->insert(['patient_id' => $patient->id, 'proposal_id' => $proposalId, 'actor_user_id' => $ownerId, 'decision' => 'accept', 'previous_status' => 'pending', 'mapping_version' => 'synthetic-1', 'revision_digest' => str_repeat('d', 64), 'linked_immunization_id' => $immunizationId, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('phr_ehi_record_links')->insert(['patient_id' => $patient->id, 'revision_id' => $revisionId, 'proposal_id' => $proposalId, 'immunization_id' => $immunizationId, 'link_kind' => 'projected', 'mapping_version' => 'synthetic-1', 'created_by_user_id' => $ownerId, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function seedEhiPackage(PhrPatient $patient, int $ownerId): array
    {
        $bytes = "PAT_ID\tSYNTHETIC_COLUMN\n000042\tvalue\n";
        $digest = hash('sha256', $bytes);
        $key = PhrStorageKey::ehiBlob((int) $patient->id, $digest);
        Storage::disk('phr_documents')->put($key, $bytes);
        $sourceId = DB::table('phr_ehi_sources')->insertGetId([
            'patient_id' => $patient->id,
            'created_by_user_id' => $ownerId,
            'label' => 'Synthetic source',
            'source_patient_key' => '000042',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $packageId = DB::table('phr_ehi_packages')->insertGetId([
            'patient_id' => $patient->id,
            'source_id' => $sourceId,
            'created_by_user_id' => $ownerId,
            'bound_by_user_id' => $ownerId,
            'manifest_digest' => hash('sha256', 'synthetic manifest'),
            'intake_kind' => 'directory',
            'member_count' => 1,
            'total_bytes' => strlen($bytes),
            'preservation_status' => 'preserved',
            'accounting_status' => 'accounted',
            'binding_status' => 'bound',
            'lease_token' => '00000000-0000-4000-8000-0000000000bb',
            'lease_expires_at' => now()->subMinute(),
            'checkpoint_json' => json_encode(['step' => 'synthetic'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $blobId = DB::table('phr_ehi_blobs')->insertGetId([
            'patient_id' => $patient->id,
            'sha256' => $digest,
            'byte_size' => strlen($bytes),
            'storage_disk' => 'phr_documents',
            'storage_path' => $key,
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $memberId = DB::table('phr_ehi_package_members')->insertGetId([
            'patient_id' => $patient->id,
            'package_id' => $packageId,
            'blob_id' => $blobId,
            'path' => 'SYNTHETIC_TABLE.tsv',
            'path_sha256' => hash('sha256', 'SYNTHETIC_TABLE.tsv'),
            'original_path' => 'SYNTHETIC_TABLE.tsv',
            'byte_size' => strlen($bytes),
            'sha256' => $digest,
            'kind' => 'table',
            'table_name' => 'SYNTHETIC_TABLE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('phr_ehi_table_accounts')->insert([
            'patient_id' => $patient->id,
            'package_id' => $packageId,
            'member_id' => $memberId,
            'table_name' => 'SYNTHETIC_TABLE',
            'state' => 'parsed',
            'source_row_count' => 1,
            'parser_version' => 'synthetic-1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('phr_ehi_findings')->insert([
            'patient_id' => $patient->id,
            'package_id' => $packageId,
            'member_id' => $memberId,
            'code' => 'synthetic_finding',
            'severity' => 'info',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$bytes, $digest];
    }

    /**
     * Replaces (or, given nulls, removes) the single EHI artifact and its manifest entry.
     *
     * @param  \Closure(array<string, mixed>): array{array<string, mixed>|null, string|null}  $rewrite
     */
    private function rewriteEhiArtifact(string $archivePath, \Closure $rewrite): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archivePath));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $index = array_search('ehi', array_column($manifest['artifacts'], 'kind'), true);
        $this->assertIsInt($index);
        $artifact = $manifest['artifacts'][$index];
        [$replacement, $bytes] = $rewrite($artifact);
        $this->assertTrue($zip->deleteName((string) $artifact['path']));
        if ($replacement === null) {
            unset($manifest['artifacts'][$index]);
            $manifest['artifacts'] = array_values($manifest['artifacts']);
        } else {
            $manifest['artifacts'][$index] = $replacement;
            $this->assertTrue($zip->addFromString((string) $artifact['path'], (string) $bytes));
        }
        $this->assertTrue($zip->deleteName('manifest.json'));
        $this->assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        $zip->close();
    }

    /** @param list<string> $tables */
    private function removeTables(string $archivePath, array $tables): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archivePath));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($tables as $table) {
            $this->assertTrue($zip->deleteName((string) $manifest['tables'][$table]['path']));
            unset($manifest['tables'][$table]);
        }
        $this->assertTrue($zip->deleteName('manifest.json'));
        $this->assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        $zip->close();
    }

    private function assertPreviewFails(string $archivePath, int $ownerId, string $category): void
    {
        $attempt = app(PhrNativeRestoreService::class)->createPreview($this->upload($archivePath), $ownerId, false);
        try {
            app(PhrNativeRestoreService::class)->preview($attempt);
            $this->fail("Preview must fail closed with {$category}.");
        } catch (NativeRestoreException $exception) {
            $this->assertSame($category, $exception->failureCategory);
        }
        $this->assertSame($category, $attempt->refresh()->failure_category);
    }

    private function patientWithOwnerGrant(int $ownerId): PhrPatient
    {
        $patient = PhrPatient::query()->create([
            'owner_user_id' => $ownerId,
            'display_name' => 'Synthetic Restore Patient',
            'relationship' => 'self',
            'birth_date' => '2000-01-01',
            'sex_at_birth' => 'unknown',
            'notes' => 'Synthetic restore fixture.',
        ]);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $ownerId,
            'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $ownerId,
            'granted_at' => now(),
        ]);

        return $patient;
    }

    private function metadataOnlyDocument(PhrPatient $patient, int $ownerId, string $title): void
    {
        PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $ownerId,
            'title' => $title,
            'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'byte_size' => 0,
            'source' => 'manual_upload',
        ]);
    }

    private function labWithRange(PhrPatient $patient, int $ownerId, string $analyte, string $range): void
    {
        DB::table('phr_lab_results')->insert([
            'patient_id' => $patient->id,
            'user_id' => $ownerId,
            'test_name' => 'Synthetic panel',
            'analyte' => $analyte,
            'value' => '1',
            'reference_range_text' => $range,
            'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function archiveCopy(PhrPatient $patient, int $ownerId): string
    {
        $backup = app(PhrNativeBackupService::class)->createQueuedBackup($patient, $ownerId);
        $backup = app(PhrNativeBackupService::class)->generate($backup);
        $copy = tempnam(sys_get_temp_dir(), 'phr-restore-test-');
        $this->assertIsString($copy);
        $this->assertTrue(copy(Storage::disk('phr_exports')->path((string) $backup->storage_path), $copy));

        return $copy;
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile($path, 'synthetic-native.zip', 'application/zip', null, true);
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $mutate */
    private function mutateTableRecords(string $archivePath, string $table, \Closure $mutate): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archivePath));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $entry = $manifest['tables'][$table];
        $records = [];
        foreach (array_filter(explode("\n", (string) $zip->getFromName($entry['path']))) as $line) {
            $record = $mutate(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            $record['contentHash'] = hash('sha256', PhrNativeRecordCodec::canonicalJson([
                'attributes' => $record['attributes'],
                'relationships' => $record['relationships'],
            ]));
            $records[] = PhrNativeRecordCodec::canonicalJson($record);
        }
        $encoded = implode("\n", $records)."\n";
        $manifest['tables'][$table]['sha256'] = hash('sha256', $encoded);
        $this->assertTrue($zip->deleteName($entry['path']));
        $this->assertTrue($zip->addFromString($entry['path'], $encoded));
        $this->assertTrue($zip->deleteName('manifest.json'));
        $this->assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        $zip->close();
    }

    /** Links first, as patient deletion does: on MariaDB the patient's cascade alone refuses them. */
    private function deletePatientWithDocumentLinks(int $patientId): void
    {
        DB::table('phr_document_relations')->where('patient_id', $patientId)->delete();
        DB::table('phr_patients')->where('id', $patientId)->delete();
    }

    private function readyAttempt(string $archivePath, int $ownerId, bool $restoreAccessGrants = false): PhrNativeRestoreAttempt
    {
        $attempt = app(PhrNativeRestoreService::class)->createPreview($this->upload($archivePath), $ownerId, $restoreAccessGrants);

        return app(PhrNativeRestoreService::class)->preview($attempt);
    }

    private function restoreAudit(int $actorUserId, string $status, \DateTimeInterface $completedAt): PhrNativeRestoreAttempt
    {
        $attempt = PhrNativeRestoreAttempt::query()->create([
            'actor_user_id' => $actorUserId,
            'source_storage_disk' => 'phr_exports',
            'source_storage_path' => null,
            'source_file_size_bytes' => 1,
            'uploaded_bytes' => 1,
            'archive_sha256' => str_repeat('a', 64),
            'schema_version' => 1,
            'patient_native_id' => '00000000-0000-4000-8000-000000000001',
            'target_patient_root_id' => 101,
            'plan_digest' => str_repeat('b', 64),
            'plan_counts_json' => ['tables' => [], 'artifacts' => [], 'blockers' => []],
            'access_grant_count' => 0,
            'restore_access_grants' => false,
            'status' => $status,
            'failure_category' => $status === PhrNativeRestoreAttempt::STATUS_FAILED ? 'synthetic_failure' : null,
            'expires_at' => now()->subDay(),
            'completed_at' => $completedAt,
        ]);
        DB::table('phr_native_restore_attempts')->where('id', $attempt->id)->update([
            'created_at' => $completedAt,
            'updated_at' => $completedAt,
        ]);

        return $attempt;
    }
}

<?php

namespace Tests\Feature\PHR;

use App\Jobs\PHR\GeneratePhrNativeBackupJob;
use App\Models\PhrDocument;
use App\Models\PhrNativeBackup;
use App\Models\PhrNativeBackupAudit;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Services\PHR\DataHub\PhrPatientDeletionCleanupService;
use App\Services\PHR\NativeBackup\NativeBackupException;
use App\Services\PHR\NativeBackup\PhrNativeArchiveBuilder;
use App\Services\PHR\NativeBackup\PhrNativeBackupCatalog;
use App\Services\PHR\NativeBackup\PhrNativeBackupService;
use App\Services\PHR\NativeBackup\PhrNativeRecordCodec;
use App\Services\PHR\NativeBackup\PhrNativeSnapshotService;
use App\Support\Storage\PhrStorageKey;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Support\Database\QuotedSql;
use Tests\Support\PhrNativeBackupTestReader;
use Tests\TestCase;
use ZipArchive;

class PhrNativeBackupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('phr_documents');
        Storage::fake('phr_dicom');
        Storage::fake('phr_exports');
        Queue::fake();
    }

    public function test_native_backup_is_owner_only_queued_and_private(): void
    {
        $owner = $this->createUser();
        $manager = $this->createUser();
        $unrelatedUser = $this->createUser();
        $patient = $this->createPatient($owner);

        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $manager->id,
            'access_level' => PhrPatientUserAccess::LEVEL_MANAGER,
            'granted_by_user_id' => $owner->id,
            'granted_at' => now(),
        ]);

        $this->actingAs($manager)
            ->postJson("/api/phr/patients/{$patient->id}/native-backups")
            ->assertForbidden();
        $this->actingAs($unrelatedUser)
            ->postJson("/api/phr/patients/{$patient->id}/native-backups")
            ->assertNotFound();

        $response = $this->actingAs($owner)
            ->postJson("/api/phr/patients/{$patient->id}/native-backups")
            ->assertAccepted()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('Pragma', 'no-cache')
            ->assertJsonPath('backup.format', PhrNativeBackupCatalog::FORMAT)
            ->assertJsonPath('backup.schema_version', PhrNativeBackupCatalog::SCHEMA_VERSION)
            ->assertJsonPath('backup.status', PhrNativeBackup::STATUS_PENDING)
            ->assertJsonPath('backup.download_url', null);

        $backupId = (int) $response->json('backup.id');
        $this->assertNull(PhrNativeBackup::query()->findOrFail($backupId)->expires_at);
        Queue::assertPushed(
            GeneratePhrNativeBackupJob::class,
            fn (GeneratePhrNativeBackupJob $job): bool => $job->backupId === $backupId
                && $job->queue === 'phr-exports',
        );

        $this->actingAs($owner)
            ->getJson("/api/phr/patients/{$patient->id}/native-backups")
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('Pragma', 'no-cache')
            ->assertJsonPath('backups.0.id', $backupId);
    }

    public function test_active_backup_is_reused_but_every_completed_backup_request_gets_a_new_snapshot(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        $service = app(PhrNativeBackupService::class);
        $original = $service->createQueuedBackup($patient, (int) $owner->id);

        $this->assertSame($original->id, $service->createQueuedBackup($patient, (int) $owner->id)->id);

        $original->update(['status' => PhrNativeBackup::STATUS_PROCESSING]);
        $this->assertSame($original->id, $service->createQueuedBackup($patient, (int) $owner->id)->id);

        $original->update([
            'status' => PhrNativeBackup::STATUS_READY,
            'storage_path' => 'phr/native-backups/fixture/current.zip',
            'generated_at' => now()->addSecond(),
            'expires_at' => now()->addHour(),
        ]);
        $replacement = $service->createQueuedBackup($patient, (int) $owner->id);

        $this->assertNotSame($original->id, $replacement->id);
        $this->assertSame(PhrNativeBackup::STATUS_PENDING, $replacement->status);
        $this->assertSame(2, PhrNativeBackup::query()->where('patient_id', $patient->id)->count());
        Queue::assertPushed(GeneratePhrNativeBackupJob::class, 2);
    }

    public function test_abandoned_active_backup_is_redispatched_after_its_lease_expires(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        $service = app(PhrNativeBackupService::class);
        $backup = $service->createQueuedBackup($patient, (int) $owner->id);

        DB::table('phr_native_backups')->where('id', $backup->id)->update([
            'updated_at' => now()->subMinutes(16),
        ]);
        $redispatched = $service->createQueuedBackup($patient, (int) $owner->id);

        $this->assertSame($backup->id, $redispatched->id);
        $this->assertTrue($redispatched->updated_at?->isAfter(now()->subMinute()));
        Queue::assertPushed(GeneratePhrNativeBackupJob::class, 2);
    }

    public function test_native_backup_job_drops_overlapping_dispatches(): void
    {
        $job = new GeneratePhrNativeBackupJob(123);
        $middleware = $job->middleware();

        $this->assertCount(1, $middleware);
        $this->assertSame('phr-native-backup:123', $middleware[0]->key);
        $this->assertNull($middleware[0]->releaseAfter);
        $this->assertSame(360, $middleware[0]->expiresAfter);
    }

    public function test_all_relational_snapshot_queries_run_inside_one_transaction(): void
    {
        $owner = $this->createUser();
        $patient = $this->seedCompletePatientGraph($owner, $this->createUser());
        $outsideLevel = DB::transactionLevel();
        $transactionLevels = [];
        DB::listen(function (QueryExecuted $query) use (&$transactionLevels): void {
            if (str_contains($query->sql, 'phr_')) {
                $transactionLevels[] = DB::transactionLevel();
            }
        });

        // Rows, the identities assigned to them, and the related rows they name
        // are all read (page by page) inside the one snapshot transaction.
        $result = app(PhrNativeArchiveBuilder::class)->build($patient);
        try {
            $this->assertSame(array_keys(PhrNativeBackupCatalog::included()), array_keys($result->counts));
            $this->assertNotEmpty($transactionLevels);
            $this->assertNotContains($outsideLevel, $transactionLevels);
            $this->assertSame($outsideLevel, DB::transactionLevel());
        } finally {
            @unlink($result->path);
        }
    }

    public function test_snapshot_streams_every_table_in_bounded_id_pages(): void
    {
        config(['phr.native_backup_chunk_size' => 2]);
        $owner = $this->createUser();
        $patient = $this->seedCompletePatientGraph($owner, $this->createUser());
        $this->seedExtraPagedRows($patient, $owner);
        $catalogTables = array_keys(PhrNativeBackupCatalog::included());
        $selects = [];
        DB::listen(function (QueryExecuted $query) use (&$selects, $catalogTables): void {
            if (preg_match('/^select .*? from "([a-z_]+)"/', QuotedSql::of($query->sql), $match) === 1 && in_array($match[1], $catalogTables, true)) {
                $selects[$match[1]][] = [QuotedSql::of($query->sql), $query->bindings];
            }
        });

        $result = app(PhrNativeArchiveBuilder::class)->build($patient);
        @unlink($result->path);

        // Five lab results at a page size of two: three keyset pages (2, 2, 1),
        // each ordered by id and limited, the later ones resuming after the last id.
        $this->assertSame(5, $result->counts['phr_lab_results']);
        $labPages = array_values(array_filter(
            $selects['phr_lab_results'],
            static fn (array $select): bool => str_contains($select[0], 'limit 2'),
        ));
        $this->assertCount(4, $labPages);
        foreach ($labPages as $index => [$sql]) {
            $this->assertStringContainsString('order by "id" asc limit 2', $sql);
            $this->assertSame($index > 0, str_contains($sql, '"id" > ?'));
        }
        $this->assertSame(5, $result->counts['phr_ehi_entities']);
        $this->assertSame(5, $result->counts['phr_ehi_revisions']);
        $this->assertSame(5, $result->counts['phr_ehi_occurrences']);

        // No catalog table is ever read whole: a read is either one limited page
        // or a lookup of at most one page's related ids.
        foreach ($selects as $table => $tableSelects) {
            foreach ($tableSelects as [$sql]) {
                $paged = preg_match('/\blimit ([0-9]+)\b/', $sql, $limit) === 1 && (int) $limit[1] >= 1 && (int) $limit[1] <= 2;
                $lookup = preg_match('/"id" in \(([?, ]+)\)/', $sql, $ids) === 1 && substr_count($ids[1], '?') <= 2;
                $this->assertTrue($paged || $lookup, $table.' was read without a page bound: '.$sql);
            }
        }
    }

    public function test_archive_records_are_identical_whatever_the_page_size(): void
    {
        $this->freezeTime();
        $owner = $this->createUser();
        $patient = $this->seedCompletePatientGraph($owner, $this->createUser());
        $this->seedExtraPagedRows($patient, $owner);

        // The first (paged) build assigns every identity; the second reuses them.
        config(['phr.native_backup_chunk_size' => 2]);
        $paged = app(PhrNativeArchiveBuilder::class)->build($patient);
        $identityCount = DB::table('phr_native_record_identities')->count();
        config(['phr.native_backup_chunk_size' => PhrNativeSnapshotService::DEFAULT_CHUNK_SIZE]);
        $whole = app(PhrNativeArchiveBuilder::class)->build($patient);
        try {
            $this->assertSame($identityCount, DB::table('phr_native_record_identities')->count());
            $this->assertSame(
                array_sum(array_map('intval', $whole->counts)) + 2, // + the owner and reviewer actors
                $identityCount,
            );
            $this->assertSame($whole->counts, $paged->counts);
            $this->assertSame(
                PhrNativeRecordCodec::canonicalJson($whole->manifest),
                PhrNativeRecordCodec::canonicalJson($paged->manifest),
            );
            foreach ($whole->manifest['tables'] as $table => $entry) {
                $this->assertSame(
                    $this->archiveEntry($whole->path, $entry['path']),
                    $this->archiveEntry($paged->path, $entry['path']),
                    $table,
                );
            }
        } finally {
            @unlink($paged->path);
            @unlink($whole->path);
        }
    }

    public function test_worker_failure_marks_active_backup_terminal_and_preserves_domain_failure(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        $backup = $this->newBackup($patient, $owner);
        $backup->update(['status' => PhrNativeBackup::STATUS_PROCESSING]);
        $job = new GeneratePhrNativeBackupJob($backup->id);

        $this->assertTrue($job->failOnTimeout);
        $job->failed(new \RuntimeException('Synthetic worker failure'));

        $this->assertDatabaseHas('phr_native_backups', [
            'id' => $backup->id,
            'status' => PhrNativeBackup::STATUS_FAILED,
            'failure_category' => 'queue_failure',
        ]);
        $this->assertDatabaseHas('phr_native_backup_audits', [
            'patient_root_id' => $patient->id,
            'outcome' => 'failed',
            'failure_category' => 'queue_failure',
        ]);

        $backup->update(['failure_category' => 'size_limit']);
        $job->failed(new \RuntimeException('Synthetic retry exhaustion'));
        $this->assertSame('size_limit', $backup->refresh()->failure_category);
    }

    public function test_patient_api_deletion_removes_native_archive_before_rows_cascade(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        $path = 'phr/native-backups/fixture/patient-delete.zip';
        Storage::disk('phr_exports')->put($path, 'synthetic archive');
        $backup = PhrNativeBackup::query()->create([
            'patient_id' => $patient->id,
            'requested_by_user_id' => $owner->id,
            'status' => PhrNativeBackup::STATUS_READY,
            'schema_version' => PhrNativeBackupCatalog::SCHEMA_VERSION,
            'storage_disk' => 'phr_exports',
            'storage_path' => $path,
            'expires_at' => now()->addHour(),
        ]);

        $response = $this->deletePatient($owner, $patient)->assertAccepted();
        app(PhrPatientDeletionCleanupService::class)->cleanup((int) $response->json('deletion.id'));

        Storage::disk('phr_exports')->assertMissing($path);
        $this->assertDatabaseMissing('phr_native_backups', ['id' => $backup->id]);
        $this->assertDatabaseMissing('phr_patients', ['id' => $patient->id]);
    }

    public function test_patient_deletion_waits_for_processing_backup_finalization(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        $backup = $this->newBackup($patient, $owner);
        $backup->update(['status' => PhrNativeBackup::STATUS_PROCESSING]);

        $this->deletePatient($owner, $patient)
            ->assertConflict();

        $this->assertDatabaseHas('phr_native_backups', [
            'id' => $backup->id,
            'status' => PhrNativeBackup::STATUS_PROCESSING,
        ]);
        $this->assertDatabaseHas('phr_patients', ['id' => $patient->id]);

        DB::table('phr_native_backups')->where('id', $backup->id)->update([
            'updated_at' => now()->subMinutes(16),
        ]);
        $this->deletePatient($owner, $patient)->assertAccepted();
        $this->assertDatabaseMissing('phr_patients', ['id' => $patient->id]);
    }

    public function test_partial_archive_cleanup_failure_is_durable_after_database_deletion(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        $first = $this->readyBackup($patient, $owner, 'phr/native-backups/fixture/first.zip');
        $second = $this->readyBackup($patient, $owner, 'phr/native-backups/fixture/second.zip');

        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->once()->with((string) $first->storage_path)->andReturnTrue()->ordered();
        $disk->shouldReceive('delete')->once()->with((string) $first->storage_path)->andReturnTrue()->ordered();
        $disk->shouldReceive('exists')->once()->with((string) $first->storage_path)->andReturnFalse()->ordered();
        $disk->shouldReceive('exists')->once()->with((string) $second->storage_path)->andReturnTrue()->ordered();
        $disk->shouldReceive('delete')->once()->with((string) $second->storage_path)->andReturnFalse()->ordered();
        Storage::shouldReceive('disk')->twice()->with('phr_exports')->andReturn($disk);

        $response = $this->deletePatient($owner, $patient)
            ->assertAccepted()
            ->assertJsonPath('deletion.status', 'pending_cleanup');
        try {
            app(PhrPatientDeletionCleanupService::class)->cleanup((int) $response->json('deletion.id'));
            $this->fail('Synthetic partial storage cleanup should fail.');
        } catch (\RuntimeException) {
            // The durable work row is asserted below.
        }

        $this->assertDatabaseMissing('phr_native_backups', ['id' => $first->id]);
        $this->assertDatabaseMissing('phr_native_backups', ['id' => $second->id]);
        $this->assertDatabaseMissing('phr_patients', ['id' => $patient->id]);
        $this->assertDatabaseHas('phr_patient_deletion_artifacts', [
            'deletion_id' => (int) $response->json('deletion.id'),
            'storage_key' => $second->storage_path,
            'status' => 'failed',
        ]);
    }

    public function test_archive_round_trips_every_catalog_table_with_stable_hashes_and_artifacts(): void
    {
        $owner = $this->createUser();
        $reviewer = $this->createUser();
        $patient = $this->seedCompletePatientGraph($owner, $reviewer);

        $backup = $this->generate($patient, $owner);
        $this->assertNotNull($backup->generated_at);
        $this->assertMatchesRegularExpression(
            '#^patients/'.$patient->id.'/exports/[0-9a-f-]{36}/phr-native-v1\.zip$#',
            (string) $backup->storage_path,
        );
        $this->assertTrue($backup->expires_at?->between(
            now()->addDays(7)->subMinute(),
            now()->addDays(7)->addMinute(),
        ));
        $firstManifest = $this->manifest($backup);
        $archivePath = Storage::disk('phr_exports')->path((string) $backup->storage_path);

        $this->assertSame(PhrNativeBackupCatalog::FORMAT, $firstManifest['format']);
        $this->assertSame(PhrNativeBackupCatalog::SCHEMA_VERSION, $firstManifest['schemaVersion']);
        $this->assertSame('durable-opaque-uuid', $firstManifest['identity']['scheme']);
        $this->assertTrue($firstManifest['container']['zip64']);
        $this->assertSame('stored-artifacts', $firstManifest['container']['compression']);
        $this->assertSame('fail_closed', $firstManifest['container']['oversizePolicy']);
        $this->assertSame('included_with_deleted_at_and_source_bytes', $firstManifest['decisions']['softDeletedDocuments']);
        $this->assertSame('review_only_never_auto_restore', $firstManifest['decisions']['accessGrants']);
        $expectedTables = array_keys(PhrNativeBackupCatalog::included());
        $manifestTables = array_keys($firstManifest['tables']);
        sort($expectedTables);
        sort($manifestTables);
        $this->assertSame($expectedTables, $manifestTables);
        $expectedExclusions = array_keys(PhrNativeBackupCatalog::excluded());
        $manifestExclusions = array_keys($firstManifest['exclusions']['tables']);
        sort($expectedExclusions);
        sort($manifestExclusions);
        $this->assertSame($expectedExclusions, $manifestExclusions);
        $this->assertSame(2, $firstManifest['tables']['phr_documents']['count']);
        $this->assertSame(2, $firstManifest['tables']['phr_patient_user_access']['count']);
        $this->assertSame(3, count($firstManifest['artifacts']));
        $this->assertSame(['dicom', 'document', 'ehi'], $this->artifactKinds($firstManifest));
        $this->assertSame(2, $firstManifest['tables']['phr_ehi_table_accounts']['count']);
        $this->assertSame(2, $firstManifest['tables']['phr_ehi_findings']['count']);
        foreach (['phr_ehi_entities' => 1, 'phr_ehi_revisions' => 1, 'phr_ehi_occurrences' => 1, 'phr_ehi_proposals' => 1, 'phr_ehi_proposal_revisions' => 1, 'phr_ehi_proposal_decisions' => 1, 'phr_ehi_record_links' => 2] as $evidenceTable => $count) {
            $this->assertSame($count, $firstManifest['tables'][$evidenceTable]['count'], $evidenceTable);
        }
        $packageRecords = $this->archiveEntry($archivePath, $firstManifest['tables']['phr_ehi_packages']['path']);
        foreach (['lease_token', 'lease_expires_at', 'checkpoint_json', 'preview_generation_started', 'preview_generation_completed'] as $operational) {
            $this->assertStringNotContainsString('"'.$operational.'"', $packageRecords);
        }
        $this->assertStringNotContainsString('"preview_generation"', $this->archiveEntry($archivePath, $firstManifest['tables']['phr_ehi_proposals']['path']));
        $this->assertStringNotContainsString('"storage_path"', $this->archiveEntry($archivePath, $firstManifest['tables']['phr_ehi_blobs']['path']));
        $ehiArtifact = $firstManifest['artifacts'][array_search('ehi', array_column($firstManifest['artifacts'], 'kind'), true)];
        $this->assertSame('artifacts/ehi/'.$ehiArtifact['recordNativeId'].'.blob', $ehiArtifact['path']);
        $this->assertSame(
            hash('sha256', $this->archiveEntry($archivePath, $ehiArtifact['path'])),
            DB::table('phr_ehi_blobs')->where('patient_id', $patient->id)->value('sha256'),
        );

        $downloadUrl = URL::temporarySignedRoute(
            'phr.native-backups.download',
            now()->addMinutes(5),
            ['backup' => $backup->id],
        );
        $this->actingAs($reviewer)->get($downloadUrl)->assertForbidden();
        $this->actingAs($owner)
            ->get($downloadUrl)
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('Pragma', 'no-cache')
            ->assertDownload('phr-native-v1-backup.zip');

        $accessRecords = $this->archiveEntry($archivePath, $firstManifest['tables']['phr_patient_user_access']['path']);
        $this->assertStringNotContainsString((string) $reviewer->email, $accessRecords);
        $this->assertStringNotContainsString((string) $reviewer->name, $accessRecords);
        $this->assertStringContainsString('"access_level":"viewer"', $accessRecords);

        $documentRecords = $this->archiveEntry($archivePath, $firstManifest['tables']['phr_documents']['path']);
        $this->assertStringContainsString('"deleted_at":', $documentRecords);

        $this->assertSame(
            [
                'id', 'actor_user_id', 'patient_root_id', 'operation', 'schema_version',
                'archive_sha256', 'counts_json', 'outcome', 'failure_category', 'created_at', 'updated_at',
            ],
            array_keys(PhrNativeBackupAudit::query()->sole()->getAttributes()),
        );

        // Empty the PHR domain while retaining the private archive bytes. Audit rows
        // intentionally survive because they have no cascading patient foreign key.
        $patient->delete();
        $this->assertSame(0, PhrPatient::query()->count());
        foreach (array_keys(PhrNativeBackupCatalog::included()) as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table.' was not emptied');
        }

        $restoredOwner = $this->createUser();
        $restoredPatientId = (new PhrNativeBackupTestReader($archivePath))->restore(
            $restoredOwner,
            restoreAccessGrants: true, // Explicit test-only proof; production restore is out of scope.
        );

        $this->assertSame([], $this->foreignKeyViolations());
        $this->assertNull(DB::table('phr_ehi_packages')->where('patient_id', $restoredPatientId)->value('lease_token'));
        // Evidence links and decision history point at the restored clinical rows.
        $restoredImmunizationId = DB::table('phr_immunizations')->where('patient_id', $restoredPatientId)->value('id');
        $restoredDocumentIds = DB::table('phr_documents')->where('patient_id', $restoredPatientId)->pluck('id')->all();
        $this->assertSame(
            DB::table('phr_ehi_revisions')->where('patient_id', $restoredPatientId)->value('id'),
            DB::table('phr_ehi_proposal_revisions')->where('patient_id', $restoredPatientId)->value('revision_id'),
        );
        $this->assertSame($restoredImmunizationId, DB::table('phr_ehi_proposal_decisions')->where('patient_id', $restoredPatientId)->value('linked_immunization_id'));
        $this->assertSame($restoredImmunizationId, DB::table('phr_ehi_record_links')->where('patient_id', $restoredPatientId)->where('link_kind', 'projected')->value('immunization_id'));
        $this->assertContains(DB::table('phr_ehi_record_links')->where('patient_id', $restoredPatientId)->where('link_kind', 'bridged')->value('document_id'), $restoredDocumentIds);
        $restoredBlob = DB::table('phr_ehi_blobs')->where('patient_id', $restoredPatientId)->sole();
        $this->assertSame((string) $restoredBlob->sha256, hash('sha256', Storage::disk((string) $restoredBlob->storage_disk)->get((string) $restoredBlob->storage_path)));
        $restoredPatient = PhrPatient::query()->findOrFail($restoredPatientId);
        $secondBackup = $this->generate($restoredPatient, $restoredOwner);
        $secondManifest = $this->manifest($secondBackup);

        foreach (array_keys(PhrNativeBackupCatalog::included()) as $table) {
            $this->assertSame($firstManifest['tables'][$table]['count'], $secondManifest['tables'][$table]['count'], $table.' count changed');
            $this->assertSame($firstManifest['tables'][$table]['sha256'], $secondManifest['tables'][$table]['sha256'], $table.' content hash changed');
        }

        $projectArtifact = static fn (array $artifact): array => array_intersect_key(
            $artifact,
            array_flip(['kind', 'size', 'sha256']),
        );
        $firstArtifacts = collect($firstManifest['artifacts'])->keyBy('recordNativeId')->map($projectArtifact)->all();
        $secondArtifacts = collect($secondManifest['artifacts'])->keyBy('recordNativeId')->map($projectArtifact)->all();
        $this->assertSame($firstArtifacts, $secondArtifacts);
    }

    public function test_an_artifact_changed_after_its_check_fails_the_backup(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        $bytes = 'synthetic-bytes-0123456789';
        Storage::disk(PhrDocument::STORAGE_DISK)->put('fixtures/changing.bin', $bytes);
        PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'uploaded_by_user_id' => $owner->id,
            'title' => 'Synthetic changing artifact',
            'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => 'fixtures/changing.bin',
            'mime_type' => 'application/octet-stream',
            'byte_size' => strlen($bytes),
            'file_hash' => hash('sha256', $bytes),
            'source' => 'manual_upload',
        ]);
        // The first read (the check) sees the recorded bytes; the second (the
        // archive write) sees same-length bytes that differ.
        /** @var FilesystemAdapter $fake */
        $fake = Storage::disk(PhrDocument::STORAGE_DISK);
        $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
        {
            public int $reads = 0;

            public function readStream($path)
            {
                if ($path !== 'fixtures/changing.bin' || ++$this->reads < 2) {
                    return parent::readStream($path);
                }
                $swapped = fopen('php://memory', 'w+b');
                fwrite($swapped, strrev((string) parent::get($path)));
                rewind($swapped);

                return $swapped;
            }
        };
        Storage::set(PhrDocument::STORAGE_DISK, $disk);

        $backup = $this->newBackup($patient, $owner);
        try {
            app(PhrNativeBackupService::class)->generate($backup);
            $this->fail('An artifact that changed after its check must fail the backup.');
        } catch (NativeBackupException $exception) {
            $this->assertSame('artifact_hash_mismatch', $exception->failureCategory);
        }
        $this->assertSame(2, $disk->reads);
        $this->assertDatabaseHas('phr_native_backups', ['id' => $backup->id, 'status' => PhrNativeBackup::STATUS_FAILED, 'storage_path' => null]);
    }

    public function test_missing_object_and_size_ceiling_fail_without_leaking_storage_details(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'uploaded_by_user_id' => $owner->id,
            'title' => 'Synthetic missing artifact',
            'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => 'fixtures/missing-artifact.bin',
            'mime_type' => 'application/octet-stream',
            'byte_size' => 16,
            'file_hash' => str_repeat('0', 64),
            'source' => 'manual_upload',
        ]);

        $missing = $this->newBackup($patient, $owner);
        try {
            app(PhrNativeBackupService::class)->generate($missing);
            $this->fail('A missing artifact must fail closed.');
        } catch (NativeBackupException $exception) {
            $this->assertSame('artifact_unreadable', $exception->failureCategory);
            $this->assertSame('Native backup generation failed.', $exception->getMessage());
            $this->assertStringNotContainsString('missing-artifact', $exception->getMessage());
        }
        $this->assertDatabaseHas('phr_native_backups', [
            'id' => $missing->id,
            'status' => PhrNativeBackup::STATUS_FAILED,
            'storage_path' => null,
            'failure_category' => 'artifact_unreadable',
        ]);
        $this->assertDatabaseHas('phr_native_backup_audits', [
            'patient_root_id' => $patient->id,
            'outcome' => 'failed',
            'failure_category' => 'artifact_unreadable',
        ]);

        PhrDocument::query()->forceDelete();
        $bytes = 'synthetic-ceiling-payload';
        Storage::disk('phr_documents')->put('fixtures/ceiling-artifact.bin', $bytes);
        PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'title' => 'Synthetic ceiling artifact',
            'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => 'fixtures/ceiling-artifact.bin',
            'mime_type' => 'application/octet-stream',
            'byte_size' => strlen($bytes),
            'file_hash' => hash('sha256', $bytes),
            'source' => 'manual_upload',
        ]);
        config(['phr.native_backup_max_uncompressed_bytes' => strlen($bytes) - 1]);

        $oversize = $this->newBackup($patient, $owner);
        try {
            app(PhrNativeBackupService::class)->generate($oversize);
            $this->fail('An oversized archive must fail closed.');
        } catch (NativeBackupException $exception) {
            $this->assertSame('size_limit', $exception->failureCategory);
        }
        $this->assertSame(PhrNativeBackup::STATUS_FAILED, $oversize->refresh()->status);
        $this->assertNull($oversize->storage_path);
        Storage::disk('phr_exports')->assertDirectoryEmpty('phr/native-backups');
    }

    public function test_expired_native_archive_is_pruned_from_storage_and_database(): void
    {
        $owner = $this->createUser();
        $patient = $this->createPatient($owner);
        $path = 'phr/native-backups/fixture/expired.zip';
        Storage::disk('phr_exports')->put($path, 'synthetic archive');
        $backup = PhrNativeBackup::query()->create([
            'patient_id' => $patient->id,
            'requested_by_user_id' => $owner->id,
            'status' => PhrNativeBackup::STATUS_READY,
            'schema_version' => PhrNativeBackupCatalog::SCHEMA_VERSION,
            'storage_disk' => 'phr_exports',
            'storage_path' => $path,
            'expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($owner)
            ->getJson("/api/phr/patients/{$patient->id}/native-backups")
            ->assertOk()
            ->assertJsonPath('backups.0.status', PhrNativeBackup::STATUS_READY)
            ->assertJsonPath('backups.0.download_url', null);

        $this->artisan('phr:native-backups:purge')->assertSuccessful();

        Storage::disk('phr_exports')->assertMissing($path);
        $this->assertDatabaseMissing('phr_native_backups', ['id' => $backup->id]);
    }

    private function createPatient(User $owner): PhrPatient
    {
        return PhrPatient::query()->create([
            'owner_user_id' => $owner->id,
            'display_name' => 'Synthetic Patient',
            'relationship' => 'self',
            'birth_date' => '2000-01-01',
            'sex_at_birth' => 'unknown',
            'notes' => 'Synthetic round-trip fixture.',
        ]);
    }

    private function seedCompletePatientGraph(User $owner, User $reviewer): PhrPatient
    {
        $patient = $this->createPatient($owner);
        $now = '2026-01-02 03:04:05';
        foreach ([
            [$owner->id, PhrPatientUserAccess::LEVEL_OWNER],
            [$reviewer->id, PhrPatientUserAccess::LEVEL_VIEWER],
        ] as [$userId, $level]) {
            DB::table('phr_patient_user_access')->insert([
                'patient_id' => $patient->id,
                'user_id' => $userId,
                'access_level' => $level,
                'granted_by_user_id' => $owner->id,
                'granted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $documentBytes = 'synthetic document bytes';
        Storage::disk('phr_documents')->put('fixtures/document-active.bin', $documentBytes);
        $documentId = DB::table('phr_documents')->insertGetId([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'uploaded_by_user_id' => $owner->id,
            'title' => 'Synthetic source document',
            'document_type' => 'other',
            'original_filename' => 'fixture-document.bin',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => 'fixtures/document-active.bin',
            'mime_type' => 'application/octet-stream',
            'byte_size' => strlen($documentBytes),
            'file_hash' => hash('sha256', $documentBytes),
            'source' => 'manual_upload',
            'tags' => json_encode(['synthetic'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_documents')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'title' => 'Synthetic deleted metadata',
            'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => null,
            'byte_size' => 0,
            'source' => 'manual_upload',
            'deleted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $uploadId = DB::table('phr_dicom_uploads')->insertGetId([
            'patient_id' => $patient->id,
            'uploaded_by_user_id' => $owner->id,
            'status' => 'processed',
            'original_root_name' => 'synthetic-study',
            'total_files' => 2,
            'stored_files' => 2,
            'total_bytes' => 40,
            'stored_bytes' => 40,
            'r2_prefix' => 'fixtures/dicom/',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $studyId = DB::table('phr_dicom_studies')->insertGetId([
            'patient_id' => $patient->id,
            'upload_id' => $uploadId,
            'study_instance_uid' => 'synthetic-study-uid',
            'description' => 'Synthetic study',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $seriesId = DB::table('phr_dicom_series')->insertGetId([
            'patient_id' => $patient->id,
            'study_id' => $studyId,
            'series_instance_uid' => 'synthetic-series-uid',
            'modality' => 'OT',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $dicomBytes = 'synthetic original dicom bytes';
        Storage::disk('phr_dicom')->put('fixtures/dicom/original.dcm', $dicomBytes);
        $fileId = DB::table('phr_dicom_files')->insertGetId([
            'patient_id' => $patient->id,
            'upload_id' => $uploadId,
            'file_kind' => 'dicom',
            'r2_key' => 'fixtures/dicom/original.dcm',
            'original_relative_path' => 'synthetic/original.dcm',
            'original_path_hash' => hash('sha256', 'synthetic/original.dcm'),
            'original_filename' => 'synthetic-original.dcm',
            'mime_type' => 'application/dicom',
            'file_size_bytes' => strlen($dicomBytes),
            'sha256' => hash('sha256', $dicomBytes),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $derivedBytes = 'synthetic derived cache';
        Storage::disk('phr_dicom')->put('fixtures/dicom/derived.bin', $derivedBytes);
        DB::table('phr_dicom_files')->insert([
            'patient_id' => $patient->id,
            'upload_id' => $uploadId,
            'file_kind' => 'volume',
            'r2_key' => 'fixtures/dicom/derived.bin',
            'original_relative_path' => 'synthetic/derived.bin',
            'original_path_hash' => hash('sha256', 'synthetic/derived.bin'),
            'original_filename' => 'synthetic-derived.bin',
            'mime_type' => 'application/octet-stream',
            'file_size_bytes' => strlen($derivedBytes),
            'sha256' => hash('sha256', $derivedBytes),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_dicom_instances')->insert([
            'patient_id' => $patient->id,
            'study_id' => $studyId,
            'series_id' => $seriesId,
            'upload_id' => $uploadId,
            'file_id' => $fileId,
            'sop_instance_uid' => 'synthetic-instance-uid',
            'instance_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $logId = DB::table('phr_health_logs')->insertGetId([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'created_by_user_id' => $owner->id,
            'name' => 'Synthetic log',
            'kind' => 'symptom',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_health_log_entries')->insert([
            'health_log_id' => $logId,
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'recorded_by_user_id' => $reviewer->id,
            'occurred_at' => $now,
            'title' => 'Synthetic entry',
            'tags' => json_encode(['fixture'], JSON_THROW_ON_ERROR),
            'details' => json_encode(['value' => 'synthetic'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $clinicalRows = [
            'phr_lab_results' => ['test_name' => 'Synthetic test', 'analyte' => 'Synthetic analyte', 'value_numeric' => '1.2500000000'],
            'phr_patient_vitals' => ['vital_name' => 'Synthetic vital', 'vital_value' => '1', 'value_numeric' => '1.0000000000'],
            'phr_office_visits' => ['visit_type' => 'Synthetic visit'],
            'phr_medications' => ['name' => 'Synthetic medication'],
            'phr_conditions' => ['name' => 'Synthetic condition'],
            'phr_procedures' => ['name' => 'Synthetic procedure'],
            'phr_immunizations' => ['vaccine_name' => 'Synthetic immunization', 'administered_at_source' => '2026-01-02 03:04', 'administered_at_precision' => 'minute', 'administered_at_timezone' => 'local', 'dose_amount' => '0.50', 'dose_unit' => 'mL', 'administration_status' => 'given'],
            'phr_allergies' => ['substance' => 'Synthetic substance'],
        ];
        foreach ($clinicalRows as $table => $values) {
            DB::table($table)->insert($values + [
                'patient_id' => $patient->id,
                'user_id' => $owner->id,
                'source_document_id' => $documentId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        DB::table('phr_withdrawal_documents')->insert([
            'patient_id' => $patient->id,
            'document_id' => $documentId,
            'condition_id' => DB::table('phr_conditions')->where('patient_id', $patient->id)->value('id'),
        ]);
        DB::table('phr_portal_messages')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'source_document_id' => null,
            'subject' => 'Synthetic message without source document',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_negative_assertions')->insert([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'source_document_id' => null,
            'assertion_type' => 'synthetic_absence',
            'statement' => 'Synthetic assertion without source document.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $respiratoryEventId = DB::table('phr_respiratory_events')->insertGetId([
            'phr_patient_id' => $patient->id,
            'client_event_uuid' => 'synthetic-event-uuid',
            'event_type' => 'cough',
            'occurred_at' => $now,
            'tz_offset_min' => 0,
            'burst_count' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_sinus_event_feedback')->insert([
            'phr_patient_id' => $patient->id,
            'respiratory_event_id' => $respiratoryEventId,
            'state' => 'corrected',
            'target_class' => 'sneeze',
            'actor_device_id' => 'synthetic-device',
            'feedback_updated_at' => '2026-07-01T09:00:00.123456Z',
            'server_revision' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $goalId = DB::table('phr_goals')->insertGetId([
            'patient_id' => $patient->id,
            'created_by_user_id' => $owner->id,
            'measure' => 'weight',
            'name' => 'Weight',
            'unit' => 'lb',
            'direction' => 'under',
            'target_high' => 160,
            'set_on' => '2026-01-05',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_goal_plan_items')->insert([
            'patient_id' => $patient->id,
            'goal_id' => $goalId,
            'position' => 0,
            'body' => 'Synthetic plan line',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_sinus_settings')->insert([
            'phr_patient_id' => $patient->id,
            'settings' => json_encode(['sensitivity' => 0.5], JSON_THROW_ON_ERROR),
            'settings_updated_at' => $now,
            'received_at' => $now,
            'updated_by_device' => 'synthetic-device',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_sinus_enrollments')->insert([
            'phr_patient_id' => $patient->id,
            'client_enrollment_uuid' => hex2bin('00112233445566778899aabbccddeeff'),
            'class' => 'cough',
            'is_negative' => false,
            'negative_scoped' => false,
            'embedding' => pack('g*', 0.25, 0.5),
            'embedding_dim' => 2,
            'captured_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $sourceId = DB::table('phr_ehi_sources')->insertGetId([
            'patient_id' => $patient->id,
            'created_by_user_id' => $owner->id,
            'label' => 'Synthetic source',
            'source_patient_key' => '000123',
            'dictionary_fingerprint' => str_repeat('d', 64),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $packageId = DB::table('phr_ehi_packages')->insertGetId([
            'patient_id' => $patient->id,
            'source_id' => $sourceId,
            'created_by_user_id' => $owner->id,
            'bound_by_user_id' => $reviewer->id,
            'manifest_digest' => str_repeat('e', 64),
            'intake_kind' => 'zip',
            'original_archive_sha256' => str_repeat('f', 64),
            'original_archive_bytes' => 512,
            'member_count' => 1,
            'total_bytes' => 64,
            'detected_source_patient_key' => '000123',
            'preservation_status' => 'preserved',
            'accounting_status' => 'accounted',
            'binding_status' => 'bound',
            'bound_at' => $now,
            // Operational: excluded from the archive and null after restore.
            'lease_token' => '00000000-0000-4000-8000-0000000000aa',
            'lease_expires_at' => $now,
            'checkpoint_json' => json_encode(['step' => 'synthetic'], JSON_THROW_ON_ERROR),
            'preview_generation_started' => 2,
            'preview_generation_completed' => 2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ehiBytes = "PAT_ID\tSYNTHETIC_COLUMN\n000123\tvalue\n";
        $ehiDigest = hash('sha256', $ehiBytes);
        $ehiKey = PhrStorageKey::ehiBlob((int) $patient->id, $ehiDigest);
        Storage::disk('phr_documents')->put($ehiKey, $ehiBytes);
        $blobId = DB::table('phr_ehi_blobs')->insertGetId([
            'patient_id' => $patient->id,
            'sha256' => $ehiDigest,
            'byte_size' => strlen($ehiBytes),
            'storage_disk' => 'phr_documents',
            'storage_path' => $ehiKey,
            'verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $memberId = DB::table('phr_ehi_package_members')->insertGetId([
            'patient_id' => $patient->id,
            'package_id' => $packageId,
            'blob_id' => $blobId,
            'path' => 'SYNTHETIC_TABLE.tsv',
            'path_sha256' => hash('sha256', 'SYNTHETIC_TABLE.tsv'),
            'original_path' => 'export/SYNTHETIC_TABLE.tsv',
            'byte_size' => strlen($ehiBytes),
            'sha256' => $ehiDigest,
            'kind' => 'table',
            'table_name' => 'SYNTHETIC_TABLE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach ([['SYNTHETIC_TABLE', $memberId, 'parsed'], ['SYNTHETIC_ABSENT', null, 'missing']] as [$tableName, $accountMemberId, $state]) {
            DB::table('phr_ehi_table_accounts')->insert([
                'patient_id' => $patient->id,
                'package_id' => $packageId,
                'member_id' => $accountMemberId,
                'table_name' => $tableName,
                'state' => $state,
                'header_columns_json' => json_encode(['PAT_ID', 'SYNTHETIC_COLUMN'], JSON_THROW_ON_ERROR),
                'source_row_count' => $accountMemberId === null ? 0 : 1,
                'disposition_counts_json' => json_encode(['retained_unmapped' => 1], JSON_THROW_ON_ERROR),
                'parser_version' => 'synthetic-1',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        foreach ([$memberId, null] as $findingMemberId) {
            DB::table('phr_ehi_findings')->insert([
                'patient_id' => $patient->id,
                'package_id' => $packageId,
                'member_id' => $findingMemberId,
                'code' => 'synthetic_finding',
                'severity' => 'info',
                'line_number' => $findingMemberId === null ? null : 2,
                'column_name' => $findingMemberId === null ? null : 'SYNTHETIC_COLUMN',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // EHI evidence, proposals, and review history (#213 M2).
        $entityId = DB::table('phr_ehi_entities')->insertGetId([
            'patient_id' => $patient->id,
            'source_id' => $sourceId,
            'table_name' => 'SYNTHETIC_TABLE',
            'key_digest' => str_repeat('1', 64),
            'key_json' => json_encode(['PAT_ID' => '000123'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $revisionId = DB::table('phr_ehi_revisions')->insertGetId([
            'patient_id' => $patient->id,
            'entity_id' => $entityId,
            'first_package_id' => $packageId,
            'content_digest' => str_repeat('2', 64),
            'values_json' => json_encode(['PAT_ID' => '000123', 'SYNTHETIC_COLUMN' => 'value'], JSON_THROW_ON_ERROR),
            'dictionary_fingerprint' => str_repeat('d', 64),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_ehi_occurrences')->insert([
            'patient_id' => $patient->id,
            'package_id' => $packageId,
            'member_id' => $memberId,
            'revision_id' => $revisionId,
            'line_number' => 2,
            'byte_offset' => 24,
            'disposition' => 'projected',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $immunizationId = (int) DB::table('phr_immunizations')->where('patient_id', $patient->id)->value('id');
        $proposalId = DB::table('phr_ehi_proposals')->insertGetId([
            'patient_id' => $patient->id,
            'package_id' => $packageId,
            'mapping' => 'synthetic',
            'mapping_version' => 'synthetic-1',
            'subject_key' => str_repeat('1', 64),
            'revision_digest' => str_repeat('3', 64),
            'kind' => 'create',
            'proposed_json' => json_encode(['vaccine_name' => 'Synthetic immunization'], JSON_THROW_ON_ERROR),
            'status' => 'accepted',
            'preview_digest' => str_repeat('4', 64),
            'preview_generation' => 2,
            'decided_by_user_id' => $reviewer->id,
            'decided_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_ehi_proposal_revisions')->insert([
            'patient_id' => $patient->id,
            'proposal_id' => $proposalId,
            'revision_id' => $revisionId,
            'position' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('phr_ehi_proposal_decisions')->insert([
            'patient_id' => $patient->id,
            'proposal_id' => $proposalId,
            'actor_user_id' => $reviewer->id,
            'decision' => 'accept',
            'previous_status' => 'pending',
            'mapping_version' => 'synthetic-1',
            'revision_digest' => str_repeat('3', 64),
            'linked_immunization_id' => $immunizationId,
            'linked_document_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach ([['immunization_id' => $immunizationId, 'document_id' => null, 'link_kind' => 'projected'], ['immunization_id' => null, 'document_id' => $documentId, 'link_kind' => 'bridged']] as $target) {
            DB::table('phr_ehi_record_links')->insert([
                ...$target,
                'patient_id' => $patient->id,
                'revision_id' => $revisionId,
                'proposal_id' => $target['document_id'] === null ? $proposalId : null,
                'mapping_version' => 'synthetic-1',
                'created_by_user_id' => $owner->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $patient;
    }

    /**
     * Rows that span several pages at a page size of two, with relationships that
     * reach rows on earlier pages and in earlier tables.
     */
    private function seedExtraPagedRows(PhrPatient $patient, User $owner): void
    {
        $now = '2026-01-02 03:04:05';
        $documentId = DB::table('phr_documents')->where('patient_id', $patient->id)->min('id');
        foreach (range(1, 4) as $n) {
            DB::table('phr_lab_results')->insert([
                'patient_id' => $patient->id,
                'user_id' => $owner->id,
                'source_document_id' => $n % 2 === 0 ? $documentId : null,
                'test_name' => 'Synthetic paged test '.$n,
                'analyte' => 'Synthetic analyte',
                'value_numeric' => $n.'.0000000000',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $sourceId = DB::table('phr_ehi_sources')->where('patient_id', $patient->id)->value('id');
        $packageId = DB::table('phr_ehi_packages')->where('patient_id', $patient->id)->value('id');
        $memberId = DB::table('phr_ehi_occurrences')->where('patient_id', $patient->id)->value('member_id');
        foreach (range(1, 4) as $n) {
            $entityId = DB::table('phr_ehi_entities')->insertGetId([
                'patient_id' => $patient->id,
                'source_id' => $sourceId,
                'table_name' => 'SYNTHETIC_TABLE',
                'key_digest' => str_repeat((string) ($n + 4), 64),
                'key_json' => json_encode(['PAT_ID' => '00012'.$n], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $revisionId = DB::table('phr_ehi_revisions')->insertGetId([
                'patient_id' => $patient->id,
                'entity_id' => $entityId,
                'first_package_id' => $packageId,
                'content_digest' => str_repeat((string) ($n + 4), 64),
                'values_json' => json_encode(['PAT_ID' => '00012'.$n], JSON_THROW_ON_ERROR),
                'dictionary_fingerprint' => str_repeat('d', 64),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('phr_ehi_occurrences')->insert([
                'patient_id' => $patient->id,
                'package_id' => $packageId,
                'member_id' => $memberId,
                'revision_id' => $revisionId,
                'line_number' => $n + 2,
                'byte_offset' => 24 * ($n + 1),
                'disposition' => 'projected',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function newBackup(PhrPatient $patient, User $owner): PhrNativeBackup
    {
        return app(PhrNativeBackupService::class)->createQueuedBackup($patient, (int) $owner->id);
    }

    private function readyBackup(PhrPatient $patient, User $owner, string $path): PhrNativeBackup
    {
        return PhrNativeBackup::query()->create([
            'patient_id' => $patient->id,
            'requested_by_user_id' => $owner->id,
            'status' => PhrNativeBackup::STATUS_READY,
            'schema_version' => PhrNativeBackupCatalog::SCHEMA_VERSION,
            'storage_disk' => 'phr_exports',
            'storage_path' => $path,
            'generated_at' => now(),
            'expires_at' => now()->addHour(),
        ]);
    }

    private function generate(PhrPatient $patient, User $owner): PhrNativeBackup
    {
        return app(PhrNativeBackupService::class)->generate($this->newBackup($patient, $owner));
    }

    private function deletePatient(User $owner, PhrPatient $patient): TestResponse
    {
        $preview = $this->actingAs($owner)
            ->getJson("/api/phr/data-hub/patients/{$patient->id}/deletion-preview");

        return $this->actingAs($owner)->deleteJson("/api/phr/patients/{$patient->id}", [
            'confirmation' => 'DELETE',
            'preview_digest' => (string) $preview->json('deletion_preview.preview_digest'),
        ]);
    }

    /** @return array<string, mixed> */
    private function manifest(PhrNativeBackup $backup): array
    {
        $path = Storage::disk('phr_exports')->path((string) $backup->storage_path);
        $manifest = json_decode($this->archiveEntry($path, 'manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);

        return $manifest;
    }

    private function archiveEntry(string $archivePath, string $entry): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archivePath));
        try {
            $contents = $zip->getFromName($entry);
            $this->assertIsString($contents);

            return $contents;
        } finally {
            $zip->close();
        }
    }

    /** @param array<string, mixed> $manifest */
    private function artifactKinds(array $manifest): array
    {
        $kinds = array_column($manifest['artifacts'], 'kind');
        sort($kinds);

        return $kinds;
    }
}

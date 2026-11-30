<?php

namespace Tests\Feature\PHR;

use App\Models\PhrDocument;
use App\Models\PhrPatient;
use App\Services\PHR\NativeBackup\NativeBackupException;
use App\Services\PHR\NativeBackup\NativeResourceBudget;
use App\Services\PHR\NativeBackup\NativeRestoreException;
use App\Services\PHR\NativeBackup\PhrNativeArchiveBuilder;
use App\Services\PHR\NativeBackup\PhrNativeRecordCodec;
use App\Services\PHR\NativeBackup\PhrNativeRestoreArchive;
use App\Services\PHR\NativeBackup\PhrNativeRestoreArchiveReader;
use App\Services\PHR\NativeBackup\PhrNativeRestorePlanner;
use App\Services\PHR\NativeBackup\PhrNativeSnapshotService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Database\QuotedSql;
use Tests\TestCase;
use ZipArchive;

class PhrNativeResourceLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('phr_documents');
    }

    public function test_writer_and_reader_share_exact_count_and_stream_byte_boundaries(): void
    {
        $patient = $this->patient();
        $this->document($patient);
        $built = app(PhrNativeArchiveBuilder::class)->build($patient);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($built->path));
        $streamBytes = 0;
        foreach ($built->manifest['tables'] as $entry) {
            $streamBytes += $zip->statName($entry['path'])['size'];
        }
        $zip->close();
        $count = array_sum($built->counts);
        config(['phr.native_max_records' => $count, 'phr.native_max_record_stream_bytes' => $streamBytes]);
        $exact = app(PhrNativeArchiveBuilder::class)->build($patient);
        $archive = app(PhrNativeRestoreArchiveReader::class)->openLocal($exact->path);
        self::assertSame($count, array_sum(array_column($archive->manifest['tables'], 'count')));
        unset($archive);
        config(['phr.native_max_records' => $count - 1]);
        $this->assertBackupRefused($patient, 'record_count_limit');
        $this->assertReaderRefused($built->path, 'record_count_limit');
        config(['phr.native_max_records' => $count, 'phr.native_max_record_stream_bytes' => $streamBytes - 1]);
        $this->assertBackupRefused($patient, 'record_stream_size_limit');
        $this->assertReaderRefused($built->path, 'record_stream_size_limit');
        @unlink($built->path);
    }

    public function test_a_forged_manifest_count_cannot_bypass_actual_record_limits(): void
    {
        $patient = $this->patient();
        $this->document($patient);
        $built = app(PhrNativeArchiveBuilder::class)->build($patient);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($built->path));
        $manifest = $built->manifest;
        $manifest['tables']['phr_documents']['count'] = 0;
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();
        config(['phr.native_max_records' => array_sum($built->counts) - 1]);
        $this->assertReaderRefused($built->path, 'record_count_limit');
        @unlink($built->path);
    }

    public function test_record_limit_charges_the_actual_canonical_line_including_newline(): void
    {
        $patient = $this->patient();
        $this->document($patient, str_repeat('synthetic ', 300));
        $built = app(PhrNativeArchiveBuilder::class)->build($patient);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($built->path));
        $max = 0;
        foreach ($built->manifest['tables'] as $entry) {
            foreach (explode("\n", rtrim((string) $zip->getFromName($entry['path']), "\n")) as $line) {
                $max = max($max, strlen($line) + 1);
            }
        }
        $zip->close();
        config(['phr.native_restore_max_record_bytes' => $max]);
        $exact = app(PhrNativeArchiveBuilder::class)->build($patient);
        $archive = app(PhrNativeRestoreArchiveReader::class)->openLocal($exact->path);
        unset($archive);
        config(['phr.native_restore_max_record_bytes' => $max - 1]);
        $this->assertBackupRefused($patient, 'record_size_limit');
        $this->assertReaderRefused($built->path, 'record_size_limit');
        @unlink($built->path);
    }

    public function test_payload_pages_are_limited_by_bytes_before_hydration(): void
    {
        $patient = $this->patient();
        for ($i = 0; $i < 4; $i++) {
            $this->document($patient, str_repeat('x', 2000));
        }
        config(['phr.native_page_bytes' => 3000, 'phr.native_backup_chunk_size' => 500]);
        $pages = [];
        $snapshot = app(PhrNativeSnapshotService::class);
        $snapshot->snapshot($patient->id, false, function () use ($snapshot, $patient, &$pages): void {
            foreach ($snapshot->chunks($patient->id, 'phr_documents') as $rows) {
                $pages[] = count($rows);
            }
        });
        self::assertSame([1, 1, 1, 1], $pages);
    }

    public function test_restore_current_rows_are_byte_bounded_and_oversized_rows_are_refused_before_hydration(): void
    {
        $patient = $this->patient();
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $ids[] = $this->document($patient, str_repeat('x', 2000))->id;
        }
        config(['phr.native_page_bytes' => 3000]);
        $snapshot = app(PhrNativeSnapshotService::class);
        $sizes = [];
        foreach ($snapshot->rowsByIds($patient->id, 'phr_documents', $ids, true) as $page) {
            $sizes[] = count($page);
        }
        self::assertSame([1, 1, 1, 1], $sizes);
        DB::table('phr_documents')->where('id', $ids[0])->update(['extracted_text' => str_repeat('x', 4000)]);
        config(['phr.native_restore_max_record_bytes' => 3000]);
        $hydrated = false;
        DB::listen(static function (QueryExecuted $event) use (&$hydrated): void {
            if (str_starts_with(QuotedSql::of($event->sql), 'select * from "phr_documents"')) {
                $hydrated = true;
            }
        });
        try {
            iterator_to_array($snapshot->rowsByIds($patient->id, 'phr_documents', $ids, true));
            self::fail('An oversized current row must be refused.');
        } catch (NativeRestoreException $exception) {
            self::assertSame('record_size_limit', $exception->failureCategory);
        }
        self::assertFalse($hydrated);
    }

    public function test_archive_pages_keep_record_order_and_conservatively_bound_unsorted_json(): void
    {
        $record = ['nativeId' => 'synthetic-page', 'contentHash' => str_repeat('a', 64),
            'attributes' => ['text' => 'Synthetic é / path', 'nested' => [1 => ['list' => ['é', '/']], 0 => ['tail' => true]]],
            'relationships' => []];
        $records = [$record, $record, $record];
        $canonical = strlen(PhrNativeRecordCodec::canonicalJson($record));
        $unsorted = strlen(json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        self::assertGreaterThan($canonical, $unsorted, 'Sorting this numeric map changes its object representation into a shorter list.');
        config(['phr.native_page_bytes' => 2 * $canonical, 'phr.native_backup_chunk_size' => 500]);
        $archive = $this->pageArchive($records, 4096);
        $pages = iterator_to_array($archive->recordPages('synthetic_rows'), false);
        self::assertSame([1, 1, 1], array_map('count', $pages));
        self::assertSame($records, array_merge(...$pages), 'Sizing must not sort or otherwise mutate payload order or content.');
        foreach ($pages as $page) {
            $rawBytes = array_sum(array_map(static fn (array $row): int => strlen(json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $page));
            self::assertLessThanOrEqual(2 * $canonical, $rawBytes);
            self::assertLessThanOrEqual($rawBytes, array_sum(array_map(static fn (array $row): int => strlen(PhrNativeRecordCodec::canonicalJson($row)), $page)));
        }
    }

    public function test_archive_page_budget_keeps_single_admitted_large_records_and_the_record_cap(): void
    {
        $record = ['attributes' => ['text' => str_repeat('Synthetic é / ', 40)], 'relationships' => []];
        config(['phr.native_page_bytes' => 100, 'phr.native_backup_chunk_size' => 500]);
        $archive = $this->pageArchive([$record, $record], 4096);
        self::assertSame([[$record], [$record]], iterator_to_array($archive->recordPages('synthetic_rows'), false));
        $tooSmall = $this->pageArchive([$record], 32);
        try {
            iterator_to_array($tooSmall->recordPages('synthetic_rows'), false);
            self::fail('Paging must not bypass the admitted individual-record cap.');
        } catch (NativeRestoreException $exception) {
            self::assertSame('record_size_limit', $exception->failureCategory);
        }
    }

    /**
     * Exercise the archive container's paging independently of catalog admission;
     * reader count/size/content validation is covered by the admission tests.
     *
     * @param  list<array<string, mixed>>  $records
     */
    private function pageArchive(array $records, int $recordCap): PhrNativeRestoreArchive
    {
        $path = tempnam(sys_get_temp_dir(), 'phr-resource-page-test-');
        self::assertIsString($path);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
        $lines = array_map(static fn (array $record): string => json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n", $records);
        self::assertTrue($zip->addFromString('records/synthetic.ndjson', implode('', $lines)));
        self::assertTrue($zip->close());
        $size = filesize($path);
        self::assertIsInt($size);

        return new PhrNativeRestoreArchive($path, ['tables' => ['synthetic_rows' => ['path' => 'records/synthetic.ndjson']]], $size, hash_file('sha256', $path), $recordCap);
    }

    public function test_artifact_metadata_and_manifest_limits_are_explicit_resource_refusals(): void
    {
        $patient = $this->patient();
        foreach (['one', 'two'] as $name) {
            $doc = $this->document($patient);
            Storage::disk('phr_documents')->put($name, 'synthetic');
            $doc->forceFill(['storage_path' => $name, 'byte_size' => 9, 'file_hash' => hash('sha256', 'synthetic')])->save();
        }
        $built = app(PhrNativeArchiveBuilder::class)->build($patient);
        config(['phr.native_max_artifacts' => 1]);
        $this->assertBackupRefused($patient, 'artifact_metadata_limit');
        $this->assertReaderRefused($built->path, 'artifact_metadata_limit');
        config(['phr.native_max_artifacts' => 2000]);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($built->path));
        $manifest = $built->manifest;
        $manifest['synthetic_padding'] = str_repeat('x', NativeResourceBudget::MANIFEST_BYTES);
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();
        $this->assertReaderRefused($built->path, 'manifest_size_limit');
        @unlink($built->path);
    }

    public function test_completed_zip_size_is_enforced_independently_of_expanded_bytes(): void
    {
        $this->freezeTime();
        $patient = $this->patient();
        $built = app(PhrNativeArchiveBuilder::class)->build($patient);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($built->path));
        $expanded = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $expanded += $zip->statIndex($index)['size'];
        }
        $zip->close();
        // ZIP headers must outweigh what deflating the manifest saves. For this
        // empty fixture that margin is only tens of bytes, and every excluded
        // catalog table's reason text, compressed in the manifest, erodes it.
        // Adding documents does not widen it: their records compress too.
        self::assertGreaterThan($expanded, $built->fileSize, 'the completed ZIP must be larger than its expanded contents for this case to exist');

        // Reader admits an exact-size ZIP, then refuses the same bytes one over.
        config(['phr.native_backup_max_uncompressed_bytes' => $built->fileSize]);
        $copy = tempnam(sys_get_temp_dir(), 'phr-resource-test-');
        copy($built->path, $copy);
        $archive = app(PhrNativeRestoreArchiveReader::class)->openLocal($copy);
        unset($archive);
        config(['phr.native_backup_max_uncompressed_bytes' => $built->fileSize - 1]);
        $this->assertReaderRefused($built->path, 'size_limit');

        // A limit between the two: the expanded contents fit, but the writer must
        // still refuse the larger completed ZIP. Recording this limit in the
        // manifest in place of the much longer default only shrinks both sizes.
        config(['phr.native_backup_max_uncompressed_bytes' => intdiv($expanded + $built->fileSize, 2)]);
        $this->assertBackupRefused($patient, 'size_limit');
        @unlink($built->path);
    }

    public function test_manifest_boundary_is_strict_for_both_budgets_and_the_reader(): void
    {
        foreach ([false, true] as $restoring) {
            $budget = new NativeResourceBudget($restoring);
            $budget->manifest(NativeResourceBudget::MANIFEST_BYTES - 1);
            try {
                $budget->manifest(NativeResourceBudget::MANIFEST_BYTES);
                self::fail('The manifest limit is exclusive.');
            } catch (NativeBackupException|NativeRestoreException $exception) {
                self::assertSame('manifest_size_limit', $exception->failureCategory);
                self::assertSame($restoring, $exception instanceof NativeRestoreException);
            }
        }

        $built = app(PhrNativeArchiveBuilder::class)->build($this->patient());
        $manifest = $built->manifest;
        $manifest['synthetic_padding'] = '';
        $baseBytes = strlen(json_encode($manifest, JSON_THROW_ON_ERROR));
        foreach ([NativeResourceBudget::MANIFEST_BYTES - 1, NativeResourceBudget::MANIFEST_BYTES] as $bytes) {
            $manifest['synthetic_padding'] = str_repeat('x', $bytes - $baseBytes);
            $json = json_encode($manifest, JSON_THROW_ON_ERROR);
            self::assertSame($bytes, strlen($json));
            $zip = new ZipArchive;
            self::assertTrue($zip->open($built->path));
            $zip->addFromString('manifest.json', $json);
            $zip->close();
            if ($bytes === NativeResourceBudget::MANIFEST_BYTES) {
                $this->assertReaderRefused($built->path, 'manifest_size_limit');
            } else {
                $copy = tempnam(sys_get_temp_dir(), 'phr-resource-test-');
                copy($built->path, $copy);
                $archive = app(PhrNativeRestoreArchiveReader::class)->openLocal($copy);
                unset($archive);
            }
        }
        @unlink($built->path);
    }

    public function test_planning_a_small_archive_never_fetches_unrelated_target_identity_rows(): void
    {
        $patient = $this->patient();
        $this->document($patient);
        $built = app(PhrNativeArchiveBuilder::class)->build($patient);
        for ($i = 1; $i <= 600; $i++) {
            DB::table('phr_native_record_identities')->insert(['patient_id' => $patient->id, 'record_table' => 'phr_lab_results', 'record_id' => $i, 'native_id' => (string) Str::uuid()]);
        }
        $requested = [];
        foreach ($built->manifest['tables'] as $table => $entry) {
            $requested[$table] = DB::table('phr_native_record_identities')->where('patient_id', $patient->id)->where('record_table', $table)->pluck('native_id')->all();
        }
        $requestedIds = [];
        foreach ($requested as $table => $nativeIds) {
            $requestedIds[$table] = DB::table('phr_native_record_identities')->where('patient_id', $patient->id)->where('record_table', $table)->whereIn('native_id', $nativeIds)->pluck('record_id')->all();
        }
        $requestedIds['users'] = [$patient->owner_user_id];
        $unbounded = [];
        $pageReads = [];
        $inverseReads = [];
        DB::listen(static function (QueryExecuted $event) use (&$unbounded, &$pageReads, &$inverseReads): void {
            if (str_starts_with(QuotedSql::of($event->sql), 'select') && str_contains(QuotedSql::of($event->sql), 'from "phr_native_record_identities"')
                && ! str_contains(QuotedSql::of($event->sql), '"native_id" = ?') && ! str_contains(QuotedSql::of($event->sql), '"record_id" = ?')) {
                if (str_contains(QuotedSql::of($event->sql), '"native_id" in (') && str_contains(QuotedSql::of($event->sql), '"patient_id" = ?') && str_contains(QuotedSql::of($event->sql), '"record_table" = ?')) {
                    $pageReads[] = $event->bindings;
                } elseif (str_contains(QuotedSql::of($event->sql), '"record_id" in (') && str_contains(QuotedSql::of($event->sql), '"patient_id" = ?') && str_contains(QuotedSql::of($event->sql), '"record_table" = ?')) {
                    $inverseReads[] = $event->bindings;
                } else {
                    $unbounded[] = QuotedSql::of($event->sql);
                }
            }
        });
        $archive = app(PhrNativeRestoreArchiveReader::class)->openLocal($built->path);
        $plan = app(PhrNativeRestorePlanner::class)->plan($archive, $patient->owner_user_id, false);
        self::assertSame([], $plan->blockers);
        self::assertSame([], $unbounded);
        self::assertNotEmpty($pageReads);
        foreach ($pageReads as $bindings) {
            self::assertSame($patient->id, $bindings[0]);
            $nativeIds = array_slice($bindings, 2);
            self::assertLessThanOrEqual(PhrNativeSnapshotService::chunkSize(), count($nativeIds));
            self::assertSame([], array_values(array_diff($nativeIds, $requested[$bindings[1]] ?? [])), 'Only identities requested by this archive page may be loaded.');
            self::assertNotSame('phr_lab_results', $bindings[1], 'Unrelated target history must never be read.');
        }
        foreach ($inverseReads as $bindings) {
            self::assertSame($patient->id, $bindings[0]);
            self::assertLessThanOrEqual(500, count($bindings) - 2);
            self::assertSame([], array_values(array_diff(array_slice($bindings, 2), $requestedIds[$bindings[1]] ?? [])));
            self::assertNotSame('phr_lab_results', $bindings[1]);
        }
        self::assertSame(1, $plan->tables['phr_documents']['skip']);
    }

    private function patient(): PhrPatient
    {
        return PhrPatient::create(['owner_user_id' => $this->createUser()->id, 'display_name' => 'Synthetic Resource Fixture', 'relationship' => 'self']);
    }

    private function document(PhrPatient $patient, string $text = 'synthetic'): PhrDocument
    {
        return PhrDocument::create(['patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'title' => 'Synthetic Resource Document', 'document_type' => 'other', 'source' => 'manual_upload', 'extracted_text' => $text, 'byte_size' => 0]);
    }

    private function assertBackupRefused(PhrPatient $patient, string $reason): void
    {
        try {
            $built = app(PhrNativeArchiveBuilder::class)->build($patient);
            @unlink($built->path);
            self::fail('Backup must be refused.');
        } catch (NativeBackupException $exception) {
            self::assertSame($reason, $exception->failureCategory);
        }
    }

    private function assertReaderRefused(string $path, string $reason): void
    {
        $copy = tempnam(sys_get_temp_dir(), 'phr-resource-test-');
        copy($path, $copy);
        try {
            app(PhrNativeRestoreArchiveReader::class)->openLocal($copy);
            self::fail('Restore must be refused.');
        } catch (NativeRestoreException $exception) {
            self::assertSame($reason, $exception->failureCategory);
        } finally {
            @unlink($copy);
        }
    }
}

<?php

namespace Tests\Feature\PHR;

use App\Models\PhrDocument;
use App\Models\PhrNativeBackup;
use App\Models\PhrNativeRestoreAttempt;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Services\PHR\NativeBackup\PhrNativeBackupCatalog;
use App\Services\PHR\NativeBackup\PhrNativeBackupService;
use App\Services\PHR\NativeBackup\PhrNativeRestoreService;
use App\Services\PHR\Records\PhrDeletedRecordPurger;
use App\Support\PHR\PhrDeletedRecordRetention;
use App\Support\PHR\PhrReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;
use Throwable;

/**
 * Randomized sequences of edits, deletes, restores from the trash, document links, time,
 * deleted-record purges and native backups on one synthetic patient (#489), each followed
 * by a restore of every backup it took.
 *
 * Every restore runs against the state at the end of the sequence, inside a savepoint that
 * is rolled back afterwards (and with the files it wrote removed), so each backup is judged
 * on its own against the same end state rather than against what an earlier restore left.
 * The end state is settled by a last purge first: a completed restore runs the purge for
 * the patient, and the end state should not move under the comparison because of that.
 *
 * The model is observational rather than a second copy of the planner's rules. Every catalog
 * row of the patient is fingerprinted after each step, and each row a person's step changed
 * (an HTTP edit, delete, restore or link, with whatever the app did around it) has its
 * person version bumped; what a purge or a backup changes is not. A restore of a backup is
 * then expected to be refused with `record_conflict` exactly when a row in the backup still
 * exists and a person changed it since the backup, and per table on exactly those rows,
 * with only `artifact_conflict` beside it, for a conflicting document's file. A row a person
 * repointed to a record no backup has seen (an addendum link to a newer document) is such a
 * conflict too, reported as nothing else (#496). Otherwise it must apply cleanly, recreate
 * nothing (every row gone since the backup went with a purge, and is counted as purged),
 * leave the end state as it was, and bring back no purged record.
 *
 * After each purge: every record that stood before it still stands, every row the ledger
 * gained was deleted before the cutoff, every row it changed and kept moved (or, for an
 * addendum link, its document moved, and for a standing fill's evidence row, the fill)
 * with the move on record in phr_purge_touches, and no
 * row of the patient names a row that is gone (a link is kept, or cleared with the record it
 * named, never left dangling).
 *
 * Reproducible: a failure prints the seed and the operations run. PHR_FUZZ_SEED=<n> runs
 * that seed alone. Every value is synthetic.
 */
final class PhrBackupPurgeRestoreSequenceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Among them 1, 4 and 6 purge a document records were read from (#489), 8 and 13 one an
     * addendum names, 16 one a fill's claim-line evidence names, and 73, 109 and 126 repoint
     * an addendum link after a backup to a document no later backup saw (#496).
     *
     * @var list<int>
     */
    private const array SEEDS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 16, 73, 109, 126];

    private const int OPERATIONS = 32;

    private const int MAX_BACKUPS = 4;

    /** The record types the sequence writes, by the table their rows live in. */
    private const array TYPES = [
        'conditions' => 'phr_conditions',
        'medications' => 'phr_medications',
        'medication-fills' => 'phr_medication_fills',
        'eobs' => 'phr_eobs',
        'documents' => 'phr_documents',
    ];

    /** The column each type's synthetic label is kept in; no step edits it. */
    private const array LABELS = [
        'phr_conditions' => 'name',
        'phr_medications' => 'name',
        'phr_medication_fills' => 'rx_number',
        'phr_eobs' => 'external_id',
        'phr_documents' => 'title',
    ];

    private User $owner;

    private PhrPatient $patient;

    private Randomizer $random;

    private int $sequence = 0;

    /** @var list<string> */
    private array $log = [];

    /** @var array<string, string> row key => hash, as of the last step */
    private array $fingerprint = [];

    /** @var array<string, int> row key => how many times a person's step changed it */
    private array $personVersions = [];

    /** @var array<string, array<int, string>> table => id => label, of every record the sequence created */
    private array $labels = [];

    /** @var list<array{step: int, archive: string, fingerprint: array<string, string>, versions: array<string, int>}> */
    private array $backups = [];

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        $only = getenv('PHR_FUZZ_SEED');
        $seeds = is_string($only) && preg_match('/\A\d+\z/', $only) === 1 ? [(int) $only] : self::SEEDS;
        foreach ($seeds as $seed) {
            yield "seed {$seed}" => [$seed];
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PhrDocument::STORAGE_DISK);
        Storage::fake('phr_dicom');
        Storage::fake('phr_exports');
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-03-02 09:00:00'));
        config(['phr.deleted_record_retention_days' => 30]);
        $this->owner = $this->createUser();
        $this->patient = PhrPatient::query()->create(['owner_user_id' => $this->owner->id, 'display_name' => 'Synthetic Sequence Patient', 'relationship' => 'self', 'birth_date' => '2000-01-01', 'sex_at_birth' => 'unknown']);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $this->owner->id, 'granted_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->backups as $backup) {
            @unlink($backup['archive']);
        }
        parent::tearDown();
    }

    #[DataProvider('seeds')]
    public function test_a_random_sequence_restores_each_backup_as_modelled(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        try {
            $this->runSequence();
        } catch (Throwable $failure) {
            $this->fail(sprintf(
                "Seed %d (rerun alone with PHR_FUZZ_SEED=%d).\nOperations:\n  %s\n\n%s: %s\nat %s:%d",
                $seed, $seed, implode("\n  ", $this->log), $failure::class, $failure->getMessage(), $failure->getFile(), $failure->getLine(),
            ));
        }
    }

    private function runSequence(): void
    {
        $this->fingerprint = $this->fingerprint();
        // Something to work on from the start: two documents, so they can be linked, then
        // one record of each other type, which may be read from them.
        foreach (['documents', ...array_keys(self::TYPES)] as $type) {
            $this->step("create {$type}", fn (): string => $this->createRecord($type));
        }
        for ($i = 0; $i < self::OPERATIONS; $i++) {
            // The last quarter is quiet: only time, purges and backups, so the backups taken
            // there are followed by purges alone and should restore cleanly.
            $quiet = $i >= (int) (self::OPERATIONS * 0.75);
            $this->operation($quiet);
        }
        if ($this->backups === []) {
            // Every sequence restores something.
            $this->backup();
        }
        $this->purge('final purge');

        foreach ($this->backups as $index => $backup) {
            $this->restoreAndCheck($index, $backup);
        }
    }

    private function operation(bool $quiet): void
    {
        $weights = $quiet
            ? ['time' => 3, 'purge' => 3, 'backup' => 2]
            : ['create' => 3, 'edit' => 3, 'delete' => 3, 'restore' => 2, 'link' => 4, 'time' => 3, 'purge' => 2, 'backup' => 2];
        if (count($this->backups) >= self::MAX_BACKUPS) {
            unset($weights['backup']);
        }
        $pick = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $operation => $weight) {
            $pick -= $weight;
            if ($pick <= 0) {
                break;
            }
        }
        // Documents twice as often: their purge is the one that moves other records.
        $type = $this->pick([...array_keys(self::TYPES), 'documents']);

        match ($operation) {
            'create' => $this->step("create {$type}", fn (): string => $this->createRecord($type)),
            'edit' => $this->step("edit {$type}", fn (): string => $this->editRecord($type)),
            'delete' => $this->step("delete {$type}", fn (): string => $this->deleteRecord($type)),
            'restore' => $this->step("restore {$type} from the trash", fn (): string => $this->restoreFromTrash($type)),
            'link' => $this->step('link documents', fn (): string => $this->link()),
            'time' => $this->advance(),
            'purge' => $this->purge('purge'),
            'backup' => $this->backup(),
        };
    }

    /**
     * A person's step: every row it changed, created or removed has its person version bumped.
     *
     * @param  callable(): string  $action  says what it did
     */
    private function step(string $name, callable $action): void
    {
        $what = $action();
        $after = $this->fingerprint();
        $changed = [];
        foreach ($after + $this->fingerprint as $key => $unused) {
            if (($after[$key] ?? null) !== ($this->fingerprint[$key] ?? null)) {
                $this->personVersions[$key] = ($this->personVersions[$key] ?? 0) + 1;
                $changed[] = $key;
            }
        }
        $this->fingerprint = $after;
        $this->log[] = sprintf('%s: %s%s', $name, $what, $changed === [] ? '' : ' (changed '.implode(', ', $changed).')');
        // Every step takes at least a second, so a person's write always moves updated_at.
        $this->travel(1)->seconds();
    }

    private function createRecord(string $type): string
    {
        $n = ++$this->sequence;
        $label = "Synthetic {$type} {$n}";
        $base = ['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'created_at' => now(), 'updated_at' => now(), 'review_status' => PhrReviewStatus::CONFIRMED];
        // A record read from a document, as an import writes it: any document of the patient.
        $source = $type !== 'documents' && $this->random->getInt(0, 2) > 0 ? $this->anyId('phr_documents') : null;
        $row = match ($type) {
            'conditions' => [...$base, 'name' => $label, 'source_document_id' => $source],
            'medications' => [...$base, 'name' => $label, 'status' => 'active', 'source_document_id' => $source],
            'medication-fills' => [...$base, 'rx_number' => $label, 'drug_as_printed' => 'Synthetic drug', 'filled_on' => '2026-01-15', 'quantity' => '30', 'medication_id' => $this->anyId('phr_medications', standing: true), 'source_document_id' => $source],
            'eobs' => [...$base, 'external_id' => $label, 'import_source' => 'synthetic', 'claim_type' => 'medical', 'source_document_id' => $source],
            'documents' => [...$base, ...$this->storedFile($label)],
            default => throw new InvalidArgumentException("Not a type the sequence writes: {$type}"),
        };
        $id = (int) DB::table(self::TYPES[$type])->insertGetId($row);
        if ($type === 'eobs') {
            DB::table('phr_eob_lines')->insert(['eob_id' => $id, 'patient_id' => $this->patient->id, 'line_number' => 1, 'procedure_code' => '99213']);
        }
        $evidence = [];
        if ($type === 'medication-fills') {
            // Evidence that the fill was also read from documents (a receipt, a label), as an
            // import writes it, and from a source no document holds. Some document evidence
            // names a claim line too, as a claim read from that document does (#496).
            $documents = $this->ids('phr_documents');
            $lines = DB::table('phr_eob_lines')->where('patient_id', $this->patient->id)->orderBy('id')->pluck('id')->map(static fn (mixed $line): int => (int) $line)->all();
            $evidence = array_values(array_unique(array_filter([$source, $documents === [] ? null : $this->pick($documents)])));
            foreach ([...$evidence, null] as $document) {
                $line = $document !== null && $lines !== [] && $this->random->getInt(0, 1) === 1 ? $this->pick($lines) : null;
                DB::table('phr_medication_fill_evidence')->insert([
                    'patient_id' => $this->patient->id, 'fill_id' => $id, 'document_id' => $document, 'eob_line_id' => $line,
                    'source_kind' => $document === null ? 'statement' : ($line === null ? 'receipt' : 'eob'),
                    'evidence_key' => Str::random(40), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return "{$type} {$id}".($source === null ? '' : " read from document {$source}").($evidence === [] ? '' : ' with evidence from documents '.implode(', ', $evidence));
    }

    private function editRecord(string $type): string
    {
        $id = $this->anyId(self::TYPES[$type], standing: true);
        if ($id === null) {
            return 'nothing to edit';
        }
        $n = ++$this->sequence;
        $base = "/api/phr/patients/{$this->patient->id}";
        $response = match ($type) {
            'conditions' => $this->actingAs($this->owner)->patchJson("{$base}/conditions/{$id}", ['notes' => "Synthetic note {$n}"]),
            'medications' => $this->actingAs($this->owner)->patchJson("{$base}/medications/{$id}", ['reason_for_use' => "Synthetic reason {$n}"]),
            'medication-fills' => $this->actingAs($this->owner)->patchJson("{$base}/medication-fills/{$id}", ['directions' => "Synthetic directions {$n}"]),
            'documents' => $this->actingAs($this->owner)->patchJson("{$base}/documents/{$id}", ['summary' => "Synthetic summary {$n}"]),
            // A claim has no edit form; a review decision is the change a person makes to one.
            'eobs' => $this->actingAs($this->owner)->patchJson("{$base}/eobs/{$id}/review", ['review_status' => $this->pick(PhrReviewStatus::DECISIONS)]),
            default => throw new InvalidArgumentException("Not a type the sequence writes: {$type}"),
        };
        $this->assertSame(200, $response->status(), "edit {$type} {$id}: ".$response->getContent());

        return "{$type} {$id}";
    }

    private function deleteRecord(string $type): string
    {
        $id = $this->anyId(self::TYPES[$type], standing: true);
        if ($id === null) {
            return 'nothing to delete';
        }
        $response = $this->actingAs($this->owner)->deleteJson("/api/phr/patients/{$this->patient->id}/{$type}/{$id}");
        $this->assertContains($response->status(), [200, 204], "delete {$type} {$id}: ".$response->getContent());

        return "{$type} {$id}";
    }

    private function restoreFromTrash(string $type): string
    {
        $id = $this->anyId(self::TYPES[$type], deleted: true);
        if ($id === null) {
            return 'nothing deleted';
        }
        $response = $this->actingAs($this->owner)->postJson("/api/phr/patients/{$this->patient->id}/deleted-records/{$type}/{$id}/restore", []);
        $deletedAt = DB::table(self::TYPES[$type])->where('id', $id)->value('deleted_at');
        if (PhrDeletedRecordRetention::isDue($deletedAt)) {
            // Past the window: refused, purged or about to be.
            $this->assertSame(409, $response->status(), "restore {$type} {$id}: ".$response->getContent());
            $this->assertSame('purged', $response->json('reason'));
        } else {
            $this->assertSame(200, $response->status(), "restore {$type} {$id}: ".$response->getContent());
        }

        return "{$type} {$id} → {$response->status()}";
    }

    /** A person links one standing document to another as its addendum, or removes a link. */
    private function link(): string
    {
        $documents = $this->ids('phr_documents', standing: true);
        if ($documents === []) {
            return 'no document';
        }
        $document = $this->pick($documents);
        $others = array_values(array_diff($documents, [$document]));
        $relatesTo = $others === [] || $this->random->getInt(0, 5) === 0 ? null : ['document_id' => $this->pick($others), 'relation' => 'appends'];
        $response = $this->actingAs($this->owner)->patchJson("/api/phr/patients/{$this->patient->id}/documents/{$document}", ['relates_to' => $relatesTo]);
        // A link that would close a loop is refused.
        $this->assertContains($response->status(), [200, 422], "link document {$document}: ".$response->getContent());

        return $relatesTo === null ? "document {$document} unlinked" : "document {$document} appends {$relatesTo['document_id']} → {$response->status()}";
    }

    /** Within the window, or past it. */
    private function advance(): void
    {
        $days = $this->pick([1, 5, 15, 29, 31, 45]);
        $this->travel($days)->days();
        $this->log[] = "advance {$days} days";
    }

    /** Neither a purge nor a backup is a person's change: nothing it changes is bumped. */
    private function purge(string $name): void
    {
        $cutoff = PhrDeletedRecordRetention::cutoff();
        $this->assertNotNull($cutoff);
        $standing = $this->standingRecords();
        $ledger = (int) DB::table('phr_purged_records')->max('id');
        $touches = (int) DB::table('phr_purge_touches')->max('id');

        $counts = app(PhrDeletedRecordPurger::class)->run(patientId: (int) $this->patient->id);

        $after = $this->fingerprint();
        $changed = array_keys(array_diff_assoc($after, $this->fingerprint) + array_diff_key($this->fingerprint, $after));
        $this->fingerprint = $after;
        $purged = array_sum(array_column($counts, 'purged'));
        $this->log[] = sprintf('%s: purged %d, held %d, failed %d%s', $name, $purged, array_sum(array_column($counts, 'held')), array_sum(array_column($counts, 'failed')), $changed === [] ? '' : ' (changed '.implode(', ', $changed).')');

        $this->assertSame(0, array_sum(array_column($counts, 'failed')), 'No purge fails.');
        foreach ($standing as $key) {
            $this->assertArrayHasKey($key, $after, "A purge never removes a standing record ({$key}).");
        }
        foreach (DB::table('phr_purged_records')->where('patient_id', $this->patient->id)->where('id', '>', $ledger)->get() as $entry) {
            $this->assertTrue(Carbon::parse((string) $entry->deleted_at)->lte($cutoff), "{$entry->resource_type} {$entry->record_id} was deleted before the cutoff.");
        }
        // A record the purge changed but kept moved, so changes.list reports it again (#478),
        // and the move is on record for a native restore (#480): the record itself, or for a
        // document's addendum link, the document.
        $moved = DB::table('phr_purge_touches')->where('patient_id', $this->patient->id)->where('id', '>', $touches)->get()
            ->map(static fn (object $touch): string => $touch->record_table.'#'.$touch->record_id)->all();
        foreach ($changed as $key) {
            if (! isset($after[$key])) {
                continue;
            }
            [$table, $id] = explode('#', $key);
            $owner = match ($table) {
                'phr_document_relations' => 'phr_documents#'.DB::table($table)->where('id', $id)->value('document_id'),
                'phr_medication_fill_evidence' => 'phr_medication_fills#'.DB::table($table)->where('id', $id)->value('fill_id'),
                default => $key,
            };
            if ($table === 'phr_medication_fill_evidence' && DB::table('phr_medication_fills')->where('id', explode('#', $owner)[1])->whereNotNull('deleted_at')->exists()) {
                // A deleted fill reads as its tombstone, which its evidence is no part of.
                continue;
            }
            $this->assertContains($owner, $moved, "The purge changed {$key} and moved {$owner}.");
        }
        $this->assertNoDanglingLinks('after a purge');
        $this->travel(1)->seconds();
    }

    private function backup(): void
    {
        $backups = app(PhrNativeBackupService::class);
        $backup = $backups->generate($backups->createQueuedBackup($this->patient, (int) $this->owner->id));
        $this->assertSame(PhrNativeBackup::STATUS_READY, $backup->status, (string) $backup->failure_category);
        $copy = tempnam(sys_get_temp_dir(), 'phr-sequence-');
        $this->assertIsString($copy);
        $stream = Storage::disk('phr_exports')->readStream((string) $backup->storage_path);
        $this->assertIsResource($stream);
        file_put_contents($copy, $stream);
        fclose($stream);

        $this->assertSame($this->fingerprint, $this->fingerprint(), 'A backup changes no record.');
        $this->backups[] = ['step' => count($this->log), 'archive' => $copy, 'fingerprint' => $this->fingerprint, 'versions' => $this->personVersions];
        $this->log[] = sprintf('backup %d', count($this->backups) - 1);
        $this->travel(1)->seconds();
    }

    /** @param  array{step: int, archive: string, fingerprint: array<string, string>, versions: array<string, int>}  $backup */
    private function restoreAndCheck(int $index, array $backup): void
    {
        $what = "backup {$index} (after step {$backup['step']})";
        $current = $this->fingerprint;
        $conflicts = [];
        $missing = 0;
        foreach ($backup['fingerprint'] as $key => $unused) {
            if (! isset($current[$key])) {
                $missing++;
            } elseif (($this->personVersions[$key] ?? 0) !== ($backup['versions'][$key] ?? 0)) {
                $conflicts[] = $key;
            }
        }
        $expectedBlocks = [];
        foreach ($conflicts as $key) {
            $table = strstr($key, '#', true);
            $expectedBlocks[$table] = ($expectedBlocks[$table] ?? 0) + 1;
        }
        ksort($expectedBlocks);
        $expectedBlockers = $conflicts === [] ? [] : ['record_conflict'];
        if (isset($expectedBlocks['phr_documents'])) {
            // A conflicting document's file conflicts with it.
            $expectedBlockers[] = 'artifact_conflict';
        }
        sort($expectedBlockers);

        $copy = tempnam(sys_get_temp_dir(), 'phr-sequence-restore-');
        $this->assertIsString($copy);
        $this->assertTrue(copy($backup['archive'], $copy));
        $disk = Storage::disk(PhrDocument::STORAGE_DISK);
        $files = $disk->allFiles();
        DB::beginTransaction();
        try {
            $service = app(PhrNativeRestoreService::class);
            $attempt = $service->preview($service->createPreview(new UploadedFile($copy, 'synthetic-native.zip', 'application/zip', null, true), (int) $this->owner->id, false));
            $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, "{$what}: ".$attempt->failure_category);
            $plan = $attempt->plan_counts_json;
            $blocks = array_filter(array_map(static fn (array $counts): int => $counts['block'], $plan['tables']));
            ksort($blocks);
            $context = sprintf('%s: conflicts expected on [%s]; the plan blocked %s with %s', $what, implode(', ', $conflicts), json_encode($blocks), json_encode($plan['blockers']));
            $this->assertSame($expectedBlockers, $plan['blockers'], "{$context}; the plan's blockers.");
            $this->assertSame($expectedBlocks, $blocks, "{$context}; rows blocked per table.");
            if ($conflicts !== []) {
                return;
            }

            $created = array_filter(array_map(static fn (array $counts): int => $counts['create'], $plan['tables']));
            $this->assertSame([], $created, "{$what}: nothing is recreated; every row gone since the backup went with a purge.");
            $this->assertSame($missing, $plan['purged'], "{$what}: every row gone since the backup is counted as purged.");
            $attempt->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING]);
            $service->apply($attempt->refresh());
            $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status, "{$what}: ".$attempt->failure_category);
            $this->assertSame($current, $this->fingerprint(), "{$what}: a clean restore leaves the end state as it was.");
            $this->assertNoResurrection($what);
            $this->assertNoDanglingLinks($what);
        } finally {
            DB::rollBack();
            foreach (array_diff($disk->allFiles(), $files) as $written) {
                $disk->delete($written);
            }
            @unlink($copy);
        }
    }

    /** No purged record is back: neither its row, nor a row carrying its label, nor its identity on another row. */
    private function assertNoResurrection(string $what): void
    {
        foreach (DB::table('phr_purged_records')->where('patient_id', $this->patient->id)->get() as $entry) {
            $table = PhrDeletedRecordPurger::table((string) $entry->resource_type);
            $this->assertFalse(DB::table($table)->where('id', $entry->record_id)->exists(), "{$what}: {$entry->resource_type} {$entry->record_id} stays purged.");
            $nativeIds = DB::table('phr_native_record_identities')->where('patient_id', $this->patient->id)->where('record_table', $table)->where('record_id', $entry->record_id)->pluck('native_id');
            foreach ($nativeIds as $nativeId) {
                $this->assertSame([(int) $entry->record_id], DB::table('phr_native_record_identities')->where('patient_id', $this->patient->id)->where('record_table', $table)
                    ->where('native_id', $nativeId)->pluck('record_id')->map(static fn (mixed $id): int => (int) $id)->all(), "{$what}: the identity of {$entry->resource_type} {$entry->record_id} names no other row.");
            }
        }
        foreach (self::LABELS as $table => $column) {
            $type = (string) PhrDeletedRecordPurger::typeOfTable($table);
            $purgedIds = DB::table('phr_purged_records')->where('patient_id', $this->patient->id)->where('resource_type', $type)->pluck('record_id')->all();
            if ($purgedIds === []) {
                continue;
            }
            // Each label is written once, so a purged record's label on any row is that record back.
            $labels = $this->labels[$table] ?? [];
            foreach ($purgedIds as $id) {
                if (isset($labels[(int) $id])) {
                    $this->assertFalse(DB::table($table)->where('patient_id', $this->patient->id)->where($column, $labels[(int) $id])->exists(), "{$what}: {$type} {$id} ({$labels[(int) $id]}) is not recreated.");
                }
            }
        }
    }

    /** No row of the patient names a row that is gone: a link is kept, or cleared with what it named. */
    private function assertNoDanglingLinks(string $when): void
    {
        foreach (PhrNativeBackupCatalog::included() as $table => $definition) {
            foreach ($definition['relationships'] ?? [] as $column => $relationship) {
                if ($relationship['kind'] !== 'record') {
                    continue;
                }
                $dangling = DB::table($table)->where($table.'.'.$definition['patient_column'], $this->patient->id)->whereNotNull($table.'.'.$column)
                    ->whereNotExists(static fn ($target) => $target->selectRaw('1')->from($relationship['target'])->whereColumn($relationship['target'].'.id', $table.'.'.$column))
                    ->pluck($table.'.id')->all();
                $this->assertSame([], $dangling, "{$when}: rows of {$table} whose {$column} names a {$relationship['target']} row that is gone.");
            }
        }
    }

    /**
     * Every catalog row of the patient, keyed `table#id`, hashed without the columns a
     * native backup leaves out.
     *
     * @return array<string, string>
     */
    private function fingerprint(): array
    {
        $rows = [];
        foreach (PhrNativeBackupCatalog::included() as $table => $definition) {
            $excluded = array_keys($definition['excluded_columns'] ?? []);
            foreach (DB::table($table)->where($definition['patient_column'], $this->patient->id)->orderBy('id')->get() as $row) {
                $values = array_diff_key((array) $row, array_flip($excluded));
                ksort($values);
                $rows[$table.'#'.$row->id] = hash('sha256', (string) json_encode($values));
                if (isset(self::LABELS[$table])) {
                    $this->labels[$table][(int) $row->id] = (string) $row->{self::LABELS[$table]};
                }
            }
        }

        return $rows;
    }

    /** @return list<string> keys of the patient's records that stand: not deleted */
    private function standingRecords(): array
    {
        $keys = [];
        foreach (PhrDeletedRecordPurger::ORDER as $type) {
            $table = PhrDeletedRecordPurger::table($type);
            foreach (DB::table($table)->where('patient_id', $this->patient->id)->whereNull('deleted_at')->orderBy('id')->pluck('id') as $id) {
                $keys[] = $table.'#'.$id;
            }
        }

        return $keys;
    }

    /** @return list<int> */
    private function ids(string $table, bool $standing = false, bool $deleted = false): array
    {
        return DB::table($table)->where('patient_id', $this->patient->id)
            ->when($standing, static fn ($query) => $query->whereNull('deleted_at'))
            ->when($deleted, static fn ($query) => $query->whereNotNull('deleted_at'))
            ->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    private function anyId(string $table, bool $standing = false, bool $deleted = false): ?int
    {
        $ids = $this->ids($table, $standing, $deleted);

        return $ids === [] ? null : $this->pick($ids);
    }

    /**
     * @template T
     *
     * @param  list<T>  $values
     * @return T
     */
    private function pick(array $values): mixed
    {
        return $values[$this->random->getInt(0, count($values) - 1)];
    }

    /** @return array<string, mixed> */
    private function storedFile(string $label): array
    {
        $bytes = "%PDF-1.4 {$label}";
        $path = "patients/{$this->patient->id}/documents/".Str::uuid()->toString().'/document.bin';
        Storage::disk(PhrDocument::STORAGE_DISK)->put($path, $bytes);

        return [
            'title' => $label, 'document_type' => 'other', 'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => $path,
            'mime_type' => 'application/pdf', 'byte_size' => strlen($bytes), 'file_hash' => hash('sha256', $bytes), 'source' => 'manual_upload',
        ];
    }
}

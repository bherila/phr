<?php

namespace Tests\Feature\PHR;

use App\Models\PhrCondition;
use App\Models\PhrDocument;
use App\Models\PhrHealthLog;
use App\Models\PhrHealthLogEntry;
use App\Models\PhrNativeBackup;
use App\Models\PhrNativeRestoreAttempt;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Services\PHR\NativeBackup\PhrNativeBackupCatalog;
use App\Services\PHR\NativeBackup\PhrNativeBackupService;
use App\Services\PHR\NativeBackup\PhrNativeRestorePresenter;
use App\Services\PHR\NativeBackup\PhrNativeRestoreService;
use App\Services\PHR\Records\PhrDeletedRecordPurger;
use App\Services\Uptime\UptimeJobCatalog;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use App\Support\PHR\PhrReviewStatus;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\Support\UsesObjectStoreDisks;
use Tests\TestCase;

/**
 * phr:deleted-records:purge (#469): records soft-deleted longer ago than
 * PHR_DELETED_RECORD_RETENTION_DAYS (30) are removed for good, with the rows that exist
 * only for them and a document's stored object; everything else is left as it was. Every
 * value is synthetic.
 */
final class PhrDeletedRecordPurgeTest extends TestCase
{
    use ConfiguresPassportKeys;
    use RefreshDatabase;
    use UsesObjectStoreDisks;

    private User $owner;

    private PhrPatient $patient;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PhrDocument::STORAGE_DISK);
        Storage::fake('phr_dicom');
        Storage::fake('phr_exports');
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
        config(['phr.deleted_record_retention_days' => 30]);
        $this->owner = $this->createUser();
        $this->patient = $this->patientFor($this->owner);
    }

    public function test_every_type_changes_list_follows_is_purged_in_an_order_with_children_first(): void
    {
        $order = PhrDeletedRecordPurger::ORDER;
        $types = AgentRecordSearchCatalog::ids();
        sort($order);
        sort($types);
        $this->assertSame($types, $order);
        $position = array_flip(PhrDeletedRecordPurger::ORDER);
        $this->assertLessThan($position['health-logs'], $position['health-log-entries']);
        $this->assertLessThan($position['medications'], $position['medication-transitions']);
        $this->assertLessThan($position['medications'], $position['medication-fills']);
        $this->assertLessThan($position['office-visits'], $position['medication-transitions']);
    }

    /**
     * Every foreign key that cascades from a purged table is a row deleted with the record
     * (DEPENDENTS) or a record that holds it (HELD_BY): nothing goes by a cascade nobody chose.
     */
    public function test_every_cascading_foreign_key_into_a_purged_table_is_accounted_for(): void
    {
        $purged = array_map(PhrDeletedRecordPurger::table(...), PhrDeletedRecordPurger::ORDER);
        $missing = [];
        foreach (collect(Schema::getTables())->pluck('name')->unique() as $child) {
            foreach (Schema::getForeignKeys($child) as $key) {
                $parent = (string) $key['foreign_table'];
                if (! in_array($parent, $purged, true) || strtolower((string) $key['on_delete']) !== 'cascade') {
                    continue;
                }
                $pair = [$child, (string) $key['columns'][0]];
                if (! in_array($pair, PhrDeletedRecordPurger::DEPENDENTS[$parent] ?? [], true) && ! in_array($pair, PhrDeletedRecordPurger::HELD_BY[$parent] ?? [], true)) {
                    $missing[] = "{$child}.{$pair[1]} -> {$parent}";
                }
            }
        }
        $this->assertSame([], $missing);
    }

    /**
     * Every link a native backup carries to a record the purge removes is accounted for: the
     * row goes with it (DEPENDENTS), holds it (HELD_BY), has a foreign key that clears or
     * removes it, or is a source document the purge clears itself (SOURCE_DOCUMENT_TABLES,
     * #489). None is left naming a row that is gone.
     */
    public function test_every_link_to_a_purged_table_is_removed_held_or_cleared(): void
    {
        $purged = array_map(PhrDeletedRecordPurger::table(...), PhrDeletedRecordPurger::ORDER);
        $missing = [];
        foreach (PhrNativeBackupCatalog::included() as $table => $definition) {
            $keys = collect(Schema::getForeignKeys($table))->mapWithKeys(static fn (array $key): array => [(string) $key['columns'][0] => strtolower((string) $key['on_delete'])]);
            foreach ($definition['relationships'] ?? [] as $column => $relationship) {
                $target = $relationship['target'];
                if ($relationship['kind'] !== 'record' || ! in_array($target, $purged, true)) {
                    continue;
                }
                $pair = [$table, $column];
                $accounted = in_array($pair, PhrDeletedRecordPurger::DEPENDENTS[$target] ?? [], true)
                    || in_array($pair, PhrDeletedRecordPurger::HELD_BY[$target] ?? [], true)
                    || in_array($keys[$column] ?? null, ['set null', 'cascade'], true)
                    || ($target === 'phr_documents' && $column === 'source_document_id' && in_array($table, PhrDeletedRecordPurger::SOURCE_DOCUMENT_TABLES, true));
                if (! $accounted) {
                    $missing[] = "{$table}.{$column} -> {$target}";
                }
            }
        }
        $this->assertSame([], $missing);
    }

    /**
     * Records read from a purged document (most source_document_id columns have no foreign
     * key) lose the link rather than keep naming a row that is gone, and move, as an EOB
     * always has; so does a document linked to it as an addendum (#489). A backup taken
     * before the purge and one taken after it both restore without a conflict.
     */
    public function test_records_read_from_or_linked_to_a_purged_document_lose_the_link_and_move(): void
    {
        $document = $this->record('documents', now()->subDays(31));
        $condition = $this->record('conditions', null);
        $medication = $this->record('medications', now()->subDays(3));
        $fill = $this->record('medication-fills', null);
        $addendum = $this->record('documents', null);
        foreach (['phr_conditions' => $condition, 'phr_medications' => $medication, 'phr_medication_fills' => $fill] as $table => $id) {
            DB::table($table)->where('id', $id)->update(['source_document_id' => $document]);
        }
        DB::table('phr_document_relations')->insert(['patient_id' => $this->patient->id, 'document_id' => $addendum, 'related_document_id' => $document, 'relation' => 'appends', 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->archiveCopy();
        $this->travel(1)->hours();

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $this->assertFalse(DB::table('phr_documents')->where('id', $document)->exists());
        foreach (['phr_conditions' => $condition, 'phr_medications' => $medication, 'phr_medication_fills' => $fill, 'phr_documents' => $addendum] as $table => $id) {
            $row = DB::table($table)->where('id', $id)->first();
            if ($table !== 'phr_documents') {
                $this->assertNull($row->source_document_id, "{$table} no longer names the purged document.");
            }
            $this->assertSame(now()->toDateTimeString(), Carbon::parse($row->updated_at)->toDateTimeString(), "{$table} moves, so a syncing client reads it again.");
            $this->assertTrue(DB::table('phr_purge_touches')->where(['record_table' => $table, 'record_id' => $id, 'purged_resource_type' => 'documents', 'purged_record_id' => $document])->exists());
        }
        $this->assertNull(DB::table('phr_document_relations')->where('document_id', $addendum)->value('related_document_id'));
        $after = $this->archiveCopy();

        foreach (['taken before the purge' => $before, 'taken after it' => $after] as $when => $archive) {
            $attempt = $this->restoreArchive($archive);
            foreach (['phr_conditions', 'phr_medications', 'phr_medication_fills', 'phr_document_relations'] as $table) {
                $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables'][$table], "A backup {$when}: {$table}.");
            }
            $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_documents'], "A backup {$when}: the addendum.");
        }
        $this->assertNull(DB::table('phr_conditions')->where('id', $condition)->value('source_document_id'));
    }

    /**
     * A record repointed to another document after the purge listed it, as an agent's update
     * can without the patient lock, keeps its new source (#502 review): the purge checks the
     * link again on the locked row and leaves a row that no longer names the purged document.
     */
    public function test_a_record_repointed_to_another_document_while_the_purge_runs_keeps_its_new_source(): void
    {
        $document = $this->record('documents', now()->subDays(31));
        $other = $this->record('documents', null);
        $condition = $this->record('conditions', null);
        $kept = $this->record('conditions', null);
        DB::table('phr_conditions')->whereIn('id', [$condition, $kept])->update(['source_document_id' => $document]);
        $repointed = false;
        DB::listen(static function (QueryExecuted $query) use (&$repointed, $condition, $other): void {
            if (! $repointed && str_starts_with(self::unquoted($query->sql), 'select id from phr_conditions where patient_id = ? and source_document_id = ?')) {
                $repointed = true;
                DB::table('phr_conditions')->where('id', $condition)->update(['source_document_id' => $other]);
            }
        });
        $this->travel(1)->hours();

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $this->assertTrue($repointed);
        $this->assertSame($other, (int) DB::table('phr_conditions')->where('id', $condition)->value('source_document_id'));
        $this->assertFalse(DB::table('phr_purge_touches')->where(['record_table' => 'phr_conditions', 'record_id' => $condition])->exists());
        $this->assertNull(DB::table('phr_conditions')->where('id', $kept)->value('source_document_id'));
        $this->assertTrue(DB::table('phr_purge_touches')->where(['record_table' => 'phr_conditions', 'record_id' => $kept])->exists());
    }

    /**
     * A record whose purge fails is logged (#490), the first LOGGED_FAILURES_PER_RUN of a run
     * one by one, with its type, id, patient and exception class, and a database error's
     * SQLSTATE and driver code: never the exception's message, its SQL or its bindings. The
     * rest are counted, and the count logged once. The summary and exit code are unchanged.
     */
    public function test_a_failed_purge_is_logged_without_its_message_and_failures_past_the_limit_are_counted(): void
    {
        $limit = PhrDeletedRecordPurger::LOGGED_FAILURES_PER_RUN;
        $conditions = [];
        for ($i = 0; $i < $limit + 2; $i++) {
            $conditions[] = $id = $this->record('conditions', now()->subDays(31));
            // A ledger row already there: the purge's own insert of it violates the unique key.
            DB::table('phr_purged_records')->insert(['patient_id' => $this->patient->id, 'resource_type' => 'conditions', 'record_id' => $id, 'deleted_at' => now()->subDays(31), 'purged_at' => now()]);
        }
        $allergy = $this->record('allergies', now()->subDays(31));
        DB::listen(static function (QueryExecuted $query): void {
            if (str_starts_with(self::unquoted($query->sql), 'delete from phr_allergies')) {
                throw new RuntimeException('Synthetic failure naming Synthetic Purge Patient and patients/1/documents/secret.bin');
            }
        });
        $log = Log::spy();

        $this->artisan('phr:deleted-records:purge')->expectsOutputToContain('failed='.($limit + 3))->assertFailed();

        $failed = [];
        $suppressed = [];
        $log->shouldHaveReceived('warning')->withArgs(static function (string $message, array $context) use (&$failed, &$suppressed): bool {
            match ($message) {
                'phr.deleted_records.purge_failed' => $failed[] = $context,
                'phr.deleted_records.purge_failures_suppressed' => $suppressed[] = $context,
                default => null,
            };

            return true;
        });
        $this->assertCount($limit, $failed, 'The first failures of a run are logged one by one');
        $this->assertSame([['logged' => $limit, 'suppressed' => 3]], $suppressed, 'and the rest once, as a count.');
        // Conditions come before allergies in ORDER only by position; find each by type.
        $byType = collect($failed)->groupBy('resource_type');
        $condition = $byType['conditions']->first();
        $this->assertSame(['resource_type', 'record_id', 'patient_id', 'exception', 'sqlstate', 'driver_code'], array_keys($condition));
        $this->assertSame([$conditions[0], $this->patient->id, UniqueConstraintViolationException::class], [$condition['record_id'], $condition['patient_id'], $condition['exception']]);
        $this->assertMatchesRegularExpression('/\A23[0-9A-Z]{3}\z/', (string) $condition['sqlstate'], 'An integrity constraint violation, on every driver.');
        $this->assertTrue($condition['driver_code'] === null || is_int($condition['driver_code']) || is_string($condition['driver_code']));
        foreach ($failed as $context) {
            foreach ($context as $key => $value) {
                $this->assertTrue($value === null || is_int($value) || in_array($key, ['resource_type', 'exception', 'sqlstate'], true), "{$key} is an id, a type or a code");
            }
        }
        $logged = (string) json_encode([$failed, $suppressed]);
        foreach (['insert', 'phr_purged_records', 'Synthetic', 'secret.bin', 'Purge Patient'] as $text) {
            $this->assertStringNotContainsString($text, $logged, 'Neither the message, the SQL nor its bindings are logged.');
        }
        $this->assertTrue(DB::table('phr_allergies')->where('id', $allergy)->exists());
        $summary = null;
        $log->shouldHaveReceived('info')->withArgs(static function (string $message, array $context) use (&$summary): bool {
            $summary = $message === 'phr.deleted_records.purge' ? $context : $summary;

            return true;
        });
        $this->assertSame($limit + 3, $summary['failed'] ?? null);
    }

    public function test_records_deleted_31_days_ago_are_purged_and_29_day_old_and_standing_records_are_untouched(): void
    {
        $records = [];
        foreach (PhrDeletedRecordPurger::ORDER as $type) {
            foreach (['old' => 31, 'recent' => 29, 'standing' => null] as $age => $days) {
                $records[$type][$age] = $this->record($type, $days === null ? null : now()->subDays($days));
            }
        }
        $change = DB::table('phr_agent_record_changes')->insertGetId([
            'patient_id' => $this->patient->id, 'resource_type' => 'conditions', 'record_id' => $records['conditions']['old'], 'action' => 'deleted',
            'oauth_client_id' => 'synthetic-client', 'created_at' => now()->subDays(31),
        ]);
        $before = $this->rowsOf($records, ['recent', 'standing']);
        $log = Log::spy();

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        foreach ($records as $type => $ids) {
            $this->assertFalse(DB::table(PhrDeletedRecordPurger::table($type))->where('id', $ids['old'])->exists(), "{$type} deleted 31 days ago is purged");
            $this->assertTrue(DB::table('phr_purged_records')->where(['patient_id' => $this->patient->id, 'resource_type' => $type, 'record_id' => $ids['old']])->exists());
        }
        $this->assertEquals($before, $this->rowsOf($records, ['recent', 'standing']), 'Recent deletions and standing records are untouched.');
        $this->assertTrue(DB::table('phr_agent_record_changes')->where('id', $change)->exists(), 'The change log keeps its rows.');
        $logged = null;
        $log->shouldHaveReceived('info')->withArgs(static function (string $message, array $context) use (&$logged): bool {
            $logged = $context;

            return $message === 'phr.deleted_records.purge';
        });
        $this->assertSame(1, $logged['conditions.purged'] ?? null);
        $this->assertSame(16, $logged['purged'] ?? null);
        foreach ($logged as $key => $value) {
            $this->assertTrue(is_int($value) || is_bool($value), "{$key} is a count, never a value a record holds");
        }

        // A second run finds nothing to do.
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        // One of each type, and the log the old entry was deleted with.
        $this->assertSame(count(PhrDeletedRecordPurger::ORDER) + 1, DB::table('phr_purged_records')->count());
    }

    public function test_dependent_rows_and_a_documents_object_go_with_the_record_and_standing_records_keep_theirs(): void
    {
        $old = now()->subDays(31);
        $standingFill = $this->record('medication-fills', null);
        $standingLab = $this->record('lab-results', null);
        $standingEpisode = $this->record('episodes', null);

        // A deleted claim with lines, a correction, links, and a person's link from a standing fill.
        $eob = $this->record('eobs', $old);
        $line = DB::table('phr_eob_lines')->insertGetId(['eob_id' => $eob, 'patient_id' => $this->patient->id, 'line_number' => 1, 'procedure_code' => '99213']);
        $correction = DB::table('phr_eob_corrections')->insertGetId([
            'patient_id' => $this->patient->id, 'eob_id' => $eob, 'ordinal' => 1, 'corrected_at' => '2026-05-01T00:00:00Z', 'previous_version' => 'v',
            'actor_provenance' => '{}', 'client_provenance' => '{}', 'before_data' => '{}', 'after_data' => '{}',
        ]);
        DB::table('phr_eob_correction_lines')->insert(['patient_id' => $this->patient->id, 'correction_id' => $correction, 'side' => 'before', 'position' => 1, 'payload' => '{}']);
        $this->evidence($standingFill, ['eob_line_id' => $line, 'source_kind' => 'eob']);

        // A deleted document with its file, an addendum link, and a standing EOB read from it.
        $document = $this->record('documents', $old);
        $path = (string) DB::table('phr_documents')->where('id', $document)->value('storage_path');
        $addendum = $this->record('documents', null);
        DB::table('phr_document_relations')->insert(['patient_id' => $this->patient->id, 'document_id' => $document, 'related_document_id' => $addendum, 'relation' => 'addendum', 'created_at' => now(), 'updated_at' => now()]);
        $this->evidence($standingFill, ['document_id' => $document, 'source_kind' => 'receipt']);
        $standingEob = $this->record('eobs', null);
        DB::table('phr_eobs')->where('id', $standingEob)->update(['source_document_id' => $document, 'updated_at' => now()->subDay()]);

        // A deleted visit linked to a standing lab, a standing episode, the claim and the document.
        $visit = $this->record('office-visits', $old);
        $link = ['patient_id' => $this->patient->id, 'office_visit_id' => $visit, 'created_at' => now(), 'updated_at' => now()];
        DB::table('phr_office_visit_lab_results')->insert([...$link, 'lab_result_id' => $standingLab]);
        DB::table('phr_office_visit_eobs')->insert([...$link, 'eob_id' => $eob]);
        DB::table('phr_office_visit_documents')->insert([...$link, 'document_id' => $document]);
        DB::table('phr_episode_encounters')->insert([...$link, 'episode_id' => $standingEpisode]);

        // A deleted log with its entries, and a deleted fill with its evidence.
        $log = $this->record('health-logs', $old);
        $entries = [$this->entry($log, $old), $this->entry($log, $old)];
        $fill = $this->record('medication-fills', $old);
        $this->evidence($fill, ['source_kind' => 'label']);

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $this->assertSame(0, DB::table('phr_eob_lines')->where('eob_id', $eob)->count());
        $this->assertSame(0, DB::table('phr_eob_corrections')->where('eob_id', $eob)->count());
        $this->assertSame(0, DB::table('phr_eob_correction_lines')->count());
        $this->assertSame(0, DB::table('phr_medication_fill_evidence')->count(), 'Evidence of the claim, the document and the purged fill goes; the standing fill stays.');
        $this->assertTrue(DB::table('phr_medication_fills')->where('id', $standingFill)->whereNull('deleted_at')->exists());
        Storage::disk(PhrDocument::STORAGE_DISK)->assertMissing($path);
        $this->assertSame(0, DB::table('phr_document_relations')->count());
        $this->assertTrue(DB::table('phr_documents')->where('id', $addendum)->whereNull('deleted_at')->exists());
        $standing = DB::table('phr_eobs')->where('id', $standingEob)->first();
        $this->assertNull($standing->source_document_id, 'The standing EOB loses its pointer to the purged source');
        $this->assertSame(now()->toDateTimeString(), Carbon::parse($standing->updated_at)->toDateTimeString(), 'and moves, so a syncing client sees it.');
        foreach (['phr_office_visit_lab_results', 'phr_office_visit_eobs', 'phr_office_visit_documents', 'phr_episode_encounters'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertTrue(DB::table('phr_lab_results')->where('id', $standingLab)->whereNull('deleted_at')->exists());
        $this->assertTrue(DB::table('phr_episodes')->where('id', $standingEpisode)->whereNull('deleted_at')->exists());
        $this->assertSame(0, DB::table('phr_health_log_entries')->whereIn('id', $entries)->count());
        foreach ($entries as $entry) {
            $this->assertTrue(DB::table('phr_purged_records')->where(['resource_type' => 'health-log-entries', 'record_id' => $entry])->exists());
        }
        if (DB::getDriverName() === 'sqlite') {
            // MariaDB and PostgreSQL refuse a dangling key at write time; SQLite is asked.
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        }
    }

    public function test_a_record_a_standing_or_recently_deleted_record_still_names_is_held(): void
    {
        $old = now()->subDays(31);
        $medication = $this->record('medications', $old);
        $visit = $this->record('office-visits', $old);
        $transition = $this->transition($visit, $medication, null);
        $fillMedication = $this->record('medications', $old);
        $fill = $this->record('medication-fills', now()->subDays(5));
        DB::table('phr_medication_fills')->where('id', $fill)->update(['medication_id' => $fillMedication]);
        $log = $this->record('health-logs', $old);
        $entry = $this->entry($log, null);

        $this->artisan('phr:deleted-records:purge', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        foreach (['phr_medications' => [$medication, $fillMedication], 'phr_office_visits' => [$visit], 'phr_health_logs' => [$log]] as $table => $ids) {
            $this->assertSame(count($ids), DB::table($table)->whereIn('id', $ids)->count(), "{$table} is held");
        }
        $this->assertTrue(DB::table('phr_medication_transitions')->where('id', $transition)->whereNull('deleted_at')->exists());
        $this->assertTrue(DB::table('phr_health_log_entries')->where('id', $entry)->whereNull('deleted_at')->exists());

        // Once what named them is due too, one run takes the children, then the parents.
        DB::table('phr_medication_transitions')->where('id', $transition)->update(['deleted_at' => $old]);
        DB::table('phr_medication_fills')->where('id', $fill)->update(['deleted_at' => $old]);
        DB::table('phr_health_log_entries')->where('id', $entry)->update(['deleted_at' => $old]);
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        foreach (['phr_medications' => [$medication, $fillMedication], 'phr_office_visits' => [$visit], 'phr_health_logs' => [$log], 'phr_medication_transitions' => [$transition], 'phr_medication_fills' => [$fill], 'phr_health_log_entries' => [$entry]] as $table => $ids) {
            $this->assertSame(0, DB::table($table)->whereIn('id', $ids)->count(), "{$table} is purged");
        }
    }

    public function test_a_dry_run_changes_nothing_and_prints_counts_per_type(): void
    {
        $condition = $this->record('conditions', now()->subDays(31));
        $document = $this->record('documents', now()->subDays(40));
        $path = (string) DB::table('phr_documents')->where('id', $document)->value('storage_path');
        $this->record('allergies', now()->subDays(29));

        $this->artisan('phr:deleted-records:purge', ['--dry-run' => true])
            ->expectsTable(
                ['Type', 'Due', 'Would purge', 'Held', 'Restore in progress', 'Failed'],
                array_map(static fn (string $type): array => [$type, in_array($type, ['conditions', 'documents'], true) ? 1 : 0, in_array($type, ['conditions', 'documents'], true) ? 1 : 0, 0, 0, 0], PhrDeletedRecordPurger::ORDER),
            )
            ->expectsOutputToContain('Dry run: nothing was removed.')
            ->assertSuccessful();

        $this->assertTrue(DB::table('phr_conditions')->where('id', $condition)->exists());
        $this->assertTrue(DB::table('phr_documents')->where('id', $document)->exists());
        Storage::disk(PhrDocument::STORAGE_DISK)->assertExists($path);
        $this->assertSame(0, DB::table('phr_purged_records')->count());
    }

    public function test_a_window_of_zero_keeps_deleted_records_indefinitely(): void
    {
        config(['phr.deleted_record_retention_days' => 0]);
        $condition = $this->record('conditions', now()->subYears(3));

        $this->artisan('phr:deleted-records:purge')->expectsOutputToContain('purge is off')->assertSuccessful();

        $this->assertTrue(DB::table('phr_conditions')->where('id', $condition)->exists());
        $this->actingAs($this->owner)->getJson("/api/phr/patients/{$this->patient->id}/deleted-records")
            ->assertOk()->assertJsonPath('retention_days', 0)->assertJsonPath('records.0.purge_at', null)->assertJsonPath('records.0.blocked_reason', null);
        $this->restore('conditions', $condition)->assertOk()->assertJsonPath('outcome', 'restored');
    }

    public function test_a_run_that_stops_between_the_object_delete_and_the_row_delete_is_finished_by_the_next(): void
    {
        $document = $this->record('documents', now()->subDays(31));
        $path = (string) DB::table('phr_documents')->where('id', $document)->value('storage_path');
        $crashed = false;
        DB::listen(static function (QueryExecuted $query) use (&$crashed): void {
            if (! $crashed && str_starts_with(self::unquoted($query->sql), 'delete from phr_documents')) {
                $crashed = true;
                throw new RuntimeException('Synthetic crash after the object delete.');
            }
        });

        $this->artisan('phr:deleted-records:purge')->assertFailed();
        $this->assertTrue($crashed);
        Storage::disk(PhrDocument::STORAGE_DISK)->assertMissing($path);
        $this->assertTrue(DB::table('phr_documents')->where('id', $document)->exists(), 'The row outlives its object');
        $this->assertSame(0, DB::table('phr_purged_records')->count());

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertFalse(DB::table('phr_documents')->where('id', $document)->exists(), 'and the next run, finding the object already gone, removes it.');
        $this->assertSame(1, DB::table('phr_purged_records')->where('record_id', $document)->count());
    }

    public function test_a_document_object_on_an_object_store_and_its_legacy_migration_copy_are_deleted(): void
    {
        $this->useObjectStoreDisks();
        $document = $this->record('documents', now()->subDays(31));
        $path = (string) DB::table('phr_documents')->where('id', $document)->value('storage_path');
        $legacy = 'phr/documents/'.Str::uuid()->toString().'/synthetic.pdf';
        Storage::disk(PhrDocument::STORAGE_DISK)->put($legacy, '%PDF-1.4 synthetic legacy copy');
        DB::table('phr_blob_migrations')->insert([
            'patient_id' => $this->patient->id, 'artifact_class' => 'documents', 'storage_disk' => PhrDocument::STORAGE_DISK,
            'reference_table' => 'phr_documents', 'reference_id' => $document, 'reference_column' => 'storage_path',
            'source_key' => $legacy, 'destination_key' => $path, 'source_size_bytes' => 10, 'source_sha256' => str_repeat('a', 64),
            'migrated_at' => now(), 'retain_until' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertTrue(Storage::disk(PhrDocument::STORAGE_DISK)->exists($path));

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $this->assertFalse(Storage::disk(PhrDocument::STORAGE_DISK)->exists($path));
        $this->assertFalse(Storage::disk(PhrDocument::STORAGE_DISK)->exists($legacy));
        $this->assertFalse(DB::table('phr_documents')->where('id', $document)->exists());
        $this->assertSame(0, DB::table('phr_blob_migrations')->count());
        $this->artisan('phr:storage:verify')->assertSuccessful();
    }

    public function test_an_object_another_row_names_is_kept_and_its_document_held(): void
    {
        $document = $this->record('documents', now()->subDays(31));
        $path = (string) DB::table('phr_documents')->where('id', $document)->value('storage_path');
        $sharing = $this->record('documents', null);
        DB::table('phr_documents')->where('id', $sharing)->update(['storage_path' => $path]);

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        Storage::disk(PhrDocument::STORAGE_DISK)->assertExists($path);
        $this->assertTrue(DB::table('phr_documents')->where('id', $document)->exists());
    }

    public function test_a_patient_with_a_native_restore_in_progress_is_skipped(): void
    {
        $other = $this->patientFor($this->owner);
        $waiting = $this->record('conditions', now()->subDays(31));
        $elsewhere = $this->record('conditions', now()->subDays(31), $other);
        $attempt = PhrNativeRestoreAttempt::query()->create([
            'actor_user_id' => $this->owner->id, 'source_storage_disk' => 'phr_exports', 'source_file_size_bytes' => 1, 'uploaded_bytes' => 1,
            'target_patient_root_id' => $this->patient->id, 'status' => PhrNativeRestoreAttempt::STATUS_PENDING, 'expires_at' => now()->addDay(),
        ]);

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertTrue(DB::table('phr_conditions')->where('id', $waiting)->exists());
        $this->assertFalse(DB::table('phr_conditions')->where('id', $elsewhere)->exists());

        $attempt->update(['status' => PhrNativeRestoreAttempt::STATUS_COMPLETED]);
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertFalse(DB::table('phr_conditions')->where('id', $waiting)->exists());
    }

    /** Listed as due, then restored by a person before its turn: the purge re-reads it and leaves it. */
    public function test_a_record_restored_after_it_was_listed_is_left_alone(): void
    {
        $allergy = $this->record('allergies', now()->subDays(31));
        $restored = false;
        DB::listen(static function (QueryExecuted $query) use (&$restored, $allergy): void {
            if (! $restored && str_starts_with(self::unquoted($query->sql), 'select phr_allergies.id, phr_allergies.patient_id from phr_allergies')) {
                $restored = true;
                DB::table('phr_allergies')->where('id', $allergy)->update(['deleted_at' => null]);
            }
        });

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $this->assertTrue($restored);
        $this->assertTrue(DB::table('phr_allergies')->where('id', $allergy)->whereNull('deleted_at')->exists());
        $this->assertSame(0, DB::table('phr_purged_records')->count());
    }

    public function test_a_purged_or_due_record_is_refused_restore_with_a_reason_and_the_page_says_when_each_is_removed(): void
    {
        $purged = $this->record('conditions', now()->subDays(31));
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $due = $this->record('allergies', now()->subDays(31));
        $recent = $this->record('immunizations', now()->subDays(10));

        $this->restore('conditions', $purged)->assertStatus(409)->assertJsonPath('reason', 'purged')
            ->assertJsonPath('message', 'This record was permanently removed on 2026-06-15, once it had been deleted longer than deleted records are kept; it cannot be restored.');
        $this->restore('allergies', $due)->assertStatus(409)->assertJsonPath('reason', 'purged');
        $this->assertNotNull(DB::table('phr_allergies')->where('id', $due)->value('deleted_at'), 'Nothing changed.');
        $this->restore('conditions', 999999)->assertNotFound();

        $listed = $this->actingAs($this->owner)->getJson("/api/phr/patients/{$this->patient->id}/deleted-records")->assertOk()
            ->assertJsonPath('retention_days', 30)->collect('records')->keyBy('resource_type');
        $this->assertSame(now()->subDays(10)->addDays(30)->toIso8601String(), $listed['immunizations']['purge_at']);
        $this->assertNull($listed['immunizations']['blocked_reason']);
        $this->assertSame('purged', $listed['allergies']['blocked_reason']);

        $this->restore('immunizations', $recent)->assertOk()->assertJsonPath('outcome', 'restored');
    }

    public function test_the_purge_is_scheduled_daily_through_the_uptime_wrapper(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(static fn ($event): bool => str_contains((string) $event->command, 'phr:deleted-records:purge'));
        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()->expression);
        $this->assertSame('phr:deleted-records:purge', UptimeJobCatalog::scheduledCommand('phr:deleted-records:purge'));
        $this->artisan('schedule:list')->expectsOutputToContain('phr:deleted-records:purge')->assertSuccessful();
    }

    /**
     * A native backup written while a record was deleted, restored after the record was
     * purged: the purge stands (#478), so the record is not recreated and the plan says so.
     */
    public function test_restoring_an_older_backup_does_not_resurrect_a_record_past_the_window(): void
    {
        $standing = $this->record('conditions', null);
        $deleted = $this->record('conditions', now()->subDays(20));
        $archive = $this->archiveCopy();
        $this->travel(15)->days();
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertFalse(DB::table('phr_conditions')->where('id', $deleted)->exists());

        $attempt = $this->restoreArchive($archive);

        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_conditions']);
        $this->assertSame(1, $attempt->plan_counts_json['purged']);
        $this->assertSame([$standing], DB::table('phr_conditions')->where('patient_id', $this->patient->id)->pluck('id')->map(static fn ($id): int => (int) $id)->all());
    }

    /**
     * A backup taken while the records stood, restored after they were deleted and purged:
     * the purge takes priority (#478). Neither the records nor the rows that existed only for
     * them (a log's entry, a document's file) come back, and the person is told how many.
     */
    public function test_a_backup_taken_before_records_were_deleted_does_not_bring_them_back_once_purged(): void
    {
        $standing = $this->record('conditions', null);
        $condition = $this->record('conditions', null);
        $log = $this->record('health-logs', null);
        $entry = $this->entry($log, null);
        $document = $this->record('documents', null);
        $path = (string) DB::table('phr_documents')->where('id', $document)->value('storage_path');
        $archive = $this->archiveCopy();
        PhrCondition::query()->findOrFail($condition)->delete();
        PhrHealthLog::query()->findOrFail($log)->delete();
        PhrDocument::query()->findOrFail($document)->delete();
        $this->travel(31)->days();
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertSame(4, DB::table('phr_purged_records')->count(), 'The condition, the log, its entry and the document.');
        Storage::disk(PhrDocument::STORAGE_DISK)->assertMissing($path);

        $attempt = $this->restoreArchive($archive);

        $this->assertSame(4, $attempt->plan_counts_json['purged'], 'None of the four is recreated.');
        $this->assertSame(['create' => 0, 'skip' => 0, 'block' => 0, 'bytes' => 0], $attempt->plan_counts_json['artifacts']);
        $this->assertSame(4, app(PhrNativeRestorePresenter::class)->payload($attempt)['purged_count']);
        $this->assertSame([$standing], DB::table('phr_conditions')->where('patient_id', $this->patient->id)->pluck('id')->map(static fn ($id): int => (int) $id)->all());
        $this->assertSame(0, DB::table('phr_health_logs')->where('patient_id', $this->patient->id)->count());
        $this->assertFalse(DB::table('phr_health_log_entries')->where('id', $entry)->exists());
        $this->assertSame(0, DB::table('phr_documents')->where('patient_id', $this->patient->id)->count());
        Storage::disk(PhrDocument::STORAGE_DISK)->assertMissing($path);
        $this->assertSame(4, DB::table('phr_purged_records')->count());
    }

    /**
     * A patient whose native backup is being built is left alone, as patient deletion is:
     * the build reads documents' objects after its snapshot (#478). A build lost with its
     * worker (older than the lease) holds nothing.
     */
    public function test_a_patient_whose_native_backup_is_being_built_is_skipped(): void
    {
        $other = $this->patientFor($this->owner);
        $waiting = $this->record('conditions', now()->subDays(31));
        $elsewhere = $this->record('conditions', now()->subDays(31), $other);
        PhrNativeBackup::query()->create([
            'patient_id' => $this->patient->id, 'requested_by_user_id' => $this->owner->id, 'status' => PhrNativeBackup::STATUS_PROCESSING,
            'schema_version' => 1, 'storage_disk' => 'phr_exports',
        ]);

        $this->assertSame(1, app(PhrDeletedRecordPurger::class)->run(dryRun: true)['conditions']['waiting']);
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertTrue(DB::table('phr_conditions')->where('id', $waiting)->exists());
        $this->assertFalse(DB::table('phr_conditions')->where('id', $elsewhere)->exists());

        $this->travel(PhrNativeBackup::BUILD_LEASE_MINUTES + 1)->minutes();
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertFalse(DB::table('phr_conditions')->where('id', $waiting)->exists(), 'A build past its lease holds nothing.');
    }

    /**
     * The purge runs while a backup is being built, after its snapshot read the documents and
     * before it reads their files: it leaves the patient alone, so the backup still holds the
     * due document's file, and the next run, once the build is done, purges it.
     */
    public function test_a_purge_during_a_backup_build_leaves_the_files_it_reads(): void
    {
        $document = $this->record('documents', now()->subDays(31));
        $path = (string) DB::table('phr_documents')->where('id', $document)->value('storage_path');
        $backups = app(PhrNativeBackupService::class);
        $backup = $backups->createQueuedBackup($this->patient, (int) $this->owner->id);
        $snapshotRead = false;
        $during = null;
        DB::listen(static function (QueryExecuted $query) use (&$snapshotRead): void {
            if (str_contains(self::unquoted($query->sql), 'from phr_documents')) {
                $snapshotRead = true;
            }
        });
        Event::listen(TransactionCommitted::class, static function () use (&$snapshotRead, &$during): void {
            if ($snapshotRead && $during === null) {
                $during = [];
                $during = app(PhrDeletedRecordPurger::class)->run();
            }
        });

        $ready = $backups->generate($backup);

        $this->assertIsArray($during);
        $this->assertSame([0, 1], [$during['documents']['purged'], $during['documents']['waiting']]);
        $this->assertSame(PhrNativeBackup::STATUS_READY, $ready->status, (string) $ready->failure_category);
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertFalse(DB::table('phr_documents')->where('id', $document)->exists());
        Storage::disk(PhrDocument::STORAGE_DISK)->assertMissing($path);
    }

    /**
     * A backup admitted after the purge listed the patient's record and before its turn: the
     * purge re-reads the patient's backups under the patient lock and leaves the record.
     */
    public function test_a_backup_admitted_after_the_record_was_listed_holds_it(): void
    {
        $condition = $this->record('conditions', now()->subDays(31));
        $admitted = false;
        DB::listen(function (QueryExecuted $query) use (&$admitted): void {
            if (! $admitted && str_starts_with(self::unquoted($query->sql), 'select phr_conditions.id, phr_conditions.patient_id from phr_conditions')) {
                $admitted = true;
                DB::table('phr_native_backups')->insert([
                    'patient_id' => $this->patient->id, 'requested_by_user_id' => $this->owner->id, 'status' => PhrNativeBackup::STATUS_PROCESSING,
                    'schema_version' => 1, 'storage_disk' => 'phr_exports', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $this->assertTrue($admitted);
        $this->assertTrue(DB::table('phr_conditions')->where('id', $condition)->exists());
        $this->assertSame(0, DB::table('phr_purged_records')->count());
    }

    /**
     * A standing fill that listed a purged document among its evidence moves (#478), so a
     * client syncing with changes.list from before the purge reads it again, without the
     * document. A fill whose evidence the purge did not touch does not move.
     */
    public function test_a_fill_whose_document_evidence_is_purged_appears_in_changes_list(): void
    {
        $this->configurePassportKeys();
        $fill = $this->record('medication-fills', null);
        $untouched = $this->record('medication-fills', null);
        $document = $this->record('documents', now()->subDays(31));
        $this->evidence($fill, ['document_id' => $document, 'source_kind' => 'receipt']);
        $this->evidence($untouched, ['source_kind' => 'label']);
        $client = Client::query()->create([
            'name' => 'Synthetic Assistant', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
        ]);
        Passport::actingAs($this->owner, [AgentApiScopes::CLINICAL_READ], 'api', $client);
        $fillUrl = "/api/v1/patients/{$this->patient->id}/medication-fills/{$fill}";
        $this->assertSame([$document], $this->getJson($fillUrl)->assertOk()->json('data.evidence_document_ids'));
        $since = now()->subMinute()->toIso8601String();
        $changes = fn (): array => $this->getJson("/api/v1/patients/{$this->patient->id}/changes?".http_build_query([
            'resource_type' => ['medication-fills'], 'updated_after' => $since,
        ]))->assertOk()->json('data');
        $this->assertSame([], $changes());

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $this->assertFalse(DB::table('phr_documents')->where('id', $document)->exists());
        $this->assertSame([[$fill, 'upsert']], array_map(static fn (array $change): array => [$change['id'], $change['change_type']], $changes()));
        $this->assertSame([], $this->getJson($fillUrl)->assertOk()->json('data.evidence_document_ids'));
    }

    /**
     * A standing EOB read from a document that was deleted, backed up, and then purged: the
     * purge cleared its source and moved its updated_at, which nobody edited (#480). The older
     * backup restores without a conflict, and the EOB keeps no link to the purged document.
     */
    public function test_a_backup_restores_over_an_eob_whose_source_document_was_purged_since(): void
    {
        $document = $this->record('documents', now()->subDays(31));
        $eob = $this->record('eobs', null);
        DB::table('phr_eobs')->where('id', $eob)->update(['source_document_id' => $document]);
        $archive = $this->archiveCopy();
        $this->travel(1)->hours();
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertNull(DB::table('phr_eobs')->where('id', $eob)->value('source_document_id'));
        $touched = (string) DB::table('phr_eobs')->where('id', $eob)->value('updated_at');

        $attempt = $this->restoreArchive($archive);

        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_eobs']);
        $this->assertSame(1, $attempt->plan_counts_json['purged'], 'The purged document is not recreated.');
        $this->assertSame([$eob], DB::table('phr_eobs')->where('patient_id', $this->patient->id)->pluck('id')->map(static fn ($id): int => (int) $id)->all());
        $this->assertNull(DB::table('phr_eobs')->where('id', $eob)->value('source_document_id'), 'The link to the purged document stays cleared.');
        $this->assertSame($touched, (string) DB::table('phr_eobs')->where('id', $eob)->value('updated_at'));
        $this->assertSame(0, DB::table('phr_documents')->where('patient_id', $this->patient->id)->count());
    }

    /**
     * The same for a fill that listed a purged document among its evidence (#480): the fill
     * moved, but its content is the backup's, so it restores without a conflict, and the
     * evidence that existed only for the purged document is not brought back.
     */
    public function test_a_backup_restores_over_a_fill_whose_document_evidence_was_purged_since(): void
    {
        $fill = $this->record('medication-fills', null);
        $first = $this->record('documents', now()->subDays(32));
        $second = $this->record('documents', now()->subDays(31));
        $this->evidence($fill, ['document_id' => $first, 'source_kind' => 'receipt']);
        $this->evidence($fill, ['document_id' => $second, 'source_kind' => 'label']);
        $this->evidence($fill, ['source_kind' => 'statement']);
        $archive = $this->archiveCopy();
        $this->travel(1)->hours();
        // Two runs, so the fill moves twice: each purge's change is discounted in turn.
        app(PhrDeletedRecordPurger::class)->run(limit: 1);
        $this->travel(1)->hours();
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertSame(2, DB::table('phr_purged_records')->where('resource_type', 'documents')->count());
        $this->assertSame(1, DB::table('phr_medication_fill_evidence')->where('fill_id', $fill)->count());

        $attempt = $this->restoreArchive($archive);

        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_medication_fills']);
        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_medication_fill_evidence']);
        $this->assertSame(4, $attempt->plan_counts_json['purged'], 'Both documents and the evidence that existed only for them.');
        $this->assertSame(['statement'], DB::table('phr_medication_fill_evidence')->where('fill_id', $fill)->pluck('source_kind')->all());
    }

    /** A plan's line that was the purged medication goes with it: a backup from before does not bring back an empty one. */
    public function test_a_goal_plan_line_of_a_purged_medication_is_not_restored(): void
    {
        $medication = $this->record('medications', now()->subDays(31));
        $goal = (int) DB::table('phr_goals')->insertGetId([
            'patient_id' => $this->patient->id, 'measure' => 'weight', 'name' => 'Weight', 'unit' => 'lb', 'direction' => 'under', 'target_high' => 160,
            'set_on' => '2026-01-05', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([['medication_id' => $medication, 'body' => null], ['medication_id' => null, 'body' => 'Synthetic walk']] as $position => $item) {
            DB::table('phr_goal_plan_items')->insert([...$item, 'patient_id' => $this->patient->id, 'goal_id' => $goal, 'position' => $position, 'created_at' => now(), 'updated_at' => now()]);
        }
        $archive = $this->archiveCopy();
        $this->travel(1)->hours();
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $attempt = $this->restoreArchive($archive);

        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_goals']);
        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_goal_plan_items']);
        $this->assertSame(['Synthetic walk'], DB::table('phr_goal_plan_items')->pluck('body')->all());
    }

    /**
     * A backup taken between two purges that both moved a fill holds the fill as the first
     * purge left it: the restore matches it one step back through the purge's moves, not
     * only at the start of the run (#481 review).
     */
    /**
     * A fill evidence row that names a claim line as well as a purged document stays, without
     * the document (its key clears it). The fill still lost a document from
     * evidence_document_ids, so it moves and appears in changes.list, and the move is on
     * record, so a backup taken before the purge restores over it without a conflict (#496).
     */
    public function test_a_fill_whose_claim_line_evidence_names_a_purged_document_moves_and_restores(): void
    {
        $this->configurePassportKeys();
        $fill = $this->record('medication-fills', null);
        $eob = $this->record('eobs', null);
        $line = DB::table('phr_eob_lines')->insertGetId(['eob_id' => $eob, 'patient_id' => $this->patient->id, 'line_number' => 1, 'procedure_code' => '99213']);
        $document = $this->record('documents', now()->subDays(31));
        $this->evidence($fill, ['document_id' => $document, 'eob_line_id' => $line, 'source_kind' => 'eob']);
        $archive = $this->archiveCopy();
        $client = Client::query()->create([
            'name' => 'Synthetic Assistant', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
        ]);
        Passport::actingAs($this->owner, [AgentApiScopes::CLINICAL_READ], 'api', $client);
        $fillUrl = "/api/v1/patients/{$this->patient->id}/medication-fills/{$fill}";
        $this->assertSame([$document], $this->getJson($fillUrl)->assertOk()->json('data.evidence_document_ids'));
        $since = now()->subMinute()->toIso8601String();
        $changes = fn (): array => $this->getJson("/api/v1/patients/{$this->patient->id}/changes?".http_build_query([
            'resource_type' => ['medication-fills'], 'updated_after' => $since,
        ]))->assertOk()->json('data');
        $this->assertSame([], $changes());
        $this->travel(1)->hours();

        $this->artisan('phr:deleted-records:purge')->assertSuccessful();

        $this->assertFalse(DB::table('phr_documents')->where('id', $document)->exists());
        $kept = DB::table('phr_medication_fill_evidence')->where('fill_id', $fill)->get();
        $this->assertCount(1, $kept, 'The row that names a claim line stays');
        $this->assertSame([null, $line], [$kept[0]->document_id, (int) $kept[0]->eob_line_id], 'without the document.');
        $this->assertSame(now()->toDateTimeString(), Carbon::parse(DB::table('phr_medication_fills')->where('id', $fill)->value('updated_at'))->toDateTimeString());
        $this->assertTrue(DB::table('phr_purge_touches')->where(['record_table' => 'phr_medication_fills', 'record_id' => $fill, 'purged_record_id' => $document])->exists());
        $this->assertSame([[$fill, 'upsert']], array_map(static fn (array $change): array => [$change['id'], $change['change_type']], $changes()));
        $this->assertSame([], $this->getJson($fillUrl)->assertOk()->json('data.evidence_document_ids'));

        $attempt = $this->restoreArchive($archive);

        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_medication_fills']);
        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_medication_fill_evidence']);
        $this->assertSame(1, $attempt->plan_counts_json['purged'], 'The purged document is not recreated.');
        $this->assertNull(DB::table('phr_medication_fill_evidence')->where('fill_id', $fill)->value('document_id'));
    }

    /**
     * An addendum link a person repointed, after the backup, to a document no backup has
     * seen yet cannot be the archived link: the restore reports it as a conflict, and only as
     * one, rather than as current data missing its identity (#496). Only the link is blocked.
     */
    public function test_an_addendum_repointed_to_a_newer_document_is_reported_only_as_a_conflict(): void
    {
        $original = $this->record('documents', null);
        $addendum = $this->record('documents', null);
        $other = $this->record('documents', null);
        DB::table('phr_document_relations')->insert(['patient_id' => $this->patient->id, 'document_id' => $addendum, 'related_document_id' => $original, 'relation' => 'appends', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('phr_document_relations')->insert(['patient_id' => $this->patient->id, 'document_id' => $other, 'related_document_id' => $original, 'relation' => 'appends', 'created_at' => now(), 'updated_at' => now()]);
        $archive = $this->archiveCopy();
        $this->travel(1)->hours();
        $newer = $this->record('documents', null);
        DB::table('phr_document_relations')->where('document_id', $addendum)->update(['related_document_id' => $newer, 'updated_at' => now()]);

        $service = app(PhrNativeRestoreService::class);
        $attempt = $service->preview($service->createPreview(new UploadedFile($archive, 'synthetic-native.zip', 'application/zip', null, true), (int) $this->owner->id, false));
        @unlink($archive);

        $this->assertSame(['record_conflict'], $attempt->plan_counts_json['blockers']);
        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 1], $attempt->plan_counts_json['tables']['phr_document_relations'], 'Only the repointed link is blocked.');
        $this->assertSame(['create' => 0, 'skip' => 3, 'block' => 0], $attempt->plan_counts_json['tables']['phr_documents']);
    }

    public function test_a_backup_taken_between_two_purges_restores_over_a_fill_both_moved(): void
    {
        $fill = $this->record('medication-fills', null);
        $first = $this->record('documents', now()->subDays(32));
        $second = $this->record('documents', now()->subDays(31));
        $this->evidence($fill, ['document_id' => $first, 'source_kind' => 'receipt']);
        $this->evidence($fill, ['document_id' => $second, 'source_kind' => 'label']);
        $this->evidence($fill, ['source_kind' => 'statement']);
        $this->travel(1)->hours();
        app(PhrDeletedRecordPurger::class)->run(limit: 1);
        $this->assertSame(1, DB::table('phr_purged_records')->where('resource_type', 'documents')->count());
        $archive = $this->archiveCopy();
        $this->travel(1)->hours();
        $this->artisan('phr:deleted-records:purge')->assertSuccessful();
        $this->assertSame(2, DB::table('phr_purged_records')->where('resource_type', 'documents')->count());

        $attempt = $this->restoreArchive($archive);

        $this->assertSame(['create' => 0, 'skip' => 1, 'block' => 0], $attempt->plan_counts_json['tables']['phr_medication_fills']);
        $this->assertSame(['statement'], DB::table('phr_medication_fill_evidence')->where('fill_id', $fill)->pluck('source_kind')->all());
    }

    /**
     * Each purge transaction reads the patient under its lock before anything else, and the
     * rows it moves under theirs (#482). On MariaDB the first plain read fixes a REPEATABLE
     * READ snapshot, so a plain read first, or a plain read of a moved row, could record an
     * updated_at another purge had already moved. SQLite has no such snapshot, so the reads
     * are checked as built.
     */
    public function test_a_purge_takes_the_patient_lock_first_and_reads_the_rows_it_moves_with_locking_reads(): void
    {
        $this->assertTrue(PhrDeletedRecordPurger::touchedRowsQuery('phr_eobs', [1], 1)->lock);
        $this->assertTrue(PhrDeletedRecordPurger::touchedRowsQuery('phr_medication_fills', [1], 1, standingOnly: true)->lock);
        $source = (string) file_get_contents(app_path('Services/PHR/Records/PhrDeletedRecordPurger.php'));
        $this->assertStringContainsString('PhrPatient::query()->whereKey($patientId)->lockForUpdate()->first()', $source);

        $fill = $this->record('medication-fills', null);
        $document = $this->record('documents', now()->subDays(31));
        $this->evidence($fill, ['document_id' => $document, 'source_kind' => 'receipt']);
        $this->evidence($fill, ['source_kind' => 'statement']);
        // The test's own transaction wraps the run, so each purge transaction is a savepoint.
        $firstReads = [];
        $opened = false;
        Event::listen(TransactionBeginning::class, static function () use (&$opened): void {
            $opened = true;
        });
        DB::listen(static function (QueryExecuted $query) use (&$firstReads, &$opened): void {
            if ($opened) {
                $opened = false;
                $firstReads[] = $query->sql;
            }
        });

        app(PhrDeletedRecordPurger::class)->run();

        $this->assertSame(1, DB::table('phr_purged_records')->where('resource_type', 'documents')->count());
        $this->assertNotEmpty($firstReads);
        foreach ($firstReads as $sql) {
            $this->assertMatchesRegularExpression('/^select .* from [`"]?phr_patients[`"]? where/i', $sql);
        }
    }

    /**
     * A purge's change is discounted only as the purge left the row (#480): an EOB a person
     * changed after the backup still conflicts, whether the edit came before the purge or
     * after it, and so does one whose source a person removed before the document was purged.
     */
    public function test_an_eob_edited_since_the_backup_still_conflicts_after_its_source_is_purged(): void
    {
        $edits = [
            'edited before the purge' => ['before', ['claim_type' => 'pharmacy']],
            'edited after the purge' => ['after', ['claim_type' => 'pharmacy']],
            'unlinked by a person before the purge' => ['before', ['source_document_id' => null]],
        ];
        foreach ($edits as $case => [$when, $change]) {
            $document = $this->record('documents', now()->subDays(31));
            $eob = $this->record('eobs', null);
            DB::table('phr_eobs')->where('id', $eob)->update(['source_document_id' => $document]);
            $archive = $this->archiveCopy();
            $this->travel(1)->hours();
            $edit = static fn () => DB::table('phr_eobs')->where('id', $eob)->update([...$change, 'updated_at' => now()]);
            if ($when === 'before') {
                $edit();
                $this->travel(1)->minutes();
            }
            $this->artisan('phr:deleted-records:purge')->assertSuccessful();
            $this->assertFalse(DB::table('phr_documents')->where('id', $document)->exists(), $case);
            if ($when === 'after') {
                $this->travel(1)->minutes();
                $edit();
            }

            $service = app(PhrNativeRestoreService::class);
            $attempt = $service->preview($service->createPreview(new UploadedFile($archive, 'synthetic-native.zip', 'application/zip', null, true), (int) $this->owner->id, false));
            @unlink($archive);
            $this->assertContains('record_conflict', $attempt->plan_counts_json['blockers'], "An EOB {$case}.");
            $this->assertSame(1, $attempt->plan_counts_json['tables']['phr_eobs']['block'], "An EOB {$case}.");
            // Out of the next case's way: its backup holds only its own EOB.
            DB::table('phr_eobs')->where('id', $eob)->delete();
            $attempt->delete();
        }
    }

    /**
     * A deletion's identity (#476) is part of the record: a native backup carries it, and a
     * log restored from one still knows which entries went with its delete.
     */
    public function test_a_deletion_identity_round_trips_through_a_native_backup(): void
    {
        $log = $this->record('health-logs', null);
        $alone = $this->entry($log, null);
        $with = $this->entry($log, null);
        PhrHealthLogEntry::query()->findOrFail($alone)->delete();
        PhrHealthLog::query()->findOrFail($log)->delete();
        $deletion = (string) DB::table('phr_health_logs')->where('id', $log)->value('deletion_id');
        $this->assertTrue(Str::isUuid($deletion));
        $this->assertSame($deletion, DB::table('phr_health_log_entries')->where('id', $with)->value('deletion_id'));
        $this->assertNotSame($deletion, DB::table('phr_health_log_entries')->where('id', $alone)->value('deletion_id'));
        $archive = $this->archiveCopy();
        // The rows are lost; their identities stay, so the restore recreates them.
        DB::table('phr_health_log_entries')->where('health_log_id', $log)->delete();
        DB::table('phr_health_logs')->where('id', $log)->delete();

        $this->restoreArchive($archive);

        $newLog = (int) DB::table('phr_health_logs')->where('patient_id', $this->patient->id)->value('id');
        $this->assertSame($deletion, DB::table('phr_health_logs')->where('id', $newLog)->value('deletion_id'));
        $newWith = (int) DB::table('phr_health_log_entries')->where('health_log_id', $newLog)->where('deletion_id', $deletion)->value('id');
        $this->assertGreaterThan(0, $newWith);
        $this->restore('health-logs', $newLog)->assertOk()->assertJsonPath('restored_with', [['resource_type' => 'health-log-entries', 'id' => $newWith]]);
        $this->assertSame(1, DB::table('phr_health_log_entries')->where('health_log_id', $newLog)->whereNotNull('deleted_at')->count(), 'The entry deleted on its own stays deleted.');
    }

    /** Preview and apply an archive for the owner, asserting it completes unblocked. */
    private function restoreArchive(string $archive): PhrNativeRestoreAttempt
    {
        $service = app(PhrNativeRestoreService::class);
        $attempt = $service->preview($service->createPreview(new UploadedFile($archive, 'synthetic-native.zip', 'application/zip', null, true), (int) $this->owner->id, false));
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame([], $attempt->plan_counts_json['blockers']);
        $attempt->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING]);
        $service->apply($attempt->refresh());
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status, (string) $attempt->failure_category);
        @unlink($archive);

        return $attempt;
    }

    /** A statement as every driver writes it, whatever its identifier quotes. */
    private static function unquoted(string $sql): string
    {
        return str_replace(['"', '`'], '', $sql);
    }

    /**
     * A minimal record of the type, soft-deleted at $deletedAt (or standing), written
     * without model events.
     */
    private function record(string $type, ?Carbon $deletedAt, ?PhrPatient $patient = null): int
    {
        $patient ??= $this->patient;
        $n = ++$this->sequence;
        $base = ['patient_id' => $patient->id, 'user_id' => $this->owner->id, 'created_at' => now()->subDays(60), 'updated_at' => $deletedAt ?? now()->subDays(60), 'deleted_at' => $deletedAt];
        $review = ['review_status' => PhrReviewStatus::CONFIRMED];
        $row = match ($type) {
            'allergies' => [...$base, ...$review, 'substance' => "Synthetic substance {$n}"],
            'conditions' => [...$base, ...$review, 'name' => "Synthetic condition {$n}"],
            'immunizations' => [...$base, ...$review, 'vaccine_name' => "Synthetic vaccine {$n}"],
            'lab-results' => [...$base, ...$review, 'analyte' => "Synthetic analyte {$n}"],
            'vitals' => [...$base, ...$review, 'vital_name' => 'Heart Rate'],
            'procedures' => [...$base, ...$review, 'name' => "Synthetic procedure {$n}"],
            'episodes' => [...$base, ...$review, 'title' => "Synthetic episode {$n}"],
            'office-visits' => [...$base, ...$review, 'visit_date' => '2026-01-15'],
            'medications' => [...$base, ...$review, 'name' => "Synthetic medication {$n}", 'status' => 'active'],
            'medication-fills' => [...$base, ...$review, 'filled_on' => '2026-01-15', 'quantity' => '30'],
            'eobs' => [...$base, ...$review, 'import_source' => 'synthetic', 'external_id' => "eob-{$n}", 'claim_type' => 'medical'],
            'health-logs' => [...$base, 'name' => "Synthetic log {$n}", 'kind' => 'custom', 'name_reserved' => $deletedAt === null ? true : null],
            'documents' => [...$base, ...$this->storedFile($patient, $n)],
            default => null,
        };
        if ($type === 'health-log-entries') {
            return $this->entry($this->record('health-logs', $deletedAt, $patient), $deletedAt);
        }
        if ($type === 'medication-transitions') {
            return $this->transition($this->record('office-visits', null, $patient), $this->record('medications', null, $patient), $deletedAt);
        }

        return (int) DB::table(PhrDeletedRecordPurger::table($type))->insertGetId($row);
    }

    /** @return array<string, mixed> */
    private function storedFile(PhrPatient $patient, int $n): array
    {
        $bytes = "%PDF-1.4 synthetic purge document {$n}";
        $path = "patients/{$patient->id}/documents/".Str::uuid()->toString().'/document.bin';
        Storage::disk(PhrDocument::STORAGE_DISK)->put($path, $bytes);

        return [
            'title' => "Synthetic document {$n}", 'document_type' => 'other', 'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => $path,
            'mime_type' => 'application/pdf', 'byte_size' => strlen($bytes), 'file_hash' => hash('sha256', $bytes), 'source' => 'manual_upload',
            'review_status' => PhrReviewStatus::CONFIRMED,
        ];
    }

    private function entry(int $logId, ?Carbon $deletedAt): int
    {
        return (int) DB::table('phr_health_log_entries')->insertGetId([
            'health_log_id' => $logId, 'patient_id' => DB::table('phr_health_logs')->where('id', $logId)->value('patient_id'), 'user_id' => $this->owner->id,
            'occurred_at' => '2026-05-01 09:30:00', 'title' => 'Synthetic entry', 'created_at' => now()->subDays(60), 'updated_at' => now()->subDays(60), 'deleted_at' => $deletedAt,
        ]);
    }

    private function transition(int $visitId, int $medicationId, ?Carbon $deletedAt): int
    {
        return (int) DB::table('phr_medication_transitions')->insertGetId([
            'patient_id' => DB::table('phr_office_visits')->where('id', $visitId)->value('patient_id'), 'user_id' => $this->owner->id,
            'office_visit_id' => $visitId, 'home_medication_id' => $medicationId, 'phase' => 'admission', 'action' => 'held',
            'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => now()->subDays(60), 'updated_at' => now()->subDays(60), 'deleted_at' => $deletedAt,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function evidence(int $fillId, array $attributes): void
    {
        DB::table('phr_medication_fill_evidence')->insert([
            'patient_id' => $this->patient->id, 'fill_id' => $fillId, 'evidence_key' => Str::random(40), 'created_at' => now(), 'updated_at' => now(), ...$attributes,
        ]);
    }

    /**
     * @param  array<string, array<string, int>>  $records
     * @param  list<string>  $ages
     * @return array<string, list<array<string, mixed>>>
     */
    private function rowsOf(array $records, array $ages): array
    {
        $rows = [];
        foreach ($records as $type => $ids) {
            foreach ($ages as $age) {
                $rows[$type][] = (array) DB::table(PhrDeletedRecordPurger::table($type))->where('id', $ids[$age])->first();
            }
        }

        return $rows;
    }

    /** @return TestResponse<Response> */
    private function restore(string $type, int $id): TestResponse
    {
        return $this->actingAs($this->owner)->postJson("/api/phr/patients/{$this->patient->id}/deleted-records/{$type}/{$id}/restore", []);
    }

    private function patientFor(User $owner): PhrPatient
    {
        $patient = PhrPatient::query()->create(['owner_user_id' => $owner->id, 'display_name' => 'Synthetic Purge Patient', 'relationship' => 'self', 'birth_date' => '2000-01-01', 'sex_at_birth' => 'unknown']);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id, 'user_id' => $owner->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $owner->id, 'granted_at' => now(),
        ]);

        return $patient;
    }

    private function archiveCopy(): string
    {
        $backups = app(PhrNativeBackupService::class);
        $backup = $backups->generate($backups->createQueuedBackup($this->patient, (int) $this->owner->id));
        $copy = tempnam(sys_get_temp_dir(), 'phr-purge-test-');
        $this->assertIsString($copy);
        $this->assertTrue(copy(Storage::disk('phr_exports')->path((string) $backup->storage_path), $copy));

        return $copy;
    }
}

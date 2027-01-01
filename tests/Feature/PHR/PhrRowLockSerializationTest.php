<?php

namespace Tests\Feature\PHR;

use App\Models\PhrAllergy;
use App\Models\PhrCondition;
use App\Models\PhrDocument;
use App\Models\PhrDocumentRelation;
use App\Models\PhrEob;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrNativeRestoreAttempt;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\PhrReminderState;
use App\Models\PhrRespiratoryEvent;
use App\Models\PhrSinusEventFeedback;
use App\Models\User;
use App\Services\PHR\Documents\PhrDocumentRelations;
use App\Services\PHR\Goals\PhrGoalService;
use App\Services\PHR\Import\PhrImportModelUpserter;
use App\Services\PHR\Import\PhrStructuredDataImporter;
use App\Services\PHR\NativeBackup\NativeRestoreException;
use App\Services\PHR\NativeBackup\PhrNativeBackupService;
use App\Services\PHR\NativeBackup\PhrNativeRestoreService;
use App\Services\PHR\Records\PhrDeletedRecordPurger;
use App\Services\PHR\Reminders\PhrReminderService;
use App\Services\PHR\Respiratory\PhrRespiratoryEventService;
use App\Services\PHR\Respiratory\PhrSinusEventFeedbackService;
use App\Services\PHR\Review\ClinicalReviewDecisions;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use App\Support\PHR\PhrReviewStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\Support\Database\UsesSecondConnection;
use Tests\TestCase;

/**
 * Row locks held by one session make another session's write wait (#488). Each test pauses
 * a write's transaction on the first connection right after it takes its lock, runs the
 * competing write on a second connection, and checks that it waited and was refused, then
 * that the two writes end in consistent rows. PhrConcurrentWriteTest covers the re-read on
 * every driver; these need real row locks, so they run on MariaDB and PostgreSQL only.
 */
final class PhrRowLockSerializationTest extends TestCase
{
    use UsesSecondConnection;

    private User $owner;

    private PhrPatient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake(PhrDocument::STORAGE_DISK);
        Storage::fake('phr_dicom');
        Storage::fake('phr_exports');
        config(['phr.deleted_record_retention_days' => 30]);
        $this->owner = $this->createUser();
        $this->patient = PhrPatient::query()->create([
            'owner_user_id' => $this->owner->id, 'display_name' => 'Synthetic Lock Patient', 'relationship' => 'self',
            'birth_date' => '2000-01-01', 'sex_at_birth' => 'unknown',
        ]);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $this->owner->id, 'granted_at' => now(),
        ]);
    }

    /**
     * The purge holds the patient (its transaction's first read) while it removes a record,
     * so a native restore of that patient confirmed meanwhile waits at the patient's row and
     * fails rather than planning against rows the purge is changing. The purge then
     * finishes, and a restore of the same backup does not bring the record back.
     */
    public function test_a_purge_holds_the_patient_so_a_native_restore_of_it_waits(): void
    {
        $standing = $this->condition(null);
        $due = $this->condition(now()->subDays(20));
        $archive = $this->archive();
        $this->travel(15)->days();
        $attempt = $this->preview($archive);
        // Not yet confirmed when the purge reads the patient's restores.
        $attempt->update(['expires_at' => now()->subMinute()]);

        $restore = null;
        $pause = $this->pauseAfter(self::reads('phr_patients'), function () use ($attempt, &$restore): void {
            $restore = $this->runOnSecondConnection(static function () use ($attempt): void {
                // Confirmed and started while the purge holds the patient.
                $confirmed = PhrNativeRestoreAttempt::query()->findOrFail($attempt->id);
                $confirmed->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING, 'expires_at' => now()->addDay()]);
                app(PhrNativeRestoreService::class)->apply($confirmed);
            });
        });

        $counts = app(PhrDeletedRecordPurger::class)->run(patientId: $this->patient->id);

        $this->assertPaused($pause);
        $this->assertInstanceOf(NativeRestoreException::class, $restore?->error, 'The restore cannot complete while the purge holds the patient.');
        $this->assertGreaterThanOrEqual(0.9, $restore->seconds, 'The restore waited for the patient.');
        $this->assertTrue($restore->ran('/^select .* from "users" where .* for update$/'), 'The restore reached its patient lock.');
        $this->assertFalse($restore->ran('/^select .* from "phr_patients" where .* for update$/'), 'The restore never held the patient.');
        $this->assertSame(['status' => PhrNativeRestoreAttempt::STATUS_FAILED, 'failure_category' => 'internal_error'], $attempt->refresh()->only(['status', 'failure_category']));
        $this->assertSame(1, $counts['conditions']['purged']);
        $this->assertSame([$standing], $this->conditionIds());
        $this->assertTrue(DB::table('phr_purged_records')->where(['resource_type' => 'conditions', 'record_id' => $due])->exists());

        $again = $this->preview($archive);
        $again->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING]);
        app(PhrNativeRestoreService::class)->apply($again->refresh());
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $again->refresh()->status, (string) $again->failure_category);
        $this->assertSame(1, $again->plan_counts_json['purged']);
        $this->assertSame([$standing], $this->conditionIds(), 'The purged record is not brought back.');
    }

    /**
     * A native restore holds the patient while it writes, so the purge's first statement,
     * the patient's lock, waits for it. The restore completes, and its records are then
     * purged as they stand.
     */
    public function test_a_native_restore_holds_the_patient_so_the_purge_waits(): void
    {
        $standing = $this->condition(null);
        $due = $this->condition(now()->subDays(20));
        $archive = $this->archive();
        $this->travel(15)->days();
        $attempt = $this->preview($archive);
        $attempt->update(['status' => PhrNativeRestoreAttempt::STATUS_PENDING]);

        $purge = null;
        $pause = $this->pauseAfter(self::reads('phr_patients'), function () use (&$purge): void {
            $purge = $this->runOnSecondConnection(fn () => DB::transaction(
                // The statement PhrDeletedRecordPurger::purgeOne() begins its transaction with.
                fn () => PhrPatient::query()->whereKey($this->patient->id)->lockForUpdate()->first(),
            ));
        });

        app(PhrNativeRestoreService::class)->apply($attempt->refresh());

        $this->assertPaused($pause);
        $this->assertWaitedForLock($purge, 'The purge cannot take the patient while a restore holds it.');
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_COMPLETED, $attempt->refresh()->status, (string) $attempt->failure_category);
        $counts = $this->runOnSecondConnection(fn () => app(PhrDeletedRecordPurger::class)->run(patientId: $this->patient->id));
        $this->assertNull($counts->error);
        $this->assertSame([$standing], $this->conditionIds());
        $this->assertTrue(DB::table('phr_purged_records')->where(['resource_type' => 'conditions', 'record_id' => $due])->exists());
    }

    /**
     * Two links between the same two documents, each the other way round: the second waits
     * for the patient lock the first holds, and once the first commits it sees the link
     * and is refused, so the two cannot close a loop between them.
     */
    public function test_two_document_links_of_one_patient_take_turns_and_cannot_close_a_loop(): void
    {
        $first = $this->document('Synthetic note A', null);
        $second = $this->document('Synthetic note B', null);
        $link = fn (int $from, int $to) => app(PhrDocumentRelations::class)->set(PhrDocument::query()->findOrFail($from), ['document_id' => $to, 'relation' => 'appends']);

        $other = null;
        $pause = $this->pauseAfter(self::reads('phr_patients'), function () use ($link, $first, $second, &$other): void {
            $other = $this->runOnSecondConnection(fn () => $link($second, $first));
        });

        $this->assertTrue($link($first, $second));

        $this->assertPaused($pause);
        $this->assertWaitedForLock($other, 'The second link cannot walk the chain while the first holds the patient.');
        $retry = $this->runOnSecondConnection(fn () => $link($second, $first));
        $this->assertInstanceOf(UnprocessableEntityHttpException::class, $retry->error, 'Once the first link commits, the second would close a loop.');
        $this->assertSame([[$first, $second]], PhrDocumentRelation::query()->where('patient_id', $this->patient->id)->get()
            ->map(static fn (PhrDocumentRelation $relation): array => [(int) $relation->document_id, (int) $relation->related_document_id])->all());
    }

    /**
     * A person's review holds the record it decides on, so an import's edit of the same
     * record waits. The edit then lands on the reviewed record and reopens its review: the
     * confirmation was of the content before it.
     */
    public function test_a_review_holds_the_record_so_an_edit_waits_and_then_reopens_it(): void
    {
        [$allergy, $identity] = $this->allergy();
        $version = app(AgentClinicalRecordVersion::class)->for(PhrAllergy::query()->findOrFail($allergy));
        $edit = fn () => app(PhrImportModelUpserter::class)->upsert(PhrAllergy::class, [...$identity, 'substance' => 'Synthetic tree pollen'], PhrReviewStatus::PENDING);

        $waiting = null;
        $pause = $this->pauseAfter(self::reads('phr_allergies'), function () use ($edit, &$waiting): void {
            $waiting = $this->runOnSecondConnection($edit);
        });

        $this->actingAs($this->owner)->patchJson("/api/phr/patients/{$this->patient->id}/allergies/{$allergy}/review", [
            'review_status' => PhrReviewStatus::CONFIRMED, 'version' => $version,
        ])->assertOk()->assertJsonPath('allergy.review_status', PhrReviewStatus::CONFIRMED);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'An edit cannot pass a review that holds the record.');
        $this->assertSame(['substance' => 'Synthetic pollen', 'review_status' => PhrReviewStatus::CONFIRMED], PhrAllergy::query()->findOrFail($allergy)->only(['substance', 'review_status']));
        $this->assertNull($this->runOnSecondConnection($edit)->error);
        $this->assertSame(['substance' => 'Synthetic tree pollen', 'review_status' => PhrReviewStatus::PENDING], PhrAllergy::query()->findOrFail($allergy)->only(['substance', 'review_status']));
    }

    /**
     * An import's edit holds the record it changes, so a person's review of the version they
     * saw waits, and once the edit commits the review is refused: it was of the old content.
     */
    public function test_an_edit_holds_the_record_so_a_review_waits_and_is_then_refused(): void
    {
        [$allergy, $identity] = $this->allergy();
        $version = app(AgentClinicalRecordVersion::class)->for(PhrAllergy::query()->findOrFail($allergy));
        $review = fn () => app(ClinicalReviewDecisions::class)->batch(PhrPatient::query()->findOrFail($this->patient->id), [
            ['segment' => 'allergies', 'id' => $allergy, 'version' => $version],
        ], PhrReviewStatus::CONFIRMED);

        $waiting = null;
        $pause = $this->pauseAfter(self::reads('phr_allergies'), function () use ($review, &$waiting): void {
            $waiting = $this->runOnSecondConnection($review);
        });

        app(PhrImportModelUpserter::class)->upsert(PhrAllergy::class, [...$identity, 'substance' => 'Synthetic tree pollen'], PhrReviewStatus::PENDING);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'A review cannot pass an edit that holds the record.');
        $retry = $this->runOnSecondConnection($review);
        $this->assertNull($retry->error);
        $this->assertSame([], $retry->result['done']);
        $this->assertCount(1, $retry->result['failed'], 'The review was of the content before the edit.');
        $this->assertSame(['substance' => 'Synthetic tree pollen', 'review_status' => PhrReviewStatus::PENDING], PhrAllergy::query()->findOrFail($allergy)->only(['substance', 'review_status']));
    }

    /**
     * An import told that its source withdrew a record holds the record while it says so, so a
     * person's review of the version they saw waits, and is then refused.
     */
    public function test_a_withdrawal_holds_the_record_so_a_review_waits_and_is_then_refused(): void
    {
        [$allergy, $identity] = $this->allergy();
        $version = app(AgentClinicalRecordVersion::class)->for(PhrAllergy::query()->findOrFail($allergy));
        $review = fn () => app(ClinicalReviewDecisions::class)->batch(PhrPatient::query()->findOrFail($this->patient->id), [
            ['segment' => 'allergies', 'id' => $allergy, 'version' => $version],
        ], PhrReviewStatus::REJECTED);

        $waiting = null;
        $pause = $this->pauseAfter(self::reads('phr_allergies'), function () use ($review, &$waiting): void {
            $waiting = $this->runOnSecondConnection($review);
        });

        app(PhrImportModelUpserter::class)->amendStored(PhrAllergy::class, $this->patient->id, $identity['import_source'], $identity['external_id'], static fn (): array => ['notes' => 'Synthetic withdrawal']);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'A review cannot pass a withdrawal that holds the record.');
        $retry = $this->runOnSecondConnection($review);
        $this->assertNull($retry->error);
        $this->assertCount(1, $retry->result['failed'], 'The review was of the record before the withdrawal.');
        $this->assertSame(['notes' => 'Synthetic withdrawal', 'review_status' => PhrReviewStatus::PENDING], PhrAllergy::query()->findOrFail($allergy)->only(['notes', 'review_status']));
    }

    /**
     * Saying which test a lab series is holds each result from when it is checked, so an edit
     * that makes one another test waits rather than taking the code meant for the old one, and
     * once the choice commits that edit clears the code with the name it replaces.
     */
    public function test_choosing_a_lab_test_holds_the_results_so_an_edit_of_one_waits(): void
    {
        [$first, $second] = array_map(fn (string $value): int => (int) PhrLabResult::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED,
            'analyte' => 'Natrium', 'value' => $value, 'unit' => 'mmol/L', 'result_datetime' => '2026-01-01 08:00:00',
        ])->id, ['140', '141']);
        $edit = static fn () => PhrLabResult::query()->findOrFail($first)->update(['analyte' => 'Kalium']);
        $url = "/api/phr/patients/{$this->patient->id}";
        $seen = $this->actingAs($this->owner)->getJson("{$url}/lab-trends/{$first}")->assertOk()->json('series');

        $waiting = null;
        $pause = $this->pauseAfter(self::reads('phr_lab_results'), function () use ($edit, &$waiting): void {
            $waiting = $this->runOnSecondConnection($edit);
        });
        $this->patchJson("{$url}/lab-results/loinc-code", ['loinc_code' => '2951-2', 'series' => $seen, 'result_ids' => [$first, $second]])->assertNoContent();

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'An edit cannot pass a choice that holds the result.');
        $codes = static fn (): array => PhrLabResult::query()->whereKey([$first, $second])->orderBy('id')->get()->map(static fn (PhrLabResult $lab): array => [$lab->analyte, $lab->loinc_code])->all();
        $this->assertSame([['Natrium', '2951-2'], ['Natrium', '2951-2']], $codes());
        $this->assertNull($this->runOnSecondConnection($edit)->error);
        $this->assertSame([['Kalium', null], ['Natrium', '2951-2']], $codes());
    }

    /**
     * The purge moves the updated_at of a standing EOB read from a purged document, or a fill
     * that listed it as evidence, and records the move (#480). It reads those rows under their
     * locks (touchedRowsQuery), so a review of one waits rather than committing between the
     * read and the move, and the recorded move starts from the updated_at the row really had.
     * The review then goes on as for any change: an EOB's version moved, so it is refused; a
     * fill's version leaves out updated_at, which its links move too, so it is applied.
     *
     * @param  class-string<Model>  $model
     */
    #[DataProvider('touchedRecords')]
    public function test_the_purge_holds_the_rows_it_moves_so_a_review_of_one_waits(string $segment, string $table, string $model, bool $refusedAfter): void
    {
        $document = $this->document('Synthetic source', now()->subDays(31));
        $record = $table === 'phr_eobs' ? $this->eob($document) : $this->fill($document);
        $before = (string) DB::table($table)->where('id', $record)->value('updated_at');
        $version = app(AgentClinicalRecordVersion::class)->for($model::query()->findOrFail($record));
        $review = fn () => app(ClinicalReviewDecisions::class)->batch(PhrPatient::query()->findOrFail($this->patient->id), [
            ['segment' => $segment, 'id' => $record, 'version' => $version],
        ], PhrReviewStatus::CONFIRMED);

        $waiting = null;
        $pause = $this->pauseAfter(
            static fn (string $sql): bool => preg_match('/^select .* from "'.$table.'" where "patient_id" = \? and "id" in \(/', $sql) === 1,
            function () use ($review, &$waiting): void {
                $waiting = $this->runOnSecondConnection($review);
            },
        );
        $this->travel(1)->hours();

        $counts = app(PhrDeletedRecordPurger::class)->run(patientId: $this->patient->id);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'A review cannot commit between the purge reading the row and moving it.');
        $this->assertSame(1, $counts['documents']['purged']);
        $this->assertSame(PhrReviewStatus::PENDING, DB::table($table)->where('id', $record)->value('review_status'));
        $touch = DB::table('phr_purge_touches')->where(['record_table' => $table, 'record_id' => $record])->sole();
        $this->assertSame($before, (string) $touch->updated_at_before, 'The move starts from the updated_at the row had.');
        $this->assertSame((string) DB::table($table)->where('id', $record)->value('updated_at'), (string) $touch->updated_at_after);

        $retry = $this->runOnSecondConnection($review);
        $this->assertNull($retry->error);
        $this->assertCount($refusedAfter ? 1 : 0, $retry->result['failed']);
        $this->assertSame($refusedAfter ? PhrReviewStatus::PENDING : PhrReviewStatus::CONFIRMED, DB::table($table)->where('id', $record)->value('review_status'));
    }

    /**
     * Setting a goal holds the patient while it checks that the measurement has none, so a
     * second goal for it set meanwhile waits, and is then refused instead of standing beside it.
     */
    public function test_setting_a_goal_holds_the_patient_so_a_second_one_for_the_measurement_waits(): void
    {
        $patient = $this->patient->id;
        $owner = (int) $this->owner->id;
        $set = static fn (int $target) => app(PhrGoalService::class)->create(PhrPatient::query()->findOrFail($patient), $owner, [
            'measure' => 'weight', 'unit' => 'lb', 'direction' => 'under', 'target_high' => $target, 'set_on' => now()->toDateString(),
        ], CarbonImmutable::today());

        $waiting = null;
        $pause = $this->pauseAfter(self::locks('phr_patients'), function () use ($set, &$waiting): void {
            $waiting = $this->runOnSecondConnection(static fn () => $set(150));
        });
        $set(160);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'A second goal cannot be set while the first holds the patient.');
        $retry = $this->runOnSecondConnection(static fn () => $set(150));
        $this->assertInstanceOf(ValidationException::class, $retry->error);
        $this->assertSame([160.0], DB::table('phr_goals')->where('patient_id', $patient)->pluck('target_high')->map(static fn (mixed $target): float => (float) $target)->all());
    }

    public function test_a_withdrawal_holds_its_document_until_the_record_is_linked(): void
    {
        $documentId = $this->document('Synthetic withdrawal evidence', null);
        $document = PhrDocument::query()->findOrFail($documentId);
        $id = $this->condition(null);
        DB::table('phr_conditions')->where('id', $id)->update(['import_source' => 'fhir', 'external_id' => 'synthetic-withdrawn']);
        $delete = static fn () => PhrDocument::query()->findOrFail($documentId)->delete();
        $waiting = null;
        $pause = $this->pauseAfter(self::locks('phr_documents'), function () use ($delete, &$waiting): void {
            $waiting = $this->runOnSecondConnection($delete);
        });
        $importer = app(PhrStructuredDataImporter::class);
        $importer->fromDocument($document, 'fhir', fn () => $importer->amendStored(
            PhrCondition::class, $this->patient, 'fhir', 'synthetic-withdrawn', static fn () => ['notes' => 'Synthetic withdrawal'],
        ));

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'The document cannot disappear before a withdrawal is linked.');
        $this->assertDatabaseHas('phr_withdrawal_documents', ['condition_id' => $id, 'document_id' => $documentId]);
        $this->assertNull($this->runOnSecondConnection($delete)->error);
    }

    /** A plan holds the medications it names, so none is deleted between the check and the write. */
    public function test_a_goal_plan_holds_its_medications_so_a_delete_waits(): void
    {
        $medication = $this->medicationFor('Synthetic Planned Medication');
        $goal = app(PhrGoalService::class)->create($this->patient, (int) $this->owner->id, [
            'measure' => 'weight', 'unit' => 'lb', 'direction' => 'under', 'target_high' => 160, 'set_on' => now()->toDateString(),
        ], CarbonImmutable::today())['id'];
        $delete = static fn () => PhrMedication::query()->findOrFail($medication)->delete();

        $waiting = null;
        $pause = $this->pauseAfter(self::locks('phr_medications'), function () use ($delete, &$waiting): void {
            $waiting = $this->runOnSecondConnection($delete);
        });
        app(PhrGoalService::class)->update($this->patient, $goal, ['plan' => [['medication_id' => $medication]]], CarbonImmutable::today());

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'A medication cannot be deleted while a plan that names it is written.');
        $this->assertSame([$medication], DB::table('phr_goal_plan_items')->where('goal_id', $goal)->pluck('medication_id')->map(static fn (mixed $id): int => (int) $id)->all());
        $this->assertNull($this->runOnSecondConnection($delete)->error);
    }

    /**
     * A snooze or dismissal of an Upcoming refill (#491) holds the fill it follows from, so
     * an edit relinking that fill to another medication waits instead of moving it between
     * the reminder's check and its write. The dismissal commits for the fill as it was
     * checked; the relink then goes through.
     */
    public function test_a_reminder_decision_holds_its_fill_so_a_relink_waits(): void
    {
        [$medication, $fill] = $this->refill();
        $other = $this->medicationFor('Synthetic Other Medication');
        $relink = static fn () => PhrMedicationFill::query()->whereKey($fill)->update(['medication_id' => $other]);

        $waiting = null;
        $pause = $this->pauseAfter(self::checksLaterFills(), function () use ($relink, &$waiting): void {
            $waiting = $this->runOnSecondConnection($relink);
        });

        $item = app(PhrReminderService::class)->decide(PhrPatient::query()->findOrFail($this->patient->id), "refill-{$fill}", PhrReminderState::DISMISSED);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'A relink cannot move the fill while a reminder decision holds it.');
        $this->assertSame([$medication, PhrReminderState::DISMISSED], [$item['medication']['id'], $item['state']]);
        $this->assertSame($medication, (int) DB::table('phr_medication_fills')->where('id', $fill)->value('medication_id'));
        $this->assertSame(PhrReminderState::DISMISSED, DB::table('phr_reminder_states')->where(['patient_id' => $this->patient->id, 'item_key' => "refill-{$fill}"])->value('status'));
        $this->assertNull($this->runOnSecondConnection($relink)->error);
        $this->assertSame($other, (int) DB::table('phr_medication_fills')->where('id', $fill)->value('medication_id'));
    }

    /**
     * It holds the medication too, so ending the medication waits for the decision, which is
     * made while the medication is still active. Taken first, as a parent before its child.
     */
    public function test_a_reminder_decision_holds_its_medication_so_ending_it_waits(): void
    {
        [$medication, $fill] = $this->refill();
        $end = static fn () => PhrMedication::query()->whereKey($medication)->update(['status' => 'discontinued']);

        $waiting = null;
        $pause = $this->pauseAfter(self::checksLaterFills(), function () use ($end, &$waiting): void {
            $waiting = $this->runOnSecondConnection($end);
        });

        $until = CarbonImmutable::today()->addDays(3);
        $item = app(PhrReminderService::class)->decide(PhrPatient::query()->findOrFail($this->patient->id), "refill-{$fill}", PhrReminderState::SNOOZED, $until);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($waiting, 'Ending the medication cannot pass a reminder decision that holds it.');
        $this->assertSame([PhrReminderState::SNOOZED, $until->toDateString()], [$item['state'], $item['snoozed_until']]);
        $this->assertSame('active', DB::table('phr_medications')->where('id', $medication)->value('status'));
        $this->assertNull($this->runOnSecondConnection($end)->error);
        $this->assertSame('discontinued', DB::table('phr_medications')->where('id', $medication)->value('status'));
        // Once it has ended, the refill no longer applies.
        $this->assertSame([], app(PhrReminderService::class)->list(PhrPatient::query()->findOrFail($this->patient->id), true));
    }

    /** The reminder decision's last read before its write, once its locks are taken. */
    private static function checksLaterFills(): \Closure
    {
        return static fn (string $sql): bool => preg_match('/^select exists\(select \* from "phr_medication_fills" where /', $sql) === 1;
    }

    /**
     * Two devices' first documents for one event have no feedback row to lock, so the event's
     * row is what makes the second wait, and so does a legacy flag (sinus-sentinel#21). Each
     * then decides against the document the first one committed.
     */
    public function test_the_first_feedback_on_an_event_holds_it_so_another_devices_and_a_legacy_flag_wait(): void
    {
        PhrRespiratoryEvent::query()->create([
            'phr_patient_id' => $this->patient->id, 'client_event_uuid' => 'synthetic-event', 'event_type' => 'cough',
            'occurred_at' => now(), 'tz_offset_min' => 0, 'burst_count' => 1,
        ]);
        $feedback = fn (string $device, string $state): array => app(PhrSinusEventFeedbackService::class)->applyBatch($this->patient->id, [[
            'source_event_uuid' => 'synthetic-event', 'state' => $state, 'actor_device_id' => $device,
            'feedback_updated_at' => now()->subMinute()->startOfSecond()->utc()->format(PhrSinusEventFeedback::TIMESTAMP_FORMAT),
        ]])[0];
        $flag = fn (): array => app(PhrRespiratoryEventService::class)->flagBatch($this->patient->id, [
            ['uuid' => 'synthetic-event', 'false_positive' => false, 'corrected_to' => 'sneeze'],
        ]);
        $this->travelTo(now()->startOfSecond());

        $otherDevice = $legacyFlag = null;
        $pause = $this->pauseAfter(self::reads('phr_respiratory_events'), function () use ($feedback, $flag, &$otherDevice, &$legacyFlag): void {
            $otherDevice = $this->runOnSecondConnection(fn (): array => $feedback('device-a', 'confirmed'));
            $legacyFlag = $this->runOnSecondConnection($flag);
        });

        $this->assertSame('applied', $feedback('device-b', 'false_positive')['status']);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($otherDevice, 'A second first document cannot pass the one that holds the event.');
        $this->assertWaitedForLock($legacyFlag, 'A legacy flag cannot pass a document that holds the event.');

        $retry = $this->runOnSecondConnection(fn (): array => $feedback('device-a', 'confirmed'));
        $this->assertNull($retry->error);
        $this->assertSame(['stale', 'false_positive'], [$retry->result['status'], $retry->result['document']['state']]);
        $this->assertNull($this->runOnSecondConnection($flag)->error);
        $stored = PhrSinusEventFeedback::query()->sole();
        $this->assertSame(['corrected', 'sneeze', 2], [$stored->state, $stored->target_class, $stored->server_revision]);
        $this->assertSame('sneeze', PhrRespiratoryEvent::query()->sole()->corrected_to_event_type);
    }

    /**
     * An active medication and a fill whose 30 days' supply runs out in five days, so the
     * Upcoming list shows its refill.
     *
     * @return array{0: int, 1: int}
     */
    private function refill(): array
    {
        $medication = $this->medicationFor('Synthetic Statin');
        $fill = PhrMedicationFill::factory()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'medication_id' => $medication,
            'filled_on' => CarbonImmutable::today()->subDays(25)->toDateString(), 'days_supply' => 30, 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);

        return [$medication, (int) $fill->id];
    }

    private function medicationFor(string $name): int
    {
        return (int) PhrMedication::factory()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'name' => $name, 'started_on' => '2026-01-01',
            'ended_on' => null, 'status' => 'active', 'review_status' => PhrReviewStatus::CONFIRMED,
        ])->id;
    }

    /** @return array<string, array{string, string, class-string<Model>, bool}> */
    public static function touchedRecords(): array
    {
        return [
            'an EOB read from the document' => ['eobs', 'phr_eobs', PhrEob::class, true],
            'a fill that lists it as evidence' => ['medication-fills', 'phr_medication_fills', PhrMedicationFill::class, false],
        ];
    }

    /** A statement that reads $table by its columns, as the locks here do. */
    private static function reads(string $table): \Closure
    {
        return static fn (string $sql): bool => preg_match('/^select .* from "'.$table.'" where /', $sql) === 1;
    }

    private static function locks(string $table): \Closure
    {
        return static fn (string $sql): bool => preg_match('/^select .* from "'.$table.'" where .* for update$/', $sql) === 1;
    }

    /** @return list<int> */
    private function conditionIds(): array
    {
        return DB::table('phr_conditions')->where('patient_id', $this->patient->id)->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    private function condition(mixed $deletedAt): int
    {
        return (int) DB::table('phr_conditions')->insertGetId([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'name' => 'Synthetic condition '.Str::random(6),
            'review_status' => PhrReviewStatus::CONFIRMED, 'created_at' => now()->subDays(60), 'updated_at' => $deletedAt ?? now()->subDays(60), 'deleted_at' => $deletedAt,
        ]);
    }

    private function document(string $title, mixed $deletedAt): int
    {
        $bytes = "%PDF-1.4 synthetic lock document {$title}";
        $path = "patients/{$this->patient->id}/documents/".Str::uuid()->toString().'/document.bin';
        Storage::disk(PhrDocument::STORAGE_DISK)->put($path, $bytes);

        return (int) DB::table('phr_documents')->insertGetId([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'title' => $title, 'document_type' => 'other',
            'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => $path, 'mime_type' => 'application/pdf', 'byte_size' => strlen($bytes),
            'file_hash' => hash('sha256', $bytes), 'source' => 'manual_upload', 'review_status' => PhrReviewStatus::CONFIRMED,
            'created_at' => now()->subDays(60), 'updated_at' => $deletedAt ?? now()->subDays(60), 'deleted_at' => $deletedAt,
        ]);
    }

    private function eob(int $document): int
    {
        return (int) DB::table('phr_eobs')->insertGetId([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'import_source' => 'synthetic', 'external_id' => 'eob-'.Str::random(8),
            'claim_type' => 'medical', 'source_document_id' => $document, 'review_status' => PhrReviewStatus::PENDING,
            'created_at' => now()->subDays(60), 'updated_at' => now()->subDays(60),
        ]);
    }

    private function fill(int $document): int
    {
        $fill = (int) DB::table('phr_medication_fills')->insertGetId([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'filled_on' => '2026-01-15', 'quantity' => '30',
            'review_status' => PhrReviewStatus::PENDING, 'created_at' => now()->subDays(60), 'updated_at' => now()->subDays(60),
        ]);
        foreach ([['document_id' => $document, 'source_kind' => 'receipt'], ['source_kind' => 'statement']] as $evidence) {
            DB::table('phr_medication_fill_evidence')->insert([
                'patient_id' => $this->patient->id, 'fill_id' => $fill, 'evidence_key' => Str::random(40), 'created_at' => now(), 'updated_at' => now(), ...$evidence,
            ]);
        }

        return $fill;
    }

    /** @return array{int, array<string, mixed>} */
    private function allergy(): array
    {
        $identity = ['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'import_source' => 'genai', 'external_id' => 'synthetic-allergy-1'];
        $allergy = PhrAllergy::query()->create([...$identity, 'substance' => 'Synthetic pollen', 'review_status' => PhrReviewStatus::PENDING]);

        return [(int) $allergy->id, $identity];
    }

    /** A native backup of the patient, as a file outside the fake disk. */
    private function archive(): string
    {
        $backups = app(PhrNativeBackupService::class);
        $backup = $backups->generate($backups->createQueuedBackup($this->patient, (int) $this->owner->id));
        $copy = tempnam(sys_get_temp_dir(), 'phr-lock-test-');
        $this->assertIsString($copy);
        $this->assertTrue(copy(Storage::disk('phr_exports')->path((string) $backup->storage_path), $copy));
        $this->beforeApplicationDestroyed(static fn () => @unlink($copy));

        return $copy;
    }

    /** A ready preview of restoring $archive over the patient, with nothing in its way. */
    private function preview(string $archive): PhrNativeRestoreAttempt
    {
        $copy = tempnam(sys_get_temp_dir(), 'phr-lock-test-');
        $this->assertIsString($copy);
        $this->assertTrue(copy($archive, $copy));
        $service = app(PhrNativeRestoreService::class);
        $attempt = $service->preview($service->createPreview(new UploadedFile($copy, 'synthetic-native.zip', 'application/zip', null, true), (int) $this->owner->id, false));
        $this->assertSame(PhrNativeRestoreAttempt::STATUS_PREVIEW_READY, $attempt->status, (string) $attempt->failure_category);
        $this->assertSame([], $attempt->plan_counts_json['blockers']);
        $this->assertSame($this->patient->id, (int) $attempt->target_patient_root_id);

        return $attempt;
    }
}

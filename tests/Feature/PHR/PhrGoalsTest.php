<?php

namespace Tests\Feature\PHR;

use App\Models\PhrGoal;
use App\Models\PhrGoalPlanItem;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Models\PhrPatientAccessEvent;
use App\Models\PhrPatientUserAccess;
use App\Models\PhrPatientVital;
use App\Models\User;
use App\Support\PHR\PhrReviewStatus;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Health goals: a target a person sets, and how it is going, read from the lab results and
 * vitals each time. Every value here is synthetic.
 */
final class PhrGoalsTest extends TestCase
{
    private User $owner;

    private PhrPatient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $this->owner = $this->createUser();
        $this->patient = $this->patientOf($this->owner);
    }

    public function test_a_lab_goal_follows_the_test_whatever_the_lab_called_it(): void
    {
        $this->lab('138', '2025-12-05', ['analyte' => 'LDL Cholesterol']);
        $this->lab('126', '2026-05-04', ['analyte' => 'LDL Chol Calc (NIH)']);
        $this->lab('118', '2026-11-18', ['analyte' => 'LDL']);

        $goal = $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100, 'clinician_name' => 'Synthetic Doctor', 'set_on' => '2025-12-10', 'recheck_every' => '6_months']);

        $this->assertSame(['LDL cholesterol', 'mg/dL', 'under', null, 100, 'active'], [$goal['name'], $goal['unit'], $goal['direction'], $goal['target_low'], $goal['target_high'], $goal['status']]);
        $progress = $goal['progress'];
        $this->assertSame(['not_yet', 'reach', 'toward', 3], [$progress['state'], $progress['aim'], $progress['moving'], $progress['reading_count']]);
        $this->assertEquals([138, 118, -20, 18], [$progress['baseline']['value'], $progress['latest']['value'], $progress['change']['primary'], $progress['gap']['primary']]);
        $this->assertSame('2027-05-18', $progress['recheck_by']);
        $this->assertEquals([138, 126, 118], array_column($goal['readings'], 'value'));
    }

    /**
     * @param  list<array{0: string, 1: string}>  $readings  day and pounds
     * @param  array<string, mixed>  $goal
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('states')]
    public function test_the_state_says_what_the_readings_show(array $goal, array $readings, array $expected): void
    {
        foreach ($readings as [$day, $pounds]) {
            $this->weight($pounds, $day);
        }

        $progress = $this->create([...self::WEIGHT, ...$goal])['progress'];

        $this->assertEquals($expected, array_intersect_key($progress, $expected));
    }

    private const array WEIGHT = ['measure' => 'weight', 'unit' => 'lb', 'direction' => 'under', 'target_high' => 160, 'set_on' => '2026-07-18'];

    /** @return array<string, array{array<string, mixed>, list<array{0: string, 1: string}>, array<string, mixed>}> */
    public static function states(): array
    {
        return [
            'no readings' => [[], [], ['state' => 'no_readings', 'latest' => null, 'baseline' => null, 'gap' => null, 'reading_count' => 0]],
            'the first reading is the start' => [[], [['2026-07-20', '174']], ['state' => 'not_yet', 'change' => null, 'moving' => null, 'gap' => ['primary' => 14, 'secondary' => null]]],
            'closer' => [[], [['2026-07-10', '174'], ['2026-11-28', '168']], ['state' => 'not_yet', 'moving' => 'toward', 'change' => ['primary' => -6, 'secondary' => null], 'gap' => ['primary' => 8, 'secondary' => null]]],
            'further away' => [[], [['2026-07-10', '174'], ['2026-11-28', '176']], ['state' => 'not_yet', 'moving' => 'away', 'change' => ['primary' => 2, 'secondary' => null]]],
            // A weight is a number to get to: 160 is there.
            'just reached' => [[], [['2026-07-10', '174'], ['2026-11-28', '160']], ['state' => 'reached', 'reached_on' => '2026-11-28', 'gap' => null]],
            'reached and still there' => [[], [['2026-07-10', '174'], ['2026-11-01', '160'], ['2026-11-28', '159']], ['state' => 'on_target', 'reached_on' => '2026-11-01', 'streak' => 2]],
            'reached and lost again' => [[], [['2026-07-10', '174'], ['2026-11-01', '160'], ['2026-11-28', '163']], ['state' => 'not_yet', 'reached_on' => '2026-11-01', 'streak' => 0]],
            'there from the start' => [[], [['2026-07-10', '155'], ['2026-11-28', '156']], ['state' => 'on_target', 'aim' => 'keep', 'reached_on' => null]],
            'nothing new for longer than the recheck' => [['recheck_every' => 'week'], [['2026-11-20', '168']], ['state' => 'stale', 'recheck_by' => '2026-11-27']],
            'within a range, ends included' => [['direction' => 'between', 'target_low' => 150], [['2026-07-10', '148'], ['2026-11-28', '150']], ['state' => 'reached']],
            'gaining' => [['direction' => 'over', 'target_low' => 130, 'target_high' => null], [['2026-07-10', '120'], ['2026-11-28', '125']], ['state' => 'not_yet', 'moving' => 'toward', 'gap' => ['primary' => 5, 'secondary' => null]]],
        ];
    }

    public function test_the_numbers_under_and_over_are_not_met_by_the_target_itself(): void
    {
        $this->lab('100', '2026-11-18');
        $progress = $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100])['progress'];
        $this->assertSame('not_yet', $progress['state']);
        $this->assertEquals(0, $progress['gap']['primary']);
    }

    public function test_a_limit_counts_only_where_it_settles_the_matter(): void
    {
        $this->lab('<100', '2026-11-18');
        $goal = $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100]);
        $this->assertSame(['on_target', '<'], [$goal['progress']['state'], $goal['progress']['latest']['comparator']]);

        // Somewhere above 90 is on neither side of 100.
        $this->lab('>90', '2026-11-20');
        $progress = $this->read($goal['id'])['progress'];
        $this->assertSame(['not_comparable', 'limit'], [$progress['state'], $progress['blocked']['problem']]);
    }

    public function test_both_numbers_of_a_blood_pressure_count(): void
    {
        $this->pressure(138, 88, '2026-06-01');
        $this->pressure(128, 84, '2026-11-25');
        $goal = $this->create(['measure' => 'blood_pressure', 'direction' => 'under', 'target_high' => 130, 'target_secondary' => 80, 'set_on' => '2026-06-02']);

        $this->assertSame(['not_yet', 'toward'], [$goal['progress']['state'], $goal['progress']['moving']]);
        $this->assertEquals(['primary' => null, 'secondary' => 4], $goal['progress']['gap']);
        $this->assertEquals(['primary' => -10, 'secondary' => -4], $goal['progress']['change']);

        $this->pressure(127, 79, '2026-11-28');
        $this->assertSame('reached', $this->read($goal['id'])['progress']['state']);
    }

    public function test_weights_in_pounds_and_kilograms_are_one_measurement(): void
    {
        $this->weight('80', '2026-07-10', 'kg');
        $goal = $this->create(self::WEIGHT);
        $this->assertEquals([176.4], array_column($goal['readings'], 'value'));

        $metric = $this->patientOf($this->owner);
        $this->vital(['patient_id' => $metric->id, 'vital_name' => 'Weight', 'value_numeric' => 150, 'unit' => 'lb', 'vital_date' => '2026-07-10']);
        $inKilograms = $this->actingAs($this->owner)->postJson("/api/phr/patients/{$metric->id}/goals", [...self::WEIGHT, 'unit' => 'kg', 'target_high' => 65])->assertCreated()->json('goal');
        $this->assertEquals([68.0], array_column($inKilograms['readings'], 'value'));
    }

    public function test_a_reading_in_another_unit_is_said_to_be_one_not_converted(): void
    {
        $this->vital(['vital_name' => 'Waist', 'value_numeric' => 38, 'unit' => 'in', 'vital_date' => '2026-11-01']);
        $goal = $this->create(['measure' => 'vital', 'name' => ' waist ', 'unit' => 'in', 'direction' => 'under', 'target_high' => 36]);
        $this->assertEquals([38], array_column($goal['readings'], 'value'));

        $this->vital(['vital_name' => 'Waist', 'value_numeric' => 95, 'unit' => 'cm', 'vital_date' => '2026-11-20']);
        $progress = $this->read($goal['id'])['progress'];
        $this->assertSame(['not_comparable', 'other_unit', 'cm'], [$progress['state'], $progress['blocked']['problem'], $progress['blocked']['unit']]);
        $this->assertEquals(38, $progress['latest']['value'], 'The last one that can be compared is still shown.');
    }

    public function test_only_readings_that_stand_count(): void
    {
        $this->weight('170', '2026-11-01');
        $this->weight('120', '2026-11-10', 'lb', ['review_status' => PhrReviewStatus::REJECTED]);
        $this->weight('121', '2026-11-11')->delete();
        $this->weight('122', '2026-11-12', 'lb', ['retracted_at' => now()]);
        $this->weight('169', '2026-11-13', 'lb', ['review_status' => PhrReviewStatus::PENDING]);

        $goal = $this->create(self::WEIGHT);

        $this->assertEquals([170, 169], array_column($goal['readings'], 'value'));
        $this->assertSame(PhrReviewStatus::PENDING, $goal['progress']['latest']['review_status']);
    }

    public function test_a_reading_added_after_the_goal_on_its_first_day_is_progress(): void
    {
        $this->weight('174', '2026-12-01');
        $goal = $this->create([...self::WEIGHT, 'set_on' => '2026-12-01']);
        $this->travel(1)->hours();
        $this->weight('173', '2026-12-01');

        $progress = $this->read($goal['id'])['progress'];

        $this->assertEquals([174, 173, -1], [$progress['baseline']['value'], $progress['latest']['value'], $progress['change']['primary']]);
    }

    public function test_a_reading_added_later_for_earlier_that_day_does_not_move_the_start(): void
    {
        $this->weight('174', '2026-12-01', 'lb', ['observed_at' => '2026-12-01 09:00:00']);
        $goal = $this->create([...self::WEIGHT, 'set_on' => '2026-12-01']);
        $this->travel(1)->hours();
        $this->weight('175', '2026-12-01', 'lb', ['observed_at' => '2026-12-01 08:00:00']);

        $this->assertEquals(174, $this->read($goal['id'])['progress']['baseline']['value']);
    }

    public function test_a_lab_result_added_after_the_goal_on_its_first_day_is_progress(): void
    {
        $this->lab('138', '2025-12-05');
        $goal = $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100, 'set_on' => '2026-12-01']);
        $this->travel(1)->hours();
        $this->lab('90', '2026-12-01');

        $progress = $this->read($goal['id'])['progress'];

        $this->assertEquals([138, 'reach', 'reached', '2026-12-01'], [$progress['baseline']['value'], $progress['aim'], $progress['state'], $progress['reached_on']]);
    }

    /** A second source of a measurement says nothing new: PHR has held it since the first. */
    public function test_a_copy_of_a_result_imported_after_the_goal_leaves_its_start_and_state(): void
    {
        $this->lab('138', '2025-12-05');
        $this->lab('90', '2026-12-01');
        $goal = $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100, 'set_on' => '2026-12-01']);
        $before = [$goal['progress']['baseline']['value'], $goal['progress']['aim'], $goal['progress']['state'], $goal['progress']['reached_on']];
        $this->assertEquals([90, 'on_target'], [$before[0], $before[2]]);
        $this->travel(1)->hours();
        $this->lab('90', '2026-12-01');

        $progress = $this->read($goal['id'])['progress'];

        $this->assertEquals($before, [$progress['baseline']['value'], $progress['aim'], $progress['state'], $progress['reached_on']]);
    }

    /** @param  array<string, mixed>  $vital */
    #[DataProvider('unusualPressures')]
    public function test_a_blood_pressure_that_cannot_be_compared_still_stops_an_older_one_deciding(array $vital, string $state, ?string $problem): void
    {
        $this->pressure(120, 75, '2026-11-01');
        $this->vital(['vital_name' => 'Blood Pressure', 'vital_date' => '2026-11-20', ...$vital]);

        $progress = $this->create(['measure' => 'blood_pressure', 'direction' => 'under', 'target_high' => 130, 'target_secondary' => 80, 'set_on' => '2026-10-01'])['progress'];

        $this->assertSame([$state, $problem], [$progress['state'], $progress['blocked']['problem'] ?? null]);
    }

    /** @return array<string, array{array<string, mixed>, string, string|null}> */
    public static function unusualPressures(): array
    {
        return [
            'only the top number' => [['value_numeric' => 150, 'unit' => 'mmHg'], 'not_comparable', 'incomplete'],
            'only the bottom number' => [['value_numeric_secondary' => 75, 'unit' => 'mmHg'], 'not_comparable', 'incomplete'],
            'words' => [['vital_value' => 'Unable to obtain'], 'not_comparable', 'not_numeric'],
            'a limit above the target' => [['vital_value' => '>140/75', 'value_numeric_secondary' => 75, 'unit' => 'mmHg'], 'not_yet', null],
            'a limit on the bottom number' => [['vital_value' => '120/<90', 'value_numeric' => 120, 'value_numeric_secondary' => 90, 'unit' => 'mmHg'], 'not_comparable', 'incomplete'],
            'both numbers in the text' => [['vital_value' => '118/74 mmHg'], 'on_target', null],
            'no unit, so mmHg' => [['value_numeric' => 118, 'value_numeric_secondary' => 74], 'on_target', null],
            'kilopascals' => [['value_numeric' => 16, 'value_numeric_secondary' => 10, 'unit' => 'kPa'], 'not_comparable', 'other_unit'],
        ];
    }

    /** @param  array<string, mixed>  $vital */
    #[DataProvider('writtenWeights')]
    public function test_a_number_is_taken_from_the_text_only_when_it_is_the_one_there(array $vital, string $state, ?string $problem): void
    {
        $this->vital(['vital_name' => 'Weight', 'vital_date' => '2026-11-20', 'unit' => 'lb', ...$vital]);

        $progress = $this->create([...self::WEIGHT, 'target_high' => 200])['progress'];

        $this->assertSame([$state, $problem], [$progress['state'], $progress['blocked']['problem'] ?? null]);
    }

    /** @return array<string, array{array<string, mixed>, string, string|null}> */
    public static function writtenWeights(): array
    {
        return [
            'a number and its unit' => [['vital_value' => '190.5 lb'], 'on_target', null],
            'its unit spelled another way' => [['vital_value' => '190.5lbs'], 'on_target', null],
            'only a number' => [['vital_value' => '190.5'], 'on_target', null],
            'an open end' => [['vital_value' => '190+ lb'], 'not_comparable', 'not_numeric'],
            'another unit than the one stored' => [['vital_value' => '86 kg'], 'not_comparable', 'not_numeric'],
            'words after the unit' => [['vital_value' => '190 lb or more'], 'not_comparable', 'not_numeric'],
            'a range' => [['vital_value' => '190-210 lb'], 'not_comparable', 'not_numeric'],
            'a limit with its number stored as well' => [['vital_value' => '>200 lb', 'value_numeric' => 200], 'not_yet', null],
            'a limit written with one sign' => [['vital_value' => '≤ 200 lb'], 'on_target', null],
        ];
    }

    public function test_a_single_pressure_is_a_measurement_of_its_own(): void
    {
        $this->vital(['vital_name' => 'Systolic blood pressure', 'value_numeric' => 128, 'unit' => 'mmHg', 'vital_date' => '2026-11-20']);
        $goal = $this->create(['measure' => 'vital', 'name' => 'Systolic blood pressure', 'unit' => 'mmHg', 'direction' => 'under', 'target_high' => 130]);

        $this->assertSame('on_target', $goal['progress']['state']);
    }

    public function test_the_choices_are_what_the_record_measures(): void
    {
        $this->weight('168', '2026-11-28');
        $this->pressure(126, 78, '2026-11-25');
        $this->vital(['vital_name' => 'Heart Rate', 'value_numeric' => 70, 'unit' => 'bpm', 'vital_date' => '2026-11-25']);
        $this->vital(['vital_name' => 'Skin tone', 'vital_value' => 'normal', 'vital_date' => '2026-11-25']);
        $this->lab('138', '2025-12-05');
        $this->lab('118', '2026-11-18', ['range_max' => 100]);
        $this->visit('Synthetic Recent, MD', '2026-11-18');
        $this->visit('Synthetic Earlier, MD', '2026-01-18');
        $this->visit('synthetic recent, md', '2026-02-01');
        $this->visit('Synthetic Cancelled, MD', '2026-11-20', ['encounter_state' => 'cancelled']);
        $goal = $this->create(self::WEIGHT);

        $choices = $this->actingAs($this->owner)->getJson($this->url('/choices'))->assertOk()->json();

        $this->assertSame(['Blood pressure', 'Weight', 'LDL cholesterol', 'Heart Rate'], array_column($choices['measures'], 'name'));
        $this->assertSame([null, $goal['id'], null, null], array_column($choices['measures'], 'goal_id'));
        $this->assertSame([1, 1, 2, 1], array_column($choices['measures'], 'count'));
        $this->assertEquals([126, 78], [$choices['measures'][0]['latest']['value'], $choices['measures'][0]['latest']['secondary']]);
        $this->assertEquals(100, $choices['measures'][2]['range']['range_max']);
        $this->assertSame(['Synthetic Recent, MD', 'Synthetic Earlier, MD'], $choices['clinicians']);
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('refusedGoals')]
    public function test_a_goal_that_cannot_be_measured_or_met_is_refused(array $payload, string $field): void
    {
        $this->actingAs($this->owner)->postJson($this->url(), [...self::WEIGHT, ...$payload])->assertUnprocessable()->assertJsonValidationErrorFor($field);
        $this->assertSame(0, PhrGoal::query()->count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedGoals(): array
    {
        return [
            'an unknown lab test' => [['measure' => 'lab', 'analyte' => 'synthetic'], 'analyte'],
            'no lab test' => [['measure' => 'lab'], 'analyte'],
            'a weight in no known unit' => [['unit' => 'stone'], 'unit'],
            'no name' => [['measure' => 'vital', 'name' => ' '], 'name'],
            'a weight by another road' => [['measure' => 'vital', 'name' => 'Body weight'], 'name'],
            'no target' => [['target_high' => null], 'target_high'],
            'a range upside down' => [['direction' => 'between', 'target_low' => 170], 'target_high'],
            'a range that is one number as stored' => [['direction' => 'between', 'target_low' => 5.0000001, 'target_high' => 5.0000002], 'target_high'],
            'one blood pressure number' => [['measure' => 'blood_pressure', 'target_high' => 130], 'target_secondary'],
            'a negative target' => [['target_high' => -1], 'target_high'],
            'set in the future' => [['set_on' => '2027-01-01'], 'set_on'],
            'due before it is set' => [['target_date' => '2026-07-01'], 'target_date'],
            'an unknown interval' => [['recheck_every' => 'hour'], 'recheck_every'],
        ];
    }

    public function test_one_goal_is_in_progress_for_each_measurement(): void
    {
        $goal = $this->create(self::WEIGHT);
        $this->actingAs($this->owner)->postJson($this->url(), [...self::WEIGHT, 'target_high' => 150])->assertUnprocessable()->assertJsonValidationErrorFor('measure');
        $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100]);

        // A new target takes the old one's place, and the two are written together.
        $next = $this->create([...self::WEIGHT, 'target_high' => 150, 'set_on' => '2026-12-01', 'replaces_goal_id' => $goal['id']]);
        $this->assertSame(['finished', '2026-12-01'], [$this->read($goal['id'])['status'], $this->read($goal['id'])['finished_on']]);
        $this->assertSame('active', $next['status']);
        $this->actingAs($this->owner)->patchJson($this->url("/{$goal['id']}"), ['status' => 'active'])->assertUnprocessable()->assertJsonValidationErrorFor('measure');
    }

    public function test_the_list_has_goals_in_progress_first_and_a_finished_one_ends_where_it_ended(): void
    {
        $this->weight('174', '2026-07-10');
        $this->weight('160', '2026-11-01');
        $weight = $this->create(self::WEIGHT);
        $lab = $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100]);
        $this->update($weight['id'], ['status' => 'finished', 'finished_on' => '2026-11-05']);
        $this->weight('170', '2026-11-28');

        $goals = $this->actingAs($this->owner)->getJson($this->url())->assertOk()->assertJsonPath('can_manage', true)->json('goals');

        $this->assertSame([$lab['id'], $weight['id']], array_column($goals, 'id'));
        $this->assertSame(['finished', '2026-11-01', null], [$goals[1]['progress']['state'], $goals[1]['progress']['reached_on'], $goals[1]['progress']['recheck_by']]);
        $this->assertEquals([174, 160], array_column($goals[1]['readings'], 'value'));
    }

    public function test_an_edit_changes_what_it_names_and_a_target_whole(): void
    {
        $goal = $this->create([...self::WEIGHT, 'clinician_name' => 'Synthetic Doctor', 'recheck_every' => 'week']);
        $changed = $this->update($goal['id'], ['visit_note' => 'Synthetic question']);
        $this->assertSame(['Synthetic question', 'Synthetic Doctor', 'week'], [$changed['visit_note'], $changed['clinician_name'], $changed['recheck_every']]);

        $changed = $this->update($goal['id'], ['direction' => 'between', 'target_low' => 150, 'target_high' => 160, 'clinician_name' => null, 'recheck_every' => null]);
        $this->assertEquals([150, 160, null, null], [$changed['target_low'], $changed['target_high'], $changed['clinician_name'], $changed['recheck_every']]);

        $this->actingAs($this->owner)->patchJson($this->url("/{$goal['id']}"), ['target_high' => 155])->assertUnprocessable()->assertJsonValidationErrorFor('direction');
        $this->actingAs($this->owner)->patchJson($this->url("/{$goal['id']}"), ['status' => 'finished'])->assertUnprocessable()->assertJsonValidationErrorFor('finished_on');
        $this->actingAs($this->owner)->patchJson($this->url("/{$goal['id']}"), ['status' => 'finished', 'finished_on' => '2026-07-01'])->assertUnprocessable()->assertJsonValidationErrorFor('finished_on');
    }

    public function test_a_paused_goal_keeps_its_readings_and_asks_for_none(): void
    {
        $this->weight('168', '2026-11-20');
        $goal = $this->create([...self::WEIGHT, 'recheck_every' => 'week']);
        $progress = $this->update($goal['id'], ['status' => 'paused'])['progress'];
        $this->assertSame(['paused', null, 1], [$progress['state'], $progress['recheck_by'], $progress['reading_count']]);
        $this->assertSame([], $this->reminders());
    }

    public function test_the_plan_is_medications_of_the_patients_and_the_persons_own_lines(): void
    {
        $statin = $this->medication('Synthetic Statin', ['dose' => '20', 'dose_unit' => 'mg']);
        $elsewhere = PhrMedication::query()->create(['patient_id' => $this->patientOf($this->owner)->id, 'user_id' => $this->owner->id, 'name' => 'Synthetic Other', 'status' => 'active']);
        $goal = $this->create(self::WEIGHT);

        $plan = $this->update($goal['id'], ['plan' => [['medication_id' => $statin->id], ['text' => ' Walk after dinner '], ['text' => ' ']]])['plan'];
        $this->assertSame([['Synthetic Statin', '20', 'mg'], null], [array_values(array_intersect_key($plan[0]['medication'], array_flip(['name', 'dose', 'dose_unit']))), $plan[1]['medication']]);
        $this->assertSame([null, 'Walk after dinner'], array_column($plan, 'text'));

        $this->actingAs($this->owner)->patchJson($this->url("/{$goal['id']}"), ['plan' => [['medication_id' => $elsewhere->id]]])->assertUnprocessable()->assertJsonValidationErrorFor('plan');
        $this->assertCount(2, $this->read($goal['id'])['plan'], 'A refused plan leaves the old one.');

        // A medication taken out of the record leaves the plan with it.
        $statin->delete();
        $this->assertSame(['Walk after dinner'], array_column($this->read($goal['id'])['plan'], 'text'));
        $this->assertSame([], $this->update($goal['id'], ['plan' => []])['plan']);
    }

    public function test_along_the_way_lists_what_happened_since_the_goal_was_set(): void
    {
        $this->lab('138', '2025-12-05');
        $this->lab('126', '2026-05-04');
        $this->lab('98', '2026-11-18', ['range_max' => 100]);
        $statin = $this->medication('Synthetic Statin', ['started_on' => '2026-01-05']);
        $before = $this->medication('Synthetic Earlier', ['started_on' => '2024-01-05']);
        $this->visit('Synthetic Doctor', '2026-05-10');
        $this->visit('Synthetic Dentist', '2026-06-10');
        $goal = $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100, 'clinician_name' => 'Synthetic Doctor', 'set_on' => '2025-12-10']);
        $goal = $this->update($goal['id'], ['plan' => [['medication_id' => $statin->id], ['medication_id' => $before->id]]]);

        $this->assertSame([
            ['2026-11-18', 'reading'], ['2026-05-10', 'visit'], ['2026-05-04', 'reading'], ['2026-01-05', 'medication'], ['2025-12-10', 'set'],
        ], array_map(static fn (array $event): array => [$event['on'], $event['kind']], $goal['events']));
        $this->assertSame('Visit', $goal['events'][1]['name'], 'A visit with no type is only called one.');
        $this->assertSame([true, true], [$goal['events'][0]['met'], $goal['events'][0]['reached']]);
        $this->assertEquals(138, $goal['events'][4]['reading']['value']);
        $this->assertEquals(100, $goal['range']['range_max']);
    }

    public function test_a_recheck_is_a_reminder_until_the_next_reading(): void
    {
        $first = $this->weight('168', '2026-11-20');
        $goal = $this->create([...self::WEIGHT, 'recheck_every' => 'week']);

        [$reminder] = $this->reminders();
        $this->assertSame(["recheck-{$goal['id']}-20261127-{$first->id}", 'recheck', 'Recheck weight', '2026-11-27', 'overdue', 'open'], [$reminder['key'], $reminder['kind'], $reminder['title'], $reminder['due_on'], $reminder['status'], $reminder['state']]);
        $this->assertSame($goal['id'], $reminder['goal']['id']);

        $url = "/api/phr/patients/{$this->patient->id}/reminders/{$reminder['key']}";
        $this->actingAs($this->owner)->putJson($url, ['status' => 'dismissed'])->assertOk()->assertJsonPath('reminder.state', 'dismissed');
        $this->assertSame([], $this->reminders());

        // Measured again: the old recheck is gone, and the next one starts open.
        $second = $this->weight('167', '2026-11-24');
        $this->assertSame(["recheck-{$goal['id']}-20261201-{$second->id}"], array_column($this->reminders(), 'key'));
        $this->actingAs($this->owner)->putJson($url, ['status' => 'dismissed'])->assertNotFound();

        $this->weight('167', '2026-12-01');
        $this->assertSame([], $this->reminders());
    }

    public function test_a_next_reading_due_the_same_day_starts_a_recheck_of_its_own(): void
    {
        $this->travelTo(Carbon::parse('2027-02-27 10:00:00'));
        $this->weight('168', '2027-01-30');
        $this->create([...self::WEIGHT, 'recheck_every' => 'month']);
        [$first] = $this->reminders();
        $this->actingAs($this->owner)->putJson("/api/phr/patients/{$this->patient->id}/reminders/{$first['key']}", ['status' => 'dismissed'])->assertOk();

        $this->weight('167', '2027-01-31');
        [$second] = $this->reminders();

        $this->assertSame(['2027-02-28', '2027-02-28'], [$first['due_on'], $second['due_on']]);
        $this->assertSame('open', $second['state']);
    }

    public function test_a_long_interval_reminds_ahead(): void
    {
        $this->lab('118', '2026-06-14');
        $this->create(['measure' => 'lab', 'analyte' => 'ldl', 'direction' => 'under', 'target_high' => 100, 'recheck_every' => '6_months', 'set_on' => '2026-01-05']);
        $this->travelTo(Carbon::parse('2026-11-29 23:00:00'));
        $this->assertSame([], $this->reminders());
        $this->travelTo(Carbon::parse('2026-11-30 08:00:00'));
        $this->assertSame([['Recheck LDL cholesterol', '2026-12-14', 14]], array_map(static fn (array $item): array => [$item['title'], $item['due_on'], $item['due_in_days']], $this->reminders()));
    }

    public function test_people_who_can_only_read_see_goals_and_change_none_and_others_see_nothing(): void
    {
        $goal = $this->create(self::WEIGHT);
        $viewer = $this->createUser();
        PhrPatientUserAccess::query()->create(['patient_id' => $this->patient->id, 'user_id' => $viewer->id, 'access_level' => PhrPatientUserAccess::LEVEL_VIEWER, 'granted_by_user_id' => $this->owner->id, 'granted_at' => now()]);
        $member = $this->url("/{$goal['id']}");

        $this->actingAs($viewer)->getJson($this->url())->assertOk()->assertJsonPath('can_manage', false)->assertJsonCount(1, 'goals');
        $this->actingAs($viewer)->getJson($member)->assertOk()->assertJsonPath('can_manage', false);
        $this->assertSame([['goals', null], ['goals', $goal['id']]], PhrPatientAccessEvent::query()->where('user_id', $viewer->id)->orderBy('id')->get()->map(static fn (PhrPatientAccessEvent $event): array => [$event->resource_type, $event->resource_id])->all());

        foreach ([[$viewer, [200, 403]], [$this->createUser(), [404, 404]]] as [$user, [$read, $write]]) {
            $this->actingAs($user)->getJson($member)->assertStatus($read);
            $this->actingAs($user)->getJson($this->url('/choices'))->assertStatus($write);
            $this->actingAs($user)->postJson($this->url(), [...self::WEIGHT, 'measure' => 'vital', 'name' => 'Synthetic'])->assertStatus($write);
            $this->actingAs($user)->patchJson($member, ['visit_note' => 'Synthetic'])->assertStatus($write);
            $this->actingAs($user)->deleteJson($member)->assertStatus($write);
        }
        $this->assertNull(PhrGoal::query()->sole()->visit_note);

        // Nor through another patient of one's own.
        $other = $this->patientOf($this->owner);
        foreach (['getJson', 'patchJson', 'deleteJson'] as $method) {
            $this->actingAs($this->owner)->{$method}("/api/phr/patients/{$other->id}/goals/{$goal['id']}")->assertNotFound();
        }
    }

    public function test_deleting_a_goal_takes_its_plan_and_leaves_the_readings(): void
    {
        $this->weight('168', '2026-11-20');
        $goal = $this->create(self::WEIGHT);
        $this->update($goal['id'], ['plan' => [['text' => 'Synthetic walk']]]);
        $this->actingAs($this->owner)->getJson("/api/phr/patients/{$this->patient->id}/review/summary")->assertJsonPath('summary.sections.goals', ['pending' => 0, 'records' => 1]);

        $this->actingAs($this->owner)->deleteJson($this->url("/{$goal['id']}"))->assertNoContent();

        $this->assertSame([0, 0, 1], [PhrGoal::query()->count(), PhrGoalPlanItem::query()->count(), PhrPatientVital::query()->count()]);
        $this->actingAs($this->owner)->getJson("/api/phr/patients/{$this->patient->id}/review/summary")->assertJsonMissingPath('summary.sections.goals');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function create(array $payload): array
    {
        return $this->actingAs($this->owner)->postJson($this->url(), ['set_on' => '2026-07-18', ...$payload])->assertCreated()->json('goal');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function update(int $goal, array $payload): array
    {
        return $this->actingAs($this->owner)->patchJson($this->url("/{$goal}"), $payload)->assertOk()->json('goal');
    }

    /** @return array<string, mixed> */
    private function read(int $goal): array
    {
        return $this->actingAs($this->owner)->getJson($this->url("/{$goal}"))->assertOk()->json('goal');
    }

    /** @return list<array<string, mixed>> */
    private function reminders(): array
    {
        return $this->actingAs($this->owner)->getJson("/api/phr/patients/{$this->patient->id}/reminders")->assertOk()->json('reminders');
    }

    private function url(string $path = ''): string
    {
        return "/api/phr/patients/{$this->patient->id}/goals{$path}";
    }

    private function patientOf(User $owner): PhrPatient
    {
        $patient = PhrPatient::query()->create(['owner_user_id' => $owner->id, 'display_name' => 'Synthetic Goal Patient', 'relationship' => 'self']);
        PhrPatientUserAccess::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER, 'granted_by_user_id' => $owner->id, 'granted_at' => now()]);

        return $patient;
    }

    /** @param  array<string, mixed>  $attributes */
    private function lab(string $value, string $day, array $attributes = []): PhrLabResult
    {
        return PhrLabResult::query()->forceCreate(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED, 'test_name' => 'Lipid panel', 'analyte' => 'LDL Cholesterol', 'value' => $value, 'unit' => 'mg/dL', 'collection_datetime' => "{$day} 08:00:00", ...$attributes])->refresh();
    }

    /** @param  array<string, mixed>  $attributes */
    private function weight(string $value, string $day, string $unit = 'lb', array $attributes = []): PhrPatientVital
    {
        return $this->vital(['vital_name' => 'Weight', 'value_numeric' => $value, 'unit' => $unit, 'vital_date' => $day, ...$attributes]);
    }

    private function pressure(int $top, int $bottom, string $day): PhrPatientVital
    {
        return $this->vital(['vital_name' => 'Blood pressure', 'value_numeric' => $top, 'value_numeric_secondary' => $bottom, 'unit' => 'mmHg', 'secondary_unit' => 'mmHg', 'vital_date' => $day]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function vital(array $attributes): PhrPatientVital
    {
        return PhrPatientVital::query()->forceCreate(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED, ...$attributes])->refresh();
    }

    /** @param  array<string, mixed>  $attributes */
    private function visit(string $provider, string $day, array $attributes = []): void
    {
        PhrOfficeVisit::query()->forceCreate(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED, 'provider_name' => $provider, 'visit_date' => $day, ...$attributes]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function medication(string $name, array $attributes = []): PhrMedication
    {
        return PhrMedication::query()->forceCreate(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED, 'name' => $name, 'status' => 'active', ...$attributes]);
    }
}

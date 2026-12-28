<?php

namespace App\Services\PHR\Goals;

use App\Models\PhrGoal;
use App\Models\PhrGoalPlanItem;
use App\Models\PhrMedication;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Services\PHR\Labs\PhrLabTrends;
use App\Support\PHR\Labs\LabAnalyteCatalog;
use App\Support\PHR\PhrRecordLifecycle;
use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\PhrRowLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A patient's goals. A goal holds what the person decided (the target, whom it was set with,
 * the plan); its readings and progress come from the record on every read.
 *
 * Every write takes the patient's row first, then the goal, then the medications its plan
 * names: one patient has at most one goal in progress for each measurement.
 */
final class PhrGoalService
{
    /**
     * Lab tests people set targets for most, offered before the rest. An order only: PHR
     * recommends neither a test nor a target.
     */
    private const array OFTEN_WORKED_ON = ['hba1c', 'ldl', 'cholesterol', 'triglycerides', 'hdl', 'glucose'];

    /** Readings in a list's small chart. */
    private const int RECENT = 12;

    /** Readings on a goal's own page. */
    private const int CHARTED = 500;

    private const int MAX_EVENTS = 20;

    private const int MAX_CLINICIANS = 20;

    public function __construct(
        private readonly PhrGoalReadings $readings,
        private readonly PhrLabTrends $labs,
    ) {}

    /** @return list<array<string, mixed>> goals in progress in the order they were set, then finished ones, newest first */
    public function list(PhrPatient $patient, CarbonImmutable $today): array
    {
        $goals = PhrGoal::query()->where('patient_id', $patient->id)->orderBy('set_on')->orderBy('id')->get();
        $readings = $this->readings->forGoals($patient, $goals);
        [$finished, $current] = $goals->partition(static fn (PhrGoal $goal): bool => $goal->status === PhrGoal::FINISHED);
        $finished = $finished->sortBy([['finished_on', 'desc'], ['id', 'desc']]);

        return $current->concat($finished)
            ->map(fn (PhrGoal $goal): array => $this->payload($goal, $readings[(int) $goal->id], $today, self::RECENT))
            ->values()->all();
    }

    /** @return array<string, mixed> one goal with its plan and what happened since it was set */
    public function read(PhrPatient $patient, int $goalId, CarbonImmutable $today): array
    {
        $goal = PhrGoal::query()->where('patient_id', $patient->id)->findOrFail($goalId);
        $readings = $this->readings->forGoals($patient, [$goal])[(int) $goal->id];
        $payload = $this->payload($goal, $readings, $today, self::CHARTED);
        $medications = $this->planMedications($goal);

        return [
            ...$payload,
            'plan' => $this->plan($goal, $medications),
            'range' => $goal->measure === PhrGoal::LAB ? $this->reportedRange($patient, (string) $goal->analyte) : null,
            'events' => $this->events($patient, $goal, $readings, $payload['progress'], $medications),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  StoreGoalRequest's
     * @return array<string, mixed>
     */
    public function create(PhrPatient $patient, int $userId, array $input, CarbonImmutable $today): array
    {
        $attributes = [
            ...self::measured($input),
            ...PhrGoalTarget::of((string) $input['measure'], $input),
            'patient_id' => $patient->id,
            'created_by_user_id' => $userId,
            'clinician_name' => $input['clinician_name'] ?? null,
            'set_on' => $input['set_on'],
            'target_date' => $input['target_date'] ?? null,
            'recheck_every' => $input['recheck_every'] ?? null,
            'visit_note' => $input['visit_note'] ?? null,
            'status' => PhrGoal::ACTIVE,
        ];

        $id = DB::transaction(function () use ($patient, $attributes, $input): int {
            $patient = PhrRowLock::refresh($patient);
            if (isset($input['replaces_goal_id'])) {
                $replaced = PhrRowLock::refresh(PhrGoal::query()->where('patient_id', $patient->id)->findOrFail((int) $input['replaces_goal_id']));
                if ($replaced->status !== PhrGoal::FINISHED) {
                    // Finished the day the new one starts, and never before it was set itself.
                    $replaced->update(['status' => PhrGoal::FINISHED, 'finished_on' => max((string) $input['set_on'], $replaced->set_on->toDateString())]);
                }
            }
            $goal = new PhrGoal($attributes);
            self::refuseDuplicate($patient, $goal);
            $goal->save();

            return (int) $goal->id;
        });

        return $this->read($patient, $id, $today);
    }

    /**
     * @param  array<string, mixed>  $input  UpdateGoalRequest's
     * @return array<string, mixed>
     */
    public function update(PhrPatient $patient, int $goalId, array $input, CarbonImmutable $today): array
    {
        $goal = PhrGoal::query()->where('patient_id', $patient->id)->findOrFail($goalId);
        DB::transaction(static function () use ($patient, $goal, $input): void {
            $patient = PhrRowLock::refresh($patient);
            $goal = PhrRowLock::refresh($goal);
            if (array_key_exists('direction', $input)) {
                $goal->fill(PhrGoalTarget::of($goal->measure, $input));
            }
            $goal->fill(array_intersect_key($input, array_flip(['clinician_name', 'set_on', 'target_date', 'recheck_every', 'visit_note'])));
            $status = $input['status'] ?? null;
            if ($status !== null) {
                $wasFinished = $goal->status === PhrGoal::FINISHED;
                $goal->fill(['status' => $status, 'finished_on' => $status === PhrGoal::FINISHED ? $input['finished_on'] : null]);
                if ($wasFinished && $status !== PhrGoal::FINISHED) {
                    self::refuseDuplicate($patient, $goal);
                }
            }
            self::refuseImpossibleDates($goal);
            $goal->save();
            if (array_key_exists('plan', $input)) {
                self::replacePlan($goal, $input['plan'] ?? []);
            }
        });

        return $this->read($patient, $goalId, $today);
    }

    /** The goal, its plan and its note go for good; the readings it counted are the record's and stay. */
    public function delete(PhrPatient $patient, int $goalId): void
    {
        $goal = PhrGoal::query()->where('patient_id', $patient->id)->findOrFail($goalId);
        DB::transaction(static function () use ($patient, $goal): void {
            PhrRowLock::refresh($patient);
            PhrRowLock::refresh($goal)->delete();
        });
    }

    /**
     * What a goal can be set for: weight and blood pressure, every recognized lab test with a
     * number, and any other vital with one; what is measured most, first.
     *
     * @return array{measures: list<array<string, mixed>>, clinicians: list<string>}
     */
    public function choices(PhrPatient $patient, CarbonImmutable $today): array
    {
        $taken = [];
        foreach (PhrGoal::query()->where('patient_id', $patient->id)->where('status', '!=', PhrGoal::FINISHED)->get() as $goal) {
            $taken[$goal->measureKey()] = (int) $goal->id;
        }
        $vitals = $this->readings->vitals($patient);
        $candidates = [];
        foreach ($vitals as $vital) {
            $measure = $this->readings->measureOf($vital);
            $name = match ($measure) {
                PhrGoal::WEIGHT => 'Weight',
                PhrGoal::BLOOD_PRESSURE => 'Blood pressure',
                default => trim((string) $vital->vital_name),
            };
            if ($name === '' || mb_strlen($name) > 120) {
                continue;
            }
            // The newest reading's unit is the one offered; weight is kept in pounds or kilograms.
            $unit = match ($measure) {
                PhrGoal::WEIGHT => PhrGoalReadings::weightUnit($vital->unit),
                PhrGoal::BLOOD_PRESSURE => 'mmHg',
                default => trim((string) $vital->unit) ?: null,
            };
            $at = ($vital->observed_at ?? $vital->vital_date)?->toDateTimeString() ?? '';
            $key = $measure.':'.PhrGoal::fold($name);
            $known = $candidates[$key] ?? null;
            // A weight with no unit says nothing of which one is used.
            $unknownUnit = $measure === PhrGoal::WEIGHT && $known !== null && $known['goal']->unit === null;
            if ($known === null || (($at >= $known['at'] || $unknownUnit) && ($unit !== null || $measure !== PhrGoal::WEIGHT))) {
                $candidates[$key] = ['at' => $at, 'goal' => new PhrGoal(['measure' => $measure, 'name' => $name, 'unit' => $unit])];
            }
        }

        $offered = [];
        foreach ($candidates as ['goal' => $goal]) {
            $offered[] = [$goal, $this->readings->ofVitals($goal, $vitals), null];
        }
        $tests = array_filter($this->labs->summary($patient)['tests'], static fn (array $test): bool => isset($test['key']));
        $goals = [];
        foreach (array_values($tests) as $index => $test) {
            $goal = new PhrGoal(['measure' => PhrGoal::LAB, 'analyte' => $test['key'], 'name' => $test['name'], 'unit' => $test['unit']]);
            $goal->id = $index;
            $goals[] = $goal;
        }
        $labReadings = $goals === [] ? [] : $this->readings->forGoals($patient, $goals);
        foreach ($goals as $index => $goal) {
            $offered[] = [$goal, $labReadings[$index], self::range(array_values($tests)[$index]['latest'])];
        }

        $measures = [];
        foreach ($offered as [$goal, $readings, $range]) {
            $measured = array_values(array_filter($readings, static fn (GoalReading $reading): bool => $reading->isMeasured()));
            if ($measured === []) {
                continue;
            }
            $measures[] = [
                'measure' => $goal->measure,
                'analyte' => $goal->analyte,
                'name' => $goal->name,
                'unit' => $goal->unit,
                'latest' => $measured[array_key_last($measured)]->toArray(),
                'count' => count($measured),
                'readings' => array_map(static fn (GoalReading $reading): array => $reading->toArray(), array_slice($measured, -self::RECENT)),
                'range' => $range,
                'goal_id' => $taken[$goal->measureKey()] ?? null,
            ];
        }
        $order = static fn (array $measure): array => [
            in_array($measure['measure'], [PhrGoal::WEIGHT, PhrGoal::BLOOD_PRESSURE], true) ? 0 : 1,
            in_array($measure['analyte'], self::OFTEN_WORKED_ON, true) ? 0 : 1,
            -$measure['count'],
            mb_strtolower($measure['name']),
        ];
        usort($measures, static fn (array $a, array $b): int => $order($a) <=> $order($b));

        return ['measures' => $measures, 'clinicians' => $this->clinicians($patient, $today)];
    }

    /**
     * @param  list<GoalReading>  $readings
     * @return array<string, mixed>
     */
    private function payload(PhrGoal $goal, array $readings, CarbonImmutable $today, int $charted): array
    {
        $shown = array_values(array_filter($readings, static fn (GoalReading $reading): bool => $reading->problem === null && $reading->value !== null
            && ($goal->finished_on === null || $reading->day() <= $goal->finished_on->toDateString())));

        return [
            'id' => (int) $goal->id,
            'measure' => $goal->measure,
            'analyte' => $goal->analyte,
            'name' => $goal->name,
            'unit' => $goal->unit,
            ...self::target($goal),
            'clinician_name' => $goal->clinician_name,
            'set_on' => $goal->set_on->toDateString(),
            'target_date' => $goal->target_date?->toDateString(),
            'recheck_every' => $goal->recheck_every,
            'status' => $goal->status,
            'finished_on' => $goal->finished_on?->toDateString(),
            'visit_note' => $goal->visit_note,
            'progress' => PhrGoalProgress::of($goal, $readings, $today),
            'readings' => array_map(static fn (GoalReading $reading): array => $reading->toArray(), array_slice($shown, -$charted)),
        ];
    }

    /** @return array{direction: string, target_low: float|null, target_high: float|null, target_secondary: float|null} */
    public static function target(PhrGoal $goal): array
    {
        $number = static fn (?string $value): ?float => $value === null ? null : (float) $value;

        return [
            'direction' => $goal->direction,
            'target_low' => $number($goal->target_low),
            'target_high' => $number($goal->target_high),
            'target_secondary' => $number($goal->target_secondary),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{measure: string, analyte: string|null, name: string, unit: string|null}
     */
    private static function measured(array $input): array
    {
        $measure = (string) $input['measure'];
        if ($measure === PhrGoal::LAB) {
            $entry = LabAnalyteCatalog::ANALYTES[(string) ($input['analyte'] ?? '')] ?? throw ValidationException::withMessages(['analyte' => 'Choose a lab test.']);

            return ['measure' => $measure, 'analyte' => (string) $input['analyte'], 'name' => $entry['name'], 'unit' => $entry['unit']];
        }
        $name = trim((string) ($input['name'] ?? ''));
        $unit = trim((string) ($input['unit'] ?? '')) ?: null;
        if ($measure === PhrGoal::VITAL) {
            if ($name === '') {
                throw ValidationException::withMessages(['name' => 'Name what you want to measure.']);
            }
            // Under these names a reading is a weight or a blood pressure, which this goal would never count.
            if (PhrGoalReadings::isWeight($name) || PhrGoalReadings::isBloodPressure($name)) {
                throw ValidationException::withMessages(['name' => 'Choose Weight or Blood pressure instead.']);
            }

            return ['measure' => $measure, 'analyte' => null, 'name' => $name, 'unit' => $unit];
        }
        if ($measure === PhrGoal::WEIGHT) {
            $unit = PhrGoalReadings::weightUnit($unit) ?? throw ValidationException::withMessages(['unit' => 'Choose pounds or kilograms.']);

            return ['measure' => $measure, 'analyte' => null, 'name' => 'Weight', 'unit' => $unit];
        }

        return ['measure' => $measure, 'analyte' => null, 'name' => 'Blood pressure', 'unit' => 'mmHg'];
    }

    /** Called with the patient's row held, so no other goal can be written in between. */
    private static function refuseDuplicate(PhrPatient $patient, PhrGoal $goal): void
    {
        $others = PhrGoal::query()->where('patient_id', $patient->id)->where('status', '!=', PhrGoal::FINISHED)->where('measure', $goal->measure)
            ->when($goal->exists, static fn (Builder $query) => $query->whereKeyNot($goal->id))->get();
        if ($others->contains(static fn (PhrGoal $other): bool => $other->measureKey() === $goal->measureKey())) {
            throw ValidationException::withMessages(['measure' => "There is already a goal for {$goal->name}. Edit that one, or finish it first."]);
        }
    }

    /** Checked on the goal as it will be stored: an edit may change one of two dates. */
    private static function refuseImpossibleDates(PhrGoal $goal): void
    {
        if ($goal->target_date !== null && $goal->target_date->lt($goal->set_on) && $goal->isDirty(['target_date', 'set_on'])) {
            throw ValidationException::withMessages(['target_date' => 'The target date is after the day the goal was set.']);
        }
        if ($goal->finished_on !== null && $goal->finished_on->lt($goal->set_on)) {
            throw ValidationException::withMessages(['finished_on' => 'The goal cannot end before the day it was set.']);
        }
    }

    /** @param  list<array{medication_id?: int|null, text?: string|null}>  $plan */
    private static function replacePlan(PhrGoal $goal, array $plan): void
    {
        $items = [];
        foreach ($plan as $item) {
            $medication = isset($item['medication_id']) ? (int) $item['medication_id'] : null;
            $text = trim((string) ($item['text'] ?? ''));
            if ($medication !== null || $text !== '') {
                $items[] = ['medication_id' => $medication, 'body' => $medication === null ? $text : null];
            }
        }
        // Held in id order while they are named here, so none is deleted in between.
        $named = array_values(array_unique(array_filter(array_column($items, 'medication_id'))));
        sort($named);
        foreach ($named as $id) {
            $medication = self::standingMedications((int) $goal->patient_id)->find($id);
            // Also as it stands once locked: a review may have rejected it since it was read.
            if (! $medication instanceof PhrMedication || ! PhrRecordLifecycle::stands(PhrRowLock::refresh($medication))) {
                throw ValidationException::withMessages(['plan' => 'A medication in the plan is no longer in the record.']);
            }
        }
        PhrGoalPlanItem::query()->where('goal_id', $goal->id)->delete();
        foreach ($items as $position => $item) {
            PhrGoalPlanItem::query()->create([...$item, 'patient_id' => $goal->patient_id, 'goal_id' => $goal->id, 'position' => $position]);
        }
    }

    /** @return Builder<PhrMedication> */
    private static function standingMedications(int $patientId): Builder
    {
        $query = PhrMedication::query()->where('patient_id', $patientId)->where('review_status', '!=', PhrReviewStatus::REJECTED);
        PhrRecordLifecycle::scopeLive($query);

        return $query;
    }

    /** @return Collection<int, PhrMedication> the plan's medications that still stand, by id */
    private function planMedications(PhrGoal $goal): Collection
    {
        return self::standingMedications((int) $goal->patient_id)
            ->whereIn('id', PhrGoalPlanItem::query()->where('goal_id', $goal->id)->whereNotNull('medication_id')->pluck('medication_id'))
            ->get()->keyBy('id');
    }

    /**
     * @param  Collection<int, PhrMedication>  $medications
     * @return list<array{medication: array<string, mixed>|null, text: string|null}>
     */
    private function plan(PhrGoal $goal, Collection $medications): array
    {
        $plan = [];
        foreach ($goal->planItems()->get() as $item) {
            $medication = $item->medication_id === null ? null : $medications->get($item->medication_id);
            // A medication since taken out of the record leaves the plan with it.
            if ($item->medication_id !== null && $medication === null) {
                continue;
            }
            $plan[] = [
                'medication' => $medication === null ? null : [
                    'id' => (int) $medication->id,
                    ...$medication->only(['name', 'dose', 'dose_unit', 'route', 'frequency', 'as_needed', 'as_needed_reason', 'rate', 'status']),
                ],
                'text' => $item->body,
            ];
        }

        return $plan;
    }

    /** @return array<string, mixed>|null the range on the newest report that gives one */
    private function reportedRange(PhrPatient $patient, string $analyte): ?array
    {
        foreach (array_reverse($this->labs->trends($patient, [$analyte])[$analyte]['points']) as $point) {
            $range = self::range($point);
            if ($range !== null) {
                return $range;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $point  a PhrLabTrends point
     * @return array<string, mixed>|null
     */
    private static function range(array $point): ?array
    {
        return $point['range_min'] === null && $point['range_max'] === null ? null : array_intersect_key($point, array_flip([
            'at', 'range_min', 'range_max', 'range_min_inclusive', 'range_max_inclusive', 'source_range', 'source_unit', 'converted',
        ]));
    }

    /**
     * What happened since the goal was set, newest first: its readings, when the plan's
     * medications were started, and visits with whomever it was set with. Not every visit:
     * most have nothing to do with it.
     *
     * @param  list<GoalReading>  $readings
     * @param  array<string, mixed>  $progress
     * @param  Collection<int, PhrMedication>  $medications
     * @return list<array<string, mixed>>
     */
    private function events(PhrPatient $patient, PhrGoal $goal, array $readings, array $progress, Collection $medications): array
    {
        $from = $goal->set_on->toDateString();
        $to = $goal->finished_on?->toDateString() ?? '9999-12-31';
        $within = static fn (string $day): bool => $day >= $from && $day <= $to;
        // Of one day's events: the goal set before what followed, and finished after.
        $events = [['on' => $from, 'order' => 0, 'kind' => 'set', 'reading' => $progress['baseline']]];
        foreach ($readings as $reading) {
            if ($reading->problem === null && $within($reading->day())) {
                $events[] = ['on' => $reading->day(), 'order' => 2, 'kind' => 'reading', 'reading' => $reading->toArray(), 'met' => PhrGoalProgress::meets($goal, $reading), 'reached' => false];
            }
        }
        foreach ($events as $index => $event) {
            // The first of that day's to meet it.
            if ($event['kind'] === 'reading' && $event['met'] === true && $event['on'] === $progress['reached_on']) {
                $events[$index]['reached'] = true;
                break;
            }
        }
        foreach ($medications as $medication) {
            $started = ($medication->started_at ?? $medication->started_on)?->toDateString();
            if ($started !== null && $within($started)) {
                $events[] = ['on' => $started, 'order' => 1, 'kind' => 'medication', 'id' => (int) $medication->id, 'name' => $medication->name];
            }
        }
        if ($goal->clinician_name !== null) {
            foreach ($this->visits($patient)->get() as $visit) {
                $day = ($visit->visit_started_at ?? $visit->visit_date)?->toDateString();
                if ($day !== null && $within($day) && PhrGoal::fold($visit->provider_name) === PhrGoal::fold($goal->clinician_name)) {
                    $events[] = ['on' => $day, 'order' => 1, 'kind' => 'visit', 'id' => (int) $visit->id, 'name' => trim((string) $visit->visit_type) ?: 'Visit'];
                }
            }
        }
        if ($goal->status === PhrGoal::FINISHED && $goal->finished_on !== null) {
            $events[] = ['on' => $to, 'order' => 3, 'kind' => 'finished'];
        }
        // Built oldest first within a kind, so equal ones are turned round by their place.
        $order = [];
        foreach ($events as $place => $event) {
            $order[$place] = sprintf('%s %d %06d', $event['on'], $event['order'], $place);
        }
        arsort($order);
        $set = [];
        $rest = [];
        foreach (array_keys($order) as $place) {
            $event = $events[$place];
            unset($event['order']);
            if ($event['kind'] === 'set') {
                $set[] = $event;
            } else {
                $rest[] = $event;
            }
        }

        // The start stays, however many readings there are since.
        return [...array_slice($rest, 0, self::MAX_EVENTS - 1), ...$set];
    }

    /** @return Builder<PhrOfficeVisit> visits that happened */
    private function visits(PhrPatient $patient): Builder
    {
        $query = PhrOfficeVisit::query()->where('patient_id', $patient->id)->where('review_status', '!=', PhrReviewStatus::REJECTED)
            ->whereNotNull('provider_name')
            ->where(static fn (Builder $state) => $state->whereNull('encounter_state')->orWhereNotIn('encounter_state', ['cancelled', 'entered-in-error']));
        PhrRecordLifecycle::scopeLive($query);

        return $query->select(['id', 'patient_id', 'provider_name', 'visit_type', 'visit_started_at', 'visit_date']);
    }

    /** @return list<string> whom the patient has seen, most recently seen first */
    private function clinicians(PhrPatient $patient, CarbonImmutable $today): array
    {
        $seen = [];
        foreach ($this->visits($patient)->get() as $visit) {
            $name = trim((string) $visit->provider_name);
            $day = ($visit->visit_started_at ?? $visit->visit_date)?->toDateString() ?? '';
            if ($name !== '' && $day <= $today->toDateString() && $day >= ($seen[PhrGoal::fold($name)][0] ?? '')) {
                $seen[PhrGoal::fold($name)] = [$day, $name];
            }
        }
        rsort($seen);

        return array_slice(array_column($seen, 1), 0, self::MAX_CLINICIANS);
    }
}

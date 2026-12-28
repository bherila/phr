<?php

namespace App\Services\PHR\Goals;

use App\Models\PhrGoal;
use App\Models\PhrPatient;
use App\Models\PhrPatientVital;
use App\Services\PHR\Labs\LabReading;
use App\Services\PHR\Labs\PhrLabTrends;
use App\Support\PHR\PhrRecordLifecycle;
use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\VitalMetricResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The readings each goal counts, oldest first, from the record as it stands: not deleted, not
 * retracted, not rejected in review. A lab test is followed whatever each lab called it
 * (PhrLabTrends); weight in pounds and kilograms is one measurement; anything else counts only
 * readings of the same name in the same unit.
 */
final class PhrGoalReadings
{
    private const float POUNDS_PER_KILOGRAM = 2.2046226218;

    private const array POUNDS = ['lb', 'lbs', 'lb.', 'pound', 'pounds', '[lb_av]', '[lb_ap]'];

    private const array KILOGRAMS = ['kg', 'kgs', 'kg.', 'kilogram', 'kilograms'];

    public function __construct(
        private readonly PhrLabTrends $labs,
        private readonly VitalMetricResolver $metrics,
    ) {}

    /**
     * @param  iterable<PhrGoal>  $goals
     * @return array<int, list<GoalReading>> by goal id
     */
    public function forGoals(PhrPatient $patient, iterable $goals): array
    {
        $goals = collect($goals);
        $analytes = $goals->where('measure', PhrGoal::LAB)->pluck('analyte')->filter()->unique()->values()->all();
        $trends = $analytes === [] ? [] : $this->labs->trends($patient, $analytes);
        $vitals = $goals->contains(static fn (PhrGoal $goal): bool => $goal->measure !== PhrGoal::LAB) ? $this->vitals($patient) : collect();

        $readings = [];
        foreach ($goals as $goal) {
            $readings[(int) $goal->id] = $goal->measure === PhrGoal::LAB
                ? self::ofLab($trends[(string) $goal->analyte] ?? null)
                : $this->ofVitals($goal, $vitals);
        }

        return $readings;
    }

    /** @return Collection<int, PhrPatientVital> */
    public function vitals(PhrPatient $patient): Collection
    {
        $query = PhrPatientVital::query()->where('patient_id', $patient->id)->where('review_status', '!=', PhrReviewStatus::REJECTED);
        PhrRecordLifecycle::scopeLive($query);

        return $query->orderBy('id')->get();
    }

    /**
     * @param  Collection<int, PhrPatientVital>  $vitals
     * @return list<GoalReading>
     */
    public function ofVitals(PhrGoal $goal, Collection $vitals): array
    {
        $readings = [];
        foreach ($vitals as $vital) {
            if ($this->measureOf($vital) !== $goal->measure || ($goal->measure === PhrGoal::VITAL && PhrGoal::fold($vital->vital_name) !== PhrGoal::fold($goal->name))) {
                continue;
            }
            $reading = $this->ofVital($vital, $goal);
            if ($reading !== null) {
                $readings[] = $reading;
            }
        }

        return self::ordered($readings);
    }

    /** Which kind of goal counts a vital. */
    public function measureOf(PhrPatientVital $vital): string
    {
        if (array_column($this->metrics->metricCandidates($vital), 'key') === ['systolic_bp', 'diastolic_bp']) {
            return PhrGoal::BLOOD_PRESSURE;
        }

        return self::isWeight($vital->vital_name) ? PhrGoal::WEIGHT : PhrGoal::VITAL;
    }

    public static function isWeight(?string $name): bool
    {
        return preg_match('/^(body )?weight( measured)?$/', PhrGoal::fold($name)) === 1;
    }

    /** 'lb', 'kg' or null for a unit that is neither. */
    public static function weightUnit(?string $unit): ?string
    {
        return match (true) {
            in_array(PhrGoal::fold($unit), self::POUNDS, true) => 'lb',
            in_array(PhrGoal::fold($unit), self::KILOGRAMS, true) => 'kg',
            default => null,
        };
    }

    private function ofVital(PhrPatientVital $vital, PhrGoal $goal): ?GoalReading
    {
        $at = $vital->observed_at ?? $vital->vital_date?->copy()->startOfDay();
        if ($at === null) {
            return null;
        }
        $metrics = $this->metrics->metricCandidates($vital);
        $value = $metrics[0]['value'] ?? null;
        $secondary = $goal->measure === PhrGoal::BLOOD_PRESSURE ? ($metrics[1]['value'] ?? null) : null;
        $problem = null;
        if ($value === null) {
            $problem = GoalReading::NOT_NUMERIC;
        } elseif ($goal->measure === PhrGoal::BLOOD_PRESSURE) {
            foreach ($metrics as $metric) {
                $problem ??= str_replace(['[', ']'], '', PhrGoal::fold($metric['unit'])) === 'mmhg' ? null : GoalReading::OTHER_UNIT;
            }
        } elseif ($goal->measure === PhrGoal::WEIGHT) {
            $unit = self::weightUnit($vital->unit);
            $problem = $unit !== null ? null : (PhrGoal::fold($vital->unit) === '' ? GoalReading::NO_UNIT : GoalReading::OTHER_UNIT);
            if ($unit !== null && $unit !== $goal->unit) {
                $value = round($unit === 'kg' ? $value * self::POUNDS_PER_KILOGRAM : $value / self::POUNDS_PER_KILOGRAM, 1);
            }
        } elseif (PhrGoal::fold($vital->unit) !== PhrGoal::fold($goal->unit)) {
            $problem = PhrGoal::fold($vital->unit) === '' ? GoalReading::NO_UNIT : GoalReading::OTHER_UNIT;
        }
        // A number that is only in the text may be a limit there (">200 lb").
        $limit = $vital->value_numeric === null && preg_match('/^\s*([<>])\s*(=)?/', (string) $vital->vital_value, $parts) === 1
            ? $parts[1].($parts[2] ?? '')
            : null;

        return new GoalReading(
            type: 'vital',
            id: (int) $vital->id,
            at: CarbonImmutable::instance($at),
            dateOnly: $vital->observed_at === null,
            value: $problem === null ? $value : null,
            secondary: $problem === null ? $secondary : null,
            comparator: $problem === null ? $limit : null,
            problem: $problem,
            written: $problem === null ? null : $vital->displayValue(),
            writtenUnit: $problem === null ? null : $vital->displayUnit(),
            reviewStatus: $vital->review_status,
            recordedAt: $vital->created_at === null ? null : CarbonImmutable::instance($vital->created_at),
        );
    }

    /**
     * @param  array<string, mixed>|null  $trend  one of PhrLabTrends::trends()
     * @return list<GoalReading>
     */
    private static function ofLab(?array $trend): array
    {
        $readings = [];
        foreach ([...($trend['points'] ?? []), ...($trend['not_comparable'] ?? [])] as $point) {
            // Undated, it has no place in the goal's time.
            if ($point['at'] === null) {
                continue;
            }
            $problem = match ($point['reason'] ?? null) {
                null => null,
                LabReading::NO_UNIT => GoalReading::NO_UNIT,
                LabReading::OTHER_UNIT => GoalReading::OTHER_UNIT,
                default => GoalReading::NOT_NUMERIC,
            };
            $readings[] = new GoalReading(
                type: 'lab',
                id: (int) $point['result_id'],
                at: CarbonImmutable::parse($point['at']),
                dateOnly: (bool) $point['date_only'],
                value: $problem === null ? $point['value'] : null,
                comparator: $problem === null ? $point['comparator'] : null,
                problem: $problem,
                written: $problem === null ? null : $point['source_value'],
                writtenUnit: $problem === null ? null : $point['source_unit'],
                reviewStatus: $point['review_status'],
            );
        }

        return self::ordered($readings);
    }

    /**
     * @param  list<GoalReading>  $readings
     * @return list<GoalReading>
     */
    private static function ordered(array $readings): array
    {
        usort($readings, static fn (GoalReading $a, GoalReading $b): int => [$a->at->getTimestamp(), $a->id] <=> [$b->at->getTimestamp(), $b->id]);

        return $readings;
    }
}

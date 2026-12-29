<?php

namespace App\Services\PHR\Goals;

use App\Models\PhrGoal;
use App\Models\PhrLabResult;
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

        $recorded = self::recorded($goals, $trends);
        $readings = [];
        foreach ($goals as $goal) {
            $readings[(int) $goal->id] = $goal->measure === PhrGoal::LAB
                ? self::ofLab($trends[(string) $goal->analyte] ?? null, $recorded)
                : $this->ofVitals($goal, $vitals);
        }

        return $readings;
    }

    /**
     * When PHR first held the lab results dated the day a goal was set: only of those does
     * PhrGoalProgress ask whether the goal started from them. A measurement read from two sources
     * is one point under its newest record, and was held since the first of them came in.
     *
     * @param  Collection<array-key, PhrGoal>  $goals
     * @param  array<string, array<string, mixed>>  $trends
     * @return array<int, CarbonImmutable> by result id
     */
    private static function recorded(Collection $goals, array $trends): array
    {
        $shownAs = [];
        foreach ($goals as $goal) {
            if ($goal->measure !== PhrGoal::LAB || ! $goal->exists) {
                continue;
            }
            foreach ($trends[(string) $goal->analyte]['points'] ?? [] as $point) {
                if ($point['at'] !== null && str_starts_with($point['at'], $goal->set_on->toDateString())) {
                    $shownAs += array_fill_keys($point['result_ids'], (int) $point['result_id']);
                }
            }
        }
        $recorded = [];
        foreach ($shownAs === [] ? [] : PhrLabResult::query()->whereKey(array_keys($shownAs))->orderBy('created_at')->get(['id', 'created_at']) as $result) {
            if ($result->created_at !== null) {
                $recorded[$shownAs[(int) $result->id]] ??= CarbonImmutable::instance($result->created_at);
            }
        }

        return $recorded;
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

    /** Which kind of goal counts a vital, whether or not it can be compared with the target. */
    public function measureOf(PhrPatientVital $vital): string
    {
        if (self::isBloodPressure($vital->vital_name) || array_column($this->metrics->metricCandidates($vital), 'key') === ['systolic_bp', 'diastolic_bp']) {
            return PhrGoal::BLOOD_PRESSURE;
        }

        return self::isWeight($vital->vital_name) ? PhrGoal::WEIGHT : PhrGoal::VITAL;
    }

    public static function isWeight(?string $name): bool
    {
        return preg_match('/^(body )?weight( measured)?$/', PhrGoal::fold($name)) === 1;
    }

    /** A name for the pair of numbers, and not for one of them or their mean. */
    public static function isBloodPressure(?string $name): bool
    {
        $name = PhrGoal::fold($name);

        return preg_match('/\b(blood pressure|bp)\b/', $name) === 1
            && str_contains($name, 'systolic') === str_contains($name, 'diastolic')
            && preg_match('/\bmean\b/', $name) !== 1;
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
        [$value, $secondary, $problem] = $goal->measure === PhrGoal::BLOOD_PRESSURE ? self::pressure($vital) : [self::number($vital), null, null];
        if ($problem !== null) {
            // A blood pressure says what it lacks.
        } elseif ($value === null) {
            $problem = GoalReading::NOT_NUMERIC;
        } elseif ($goal->measure === PhrGoal::WEIGHT) {
            $unit = self::weightUnit($vital->unit);
            $problem = $unit !== null ? null : (PhrGoal::fold($vital->unit) === '' ? GoalReading::NO_UNIT : GoalReading::OTHER_UNIT);
            if ($unit !== null && $unit !== $goal->unit) {
                // To a tenth, as a scale shows it, so what the page says and whether the target is met agree.
                $value = round($unit === 'kg' ? $value * self::POUNDS_PER_KILOGRAM : $value / self::POUNDS_PER_KILOGRAM, 1);
            }
        } elseif ($goal->measure === PhrGoal::VITAL && PhrGoal::fold($vital->unit) !== PhrGoal::fold($goal->unit)) {
            $problem = PhrGoal::fold($vital->unit) === '' ? GoalReading::NO_UNIT : GoalReading::OTHER_UNIT;
        }
        // The text may say that its number is a limit (">200 lb"), also when the number is stored by itself.
        $limit = preg_match('/^\s*(?:([<>])\s*(=)?|([≤≥]))/u', (string) $vital->vital_value, $parts) === 1
            ? (isset($parts[3]) ? ['≤' => '<=', '≥' => '>='][$parts[3]] : $parts[1].($parts[2] ?? ''))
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
     * A vital's number, or null for anything that is not one: "65-75 kg" is two, and "190+ lb" may
     * be more. Only the reading's own unit may follow the number.
     */
    private static function number(PhrPatientVital $vital): ?float
    {
        if ($vital->value_numeric !== null) {
            return (float) $vital->value_numeric;
        }
        if (preg_match('/^\s*(?:[<>]\s*=?|[≤≥])?\s*(-?(?:\d+(?:\.\d+)?|\.\d+))(.*)$/us', (string) $vital->vital_value, $parts) !== 1) {
            return null;
        }

        $rest = PhrGoal::fold($parts[2]);
        $isUnit = $rest === PhrGoal::fold($vital->unit) || (self::weightUnit($rest) !== null && self::weightUnit($rest) === self::weightUnit($vital->unit));

        return $rest === '' || $isUnit ? (float) $parts[1] : null;
    }

    /**
     * A blood pressure's two numbers, or why it cannot be compared. One with no unit is in mmHg,
     * as everywhere in PHR (VitalMetricResolver).
     *
     * @return array{float|null, float|null, GoalReading::OTHER_UNIT|GoalReading::NOT_NUMERIC|GoalReading::INCOMPLETE|null}
     */
    private static function pressure(PhrPatientVital $vital): array
    {
        $text = (string) $vital->vital_value;
        $written = preg_match('/^\s*(?:[<>]\s*=?|[≤≥])?\s*(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)\s*(?:mm\s*\[?hg\]?)?\s*$/iu', $text, $parts) === 1 ? $parts : null;
        $first = $written !== null && $vital->value_numeric === null ? (float) $written[1] : self::number($vital);
        $second = $vital->value_numeric_secondary !== null ? (float) $vital->value_numeric_secondary : ($written === null ? null : (float) $written[2]);
        // A limit on the lower number has nowhere to be said.
        if ($first === null || $second === null || preg_match('/\/\s*[<>≤≥]/u', $text) === 1) {
            return [null, null, $first === null && $second === null ? GoalReading::NOT_NUMERIC : GoalReading::INCOMPLETE];
        }
        $unit = PhrGoal::fold($vital->unit) ?: 'mmhg';
        foreach ([$unit, PhrGoal::fold($vital->secondary_unit) ?: $unit] as $one) {
            if (str_replace(['[', ']'], '', $one) !== 'mmhg') {
                return [null, null, GoalReading::OTHER_UNIT];
            }
        }

        return [$first, $second, null];
    }

    /**
     * @param  array<string, mixed>|null  $trend  one of PhrLabTrends::trends()
     * @param  array<int, CarbonImmutable>  $recorded  recorded()'s
     * @return list<GoalReading>
     */
    private static function ofLab(?array $trend, array $recorded): array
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
                recordedAt: $recorded[(int) $point['result_id']] ?? null,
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

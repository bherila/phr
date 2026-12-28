<?php

namespace App\Services\PHR\Goals;

use App\Models\PhrGoal;
use Carbon\CarbonImmutable;

/**
 * How a goal is going, worked out from its readings each time it is read. It states facts (how
 * far, which way, since when) and passes no judgment: PHR suggests no target, and moving away
 * from one is said as plainly as moving toward it.
 *
 * "Under" and "over" leave the number itself out: 100 is not under 100. A weight is a number to
 * get to, so reaching it counts, and so do both ends of "between".
 */
final class PhrGoalProgress
{
    public const string FINISHED = 'finished';

    public const string PAUSED = 'paused';

    /** The newest reading is in a unit, or in words, that cannot be set against the target. */
    public const string NOT_COMPARABLE = 'not_comparable';

    public const string NO_READINGS = 'no_readings';

    /** Nothing new for longer than the person said they would wait to measure again. */
    public const string STALE = 'stale';

    /** The newest reading is the first to meet a target the goal did not start at. */
    public const string REACHED = 'reached';

    public const string ON_TARGET = 'on_target';

    public const string NOT_YET = 'not_yet';

    /**
     * @param  list<GoalReading>  $readings  oldest first
     * @return array{
     *     state: string, aim: 'reach'|'keep', latest: array<string, mixed>|null, baseline: array<string, mixed>|null,
     *     change: array{primary: float, secondary: float|null}|null, moving: 'toward'|'away'|'level'|null,
     *     gap: array{primary: float|null, secondary: float|null}|null, reached_on: string|null, streak: int,
     *     reading_count: int, recheck_by: string|null,
     *     blocked: array{type: string, id: int, at: string, problem: string, written: string|null, unit: string|null}|null
     * }
     */
    public static function of(PhrGoal $goal, array $readings, CarbonImmutable $today): array
    {
        $finishedOn = $goal->status === PhrGoal::FINISHED ? $goal->finished_on?->toDateString() : null;
        if ($finishedOn !== null) {
            $readings = array_values(array_filter($readings, static fn (GoalReading $reading): bool => $reading->day() <= $finishedOn));
        }
        // A reading with no known side of the target (">90" for under 100) is counted with those
        // that cannot be compared: nothing can be said from it.
        $met = array_map(static fn (GoalReading $reading): ?bool => self::meets($goal, $reading), $readings);
        $newest = $readings === [] ? null : $readings[array_key_last($readings)];
        $blocked = $newest !== null && $met[array_key_last($met)] === null ? $newest : null;
        $usable = array_values(array_filter($met, static fn (?bool $one): bool => $one !== null));
        $comparable = array_values(array_filter($readings, static fn (GoalReading $reading, int $at): bool => $met[$at] !== null, ARRAY_FILTER_USE_BOTH));

        $start = self::baselineAt($goal, $comparable);
        $baseline = $start === null ? null : $comparable[$start];
        $latest = $comparable === [] ? null : $comparable[array_key_last($comparable)];
        $lastAt = count($comparable) - 1;
        $reachedAt = null;
        if ($start !== null && $usable[$start] === false) {
            for ($at = $start + 1; $at <= $lastAt; $at++) {
                if ($usable[$at] === true) {
                    $reachedAt = $at;
                    break;
                }
            }
        }
        $streak = 0;
        for ($at = $lastAt; $at >= 0 && $usable[$at] === true; $at--) {
            $streak++;
        }
        $recheckBy = $goal->status === PhrGoal::ACTIVE ? self::recheckBy($goal, $newest) : null;

        return [
            'state' => match (true) {
                $goal->status === PhrGoal::FINISHED => self::FINISHED,
                $goal->status === PhrGoal::PAUSED => self::PAUSED,
                $blocked !== null => self::NOT_COMPARABLE,
                $latest === null => self::NO_READINGS,
                $recheckBy !== null && $today->toDateString() > $recheckBy->toDateString() => self::STALE,
                $usable[$lastAt] !== true => self::NOT_YET,
                $reachedAt === $lastAt => self::REACHED,
                default => self::ON_TARGET,
            },
            'aim' => $start !== null && $usable[$start] === true ? 'keep' : 'reach',
            'latest' => $latest?->toArray(),
            'baseline' => $baseline?->toArray(),
            'change' => $start === null || $start === $lastAt ? null : self::change($baseline, $latest),
            'moving' => $start === null || $start === $lastAt ? null : self::moving($goal, $baseline, $latest),
            'gap' => $latest !== null && $usable[$lastAt] === false ? self::gap($goal, $latest) : null,
            'reached_on' => $reachedAt === null ? null : $comparable[$reachedAt]->day(),
            'streak' => $streak,
            'reading_count' => count($comparable),
            'recheck_by' => $recheckBy?->toDateString(),
            'blocked' => $blocked === null ? null : [
                'type' => $blocked->type,
                'id' => $blocked->id,
                'at' => $blocked->at->toDateTimeString(),
                // A limit on the wrong side of the target has a value but says nothing about it.
                'problem' => $blocked->problem ?? 'limit',
                'written' => $blocked->written ?? $blocked->comparator.$blocked->value,
                'unit' => $blocked->problem === null ? $goal->unit : $blocked->writtenUnit,
            ],
        ];
    }

    /** The day to measure again by: so long after the newest reading, or after the goal was set. */
    public static function recheckBy(PhrGoal $goal, ?GoalReading $newest): ?CarbonImmutable
    {
        $every = PhrGoal::RECHECKS[(string) $goal->recheck_every] ?? null;
        if ($every === null) {
            return null;
        }
        $setOn = $goal->set_on->toDateString();
        $from = CarbonImmutable::parse($newest === null ? $setOn : max($newest->day(), $setOn));

        return $from->addDays($every[0])->addMonthsNoOverflow($every[1]);
    }

    /** Whether a reading meets the target; null when it cannot be told. */
    public static function meets(PhrGoal $goal, GoalReading $reading): ?bool
    {
        if ($reading->problem !== null || $reading->value === null) {
            return null;
        }
        $counts = $goal->measure === PhrGoal::WEIGHT;
        $low = self::number($goal->target_low);
        $high = self::number($goal->target_high);
        if ($goal->measure === PhrGoal::BLOOD_PRESSURE) {
            return self::both(
                self::under($reading->value, $reading->comparator, $high ?? INF, false),
                $reading->secondary === null ? null : self::under($reading->secondary, null, self::number($goal->target_secondary) ?? INF, false),
            );
        }

        return match ($goal->direction) {
            PhrGoal::UNDER => self::under($reading->value, $reading->comparator, $high ?? INF, $counts),
            PhrGoal::OVER => self::over($reading->value, $reading->comparator, $low ?? -INF, $counts),
            default => self::both(
                self::under($reading->value, $reading->comparator, $high ?? INF, true),
                self::over($reading->value, $reading->comparator, $low ?? -INF, true),
            ),
        };
    }

    private static function under(float $value, ?string $comparator, float $target, bool $inclusive): ?bool
    {
        return match ($comparator) {
            // Somewhere below the value, so under the target when the value is not above it.
            '<' => $value <= $target ? true : null,
            '<=' => ($inclusive ? $value <= $target : $value < $target) ? true : null,
            '>' => $value >= $target ? false : null,
            '>=' => ($inclusive ? $value > $target : $value >= $target) ? false : null,
            default => $inclusive ? $value <= $target : $value < $target,
        };
    }

    private static function over(float $value, ?string $comparator, float $target, bool $inclusive): ?bool
    {
        return self::under(-$value, $comparator === null ? null : strtr($comparator, ['<' => '>', '>' => '<']), -$target, $inclusive);
    }

    private static function both(?bool $first, ?bool $second): ?bool
    {
        if ($first === false || $second === false) {
            return false;
        }

        return $first === null || $second === null ? null : true;
    }

    /**
     * Where the goal starts from: the last reading before it was set, or else the first one
     * after. Of readings on the day itself, one PHR did not hold yet when the goal was set
     * counts as progress, not as the start.
     *
     * @param  list<GoalReading>  $readings  oldest first, each comparable
     */
    private static function baselineAt(PhrGoal $goal, array $readings): ?int
    {
        $setOn = $goal->set_on->toDateString();
        $start = null;
        foreach ($readings as $at => $reading) {
            $logged = $reading->day() === $setOn && $reading->recordedAt !== null && $goal->created_at !== null && $reading->recordedAt->gt($goal->created_at);
            if ($reading->day() > $setOn) {
                break;
            }
            // A later one of that day may still have been there when the goal was set.
            $start = $logged ? $start : $at;
        }

        return $start ?? ($readings === [] ? null : 0);
    }

    /** @return array{primary: float, secondary: float|null}|null */
    private static function change(GoalReading $from, GoalReading $to): ?array
    {
        // A limit is not a measurement to subtract from one.
        if (! $from->isMeasured() || ! $to->isMeasured()) {
            return null;
        }

        return [
            'primary' => self::clean((float) $to->value - (float) $from->value),
            'secondary' => $to->secondary === null || $from->secondary === null ? null : self::clean($to->secondary - $from->secondary),
        ];
    }

    /** @return 'toward'|'away'|'level'|null */
    private static function moving(PhrGoal $goal, GoalReading $from, GoalReading $to): ?string
    {
        if (! $from->isMeasured() || ! $to->isMeasured()) {
            return null;
        }
        $moved = self::clean(self::distance($goal, $from) - self::distance($goal, $to));

        return match (true) {
            $moved > 0.0 => 'toward',
            $moved < 0.0 => 'away',
            default => 'level',
        };
    }

    /** How far outside the target a measurement is, both numbers of a blood pressure together. */
    private static function distance(PhrGoal $goal, GoalReading $reading): float
    {
        $gap = self::gap($goal, $reading);

        return ($gap['primary'] ?? 0.0) + ($gap['secondary'] ?? 0.0);
    }

    /**
     * How far each number is from the target; null for one that meets it, or that is a limit.
     *
     * @return array{primary: float|null, secondary: float|null}|null
     */
    private static function gap(PhrGoal $goal, GoalReading $reading): ?array
    {
        if (! $reading->isMeasured()) {
            return null;
        }
        $value = (float) $reading->value;
        $low = self::number($goal->target_low);
        $high = self::number($goal->target_high);
        $counts = $goal->measure === PhrGoal::WEIGHT || $goal->direction === PhrGoal::BETWEEN;
        $primary = match (true) {
            $high !== null && ($counts ? $value > $high : $value >= $high) => self::clean($value - $high),
            $low !== null && ($counts ? $value < $low : $value <= $low) => self::clean($low - $value),
            default => null,
        };
        $second = self::number($goal->target_secondary);

        return [
            'primary' => $primary,
            'secondary' => $second !== null && $reading->secondary !== null && $reading->secondary >= $second ? self::clean($reading->secondary - $second) : null,
        ];
    }

    private static function number(?string $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    /** Without what binary subtraction adds: 5.7 - 5.6 is 0.1. */
    private static function clean(float $value): float
    {
        return round($value, 6) + 0.0;
    }
}

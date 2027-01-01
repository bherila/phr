<?php

namespace App\Services\PHR\Reminders;

use App\Models\PhrGoal;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrPatient;
use App\Models\PhrReminderState;
use App\Services\PHR\Goals\GoalReading;
use App\Services\PHR\Goals\PhrGoalProgress;
use App\Services\PHR\Goals\PhrGoalReadings;
use App\Services\PHR\Goals\PhrGoalService;
use App\Support\PHR\PhrRecordLifecycle;
use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\PhrRowLock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * What is coming up for a patient (#491), computed from the record on every read: nothing
 * here is stored, so an item can never disagree with the records it comes from. The one
 * stored thing is what a person did with an item (snoozed or dismissed it), kept in
 * phr_reminder_states by the item's stable key; it hides the item and changes nothing else.
 *
 * There are two rules, the refill and the recheck. PHR does not invent clinical schedules: an
 * item exists only where the patient's own record, or a goal the person set, states the date it
 * follows from. Immunizations carry no
 * next-dose date (only a dose number and series size), and visits and stays carry no
 * follow-up date or instruction field (only free-text plan and assessment), so neither
 * yields an item.
 *
 * Refill: for each standing, active medication, its most recent standing fill decides. When
 * that fill states a days' supply, the supply runs out on fill date + days' supply (due_on),
 * and the item shows from refill_reminder_lead_days before then until
 * refill_reminder_overdue_days after. A later fill replaces it (the later fill decides, and
 * without a days' supply yields nothing); so does the medication ending, or being due to
 * end by the day the supply runs out.
 *
 * Recheck: a goal in progress whose person asked to be reminded is due so long after its newest
 * reading (PhrGoalProgress::recheckBy()). The key names that reading as well as the day: a next
 * reading can be due the same day (a month after January 30 and 31), and dismissing one recheck
 * never hides the one after it. Only the browser's panel lists
 * these: reminders.list keeps to refills, whose shape its clients were given.
 *
 * @phpstan-type Reminder array{
 *     key: string,
 *     kind: string,
 *     title: string,
 *     due_on: string,
 *     remind_on: string,
 *     due_in_days: int,
 *     status: string,
 *     state: string,
 *     snoozed_until: string|null,
 *     medication: array{id: int, name: string},
 *     fill: array{id: int, filled_on: string, days_supply: int, pharmacy_name: string|null},
 * }
 * @phpstan-type Recheck array{
 *     key: string,
 *     kind: string,
 *     title: string,
 *     due_on: string,
 *     remind_on: string,
 *     due_in_days: int,
 *     status: string,
 *     state: string,
 *     snoozed_until: string|null,
 *     goal: array{id: int, name: string, measure: string, unit: string|null, direction: string, target_low: float|null, target_high: float|null, target_secondary: float|null},
 * }
 */
final class PhrReminderService
{
    public const string KIND_REFILL = 'refill';

    public const string KIND_RECHECK = 'recheck';

    /** How many days ahead a recheck shows, by how often it comes round. */
    private const array RECHECK_LEAD_DAYS = ['week' => 0, 'month' => 3, '3_months' => 14, '6_months' => 14, 'year' => 30];

    /** An item's state when nothing hides it: neither dismissed nor snoozed until a date still ahead. */
    public const string OPEN = 'open';

    /** An item key: its kind and the id of the record it follows from, and for a recheck the day it is due and the reading it counts from (0 for none). */
    public const string KEY_PATTERN = '(?:refill-[1-9][0-9]{0,18}|recheck-[1-9][0-9]{0,18}-[0-9]{8}-[0-9]{1,19})';

    public function __construct(private readonly PhrGoalReadings $goalReadings) {}

    /**
     * The patient's refills, soonest due first. Snoozed and dismissed items are left out
     * unless asked for.
     *
     * @return list<Reminder>
     */
    public function list(PhrPatient $patient, bool $includeHidden = false, ?CarbonImmutable $today = null): array
    {
        $today ??= self::today();

        return self::listed($patient, $this->refills($patient, $today), $includeHidden, $today);
    }

    /**
     * Refills and goals to measure again, as list().
     *
     * @return list<Reminder|Recheck>
     */
    public function listWithGoals(PhrPatient $patient, bool $includeHidden = false, ?CarbonImmutable $today = null): array
    {
        $today ??= self::today();
        $goals = PhrGoal::query()->where('patient_id', $patient->id)->where('status', PhrGoal::ACTIVE)->whereNotNull('recheck_every')->get();
        $readings = $goals->isEmpty() ? [] : $this->goalReadings->forGoals($patient, $goals);
        $rechecks = [];
        foreach ($goals as $goal) {
            $item = self::recheck($goal, $readings[(int) $goal->id], $today);
            if ($item !== null) {
                $rechecks[] = $item;
            }
        }

        return self::listed($patient, [...$this->refills($patient, $today), ...$rechecks], $includeHidden, $today);
    }

    /**
     * @template TItem of Reminder|Recheck
     *
     * @param  list<TItem>  $computed
     * @return list<TItem>
     */
    private static function listed(PhrPatient $patient, array $computed, bool $includeHidden, CarbonImmutable $today): array
    {
        $items = [];
        foreach ($computed as $item) {
            $items[$item['key']] = $item;
        }
        $states = $items === [] ? collect() : PhrReminderState::query()
            ->where('patient_id', $patient->id)
            ->whereIn('item_key', array_keys($items))
            ->get()
            ->keyBy('item_key');

        $listed = [];
        foreach ($items as $key => $item) {
            $state = $states->get($key);
            $item = self::withState($item, $state instanceof PhrReminderState ? $state : null, $today);
            if ($includeHidden || $item['state'] === self::OPEN) {
                $listed[] = $item;
            }
        }
        usort($listed, static fn (array $left, array $right): int => [$left['due_on'], $left['key']] <=> [$right['due_on'], $right['key']]);

        return $listed;
    }

    /**
     * Snooze an item until a date, dismiss it, or (status null) show it again. The item must
     * be one the record still yields: the patient, the medication and the fill it follows
     * from are re-read under their locks, and one deleted or withdrawn since the person's
     * page read it refuses the write (404). A recheck is re-read the same way, from its goal.
     *
     * @return Reminder|Recheck
     */
    public function decide(PhrPatient $patient, string $key, ?string $status, ?CarbonImmutable $snoozedUntil = null, ?CarbonImmutable $today = null): array
    {
        $today ??= self::today();

        return DB::transaction(function () use ($patient, $key, $status, $snoozedUntil, $today): array {
            $patient = PhrRowLock::refresh($patient);
            $item = $this->lockedRefill($patient, $key, $today) ?? $this->lockedRecheck($patient, $key, $today) ?? throw (new ModelNotFoundException)->setModel(PhrReminderState::class, [$key]);

            if ($status === null) {
                PhrReminderState::query()->where('patient_id', $patient->id)->where('item_key', $key)->delete();

                return self::withState($item, null, $today);
            }
            $state = PhrReminderState::query()->updateOrCreate(
                ['patient_id' => $patient->id, 'item_key' => $key],
                ['status' => $status, 'snoozed_until' => $status === PhrReminderState::SNOOZED ? $snoozedUntil?->toDateString() : null],
            );

            return self::withState($item, $state, $today);
        });
    }

    public static function leadDays(): int
    {
        return max(0, (int) config('phr.refill_reminder_lead_days', 7));
    }

    public static function overdueDays(): int
    {
        return max(0, (int) config('phr.refill_reminder_overdue_days', 30));
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today();
    }

    /** @return list<Reminder> */
    private function refills(PhrPatient $patient, CarbonImmutable $today): array
    {
        $medications = self::standing(PhrMedication::query()->where('patient_id', $patient->id))
            ->get()
            ->filter(static fn (PhrMedication $medication): bool => self::isActive($medication))
            ->keyBy('id');
        if ($medications->isEmpty()) {
            return [];
        }

        // The most recent fill of each medication decides, whether or not it states a supply:
        // the latest fill date, and of fills on one day the last written. Compared by day
        // here rather than ordered in SQL, where a stored time could outrank a later id.
        $latest = [];
        $fills = self::standing(PhrMedicationFill::query()->where('patient_id', $patient->id))
            ->whereIn('medication_id', $medications->keys()->all())
            ->get(['id', 'patient_id', 'medication_id', 'filled_on', 'days_supply', 'pharmacy_name', 'review_status', 'retracted_at']);
        foreach ($fills as $fill) {
            $current = $latest[(int) $fill->medication_id] ?? null;
            if ($current === null || self::order($fill) > self::order($current)) {
                $latest[(int) $fill->medication_id] = $fill;
            }
        }

        $items = [];
        foreach ($latest as $medicationId => $fill) {
            $item = self::refill($medications->get($medicationId), $fill, $today);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * The refill item `$key` names, from the medication and fill as they now stand, both
     * locked (the medication first, as a parent before its child). Null when the record
     * no longer yields it: a later fill came in, or the medication ended.
     *
     * @return Reminder|null
     */
    private function lockedRefill(PhrPatient $patient, string $key, CarbonImmutable $today): ?array
    {
        if (preg_match('/^'.self::KEY_PATTERN.'$/', $key) !== 1 || ! str_starts_with($key, self::KIND_REFILL.'-')) {
            return null;
        }
        $fill = self::standing(PhrMedicationFill::query()->where('patient_id', $patient->id))
            ->whereNotNull('medication_id')
            ->find((int) substr($key, strlen(self::KIND_REFILL) + 1));
        if (! $fill instanceof PhrMedicationFill) {
            return null;
        }
        $medication = PhrRowLock::parent($fill, 'medication');
        $fill = PhrRowLock::refresh($fill);
        // The fill may have been moved to another medication between the read and the locks:
        // the medication locked is then not the one it now belongs to. Locking that one would
        // take a parent after its child, so the item, which no longer applies, is refused.
        if (! $medication instanceof PhrMedication || (int) $fill->medication_id !== (int) $medication->id) {
            return null;
        }
        if ($medication->review_status === PhrReviewStatus::REJECTED || $fill->review_status === PhrReviewStatus::REJECTED || ! self::isActive($medication)) {
            return null;
        }
        $day = $fill->filled_on->toDateString();
        $later = self::standing(PhrMedicationFill::query()->where('patient_id', $patient->id))
            ->where('medication_id', $medication->id)
            ->whereKeyNot($fill->id)
            ->where(static fn (Builder $query) => $query->whereDate('filled_on', '>', $day)
                ->orWhere(static fn (Builder $query) => $query->whereDate('filled_on', $day)->where('id', '>', $fill->id)))
            ->exists();

        return $later ? null : self::refill($medication, $fill, $today);
    }

    /**
     * The recheck `$key` names, from its goal as it now stands, locked. Null when the goal no
     * longer asks for it: it ended, asks for none, or was measured since.
     *
     * @return Recheck|null
     */
    private function lockedRecheck(PhrPatient $patient, string $key, CarbonImmutable $today): ?array
    {
        if (preg_match('/^'.self::KEY_PATTERN.'$/', $key) !== 1 || ! str_starts_with($key, self::KIND_RECHECK.'-')) {
            return null;
        }
        $goal = PhrGoal::query()->where('patient_id', $patient->id)->find((int) explode('-', $key)[1]);
        if (! $goal instanceof PhrGoal) {
            return null;
        }
        $goal = PhrRowLock::refresh($goal);
        $item = self::recheck($goal, $this->goalReadings->forGoals($patient, [$goal])[(int) $goal->id], $today);

        return $item !== null && $item['key'] === $key ? $item : null;
    }

    /**
     * @param  list<GoalReading>  $readings
     * @return Recheck|null
     */
    private static function recheck(PhrGoal $goal, array $readings, CarbonImmutable $today): ?array
    {
        $newest = $readings === [] ? null : $readings[array_key_last($readings)];
        $dueOn = $goal->status === PhrGoal::ACTIVE ? PhrGoalProgress::recheckBy($goal, $newest) : null;
        if ($dueOn === null) {
            return null;
        }
        $remindOn = $dueOn->subDays(self::RECHECK_LEAD_DAYS[(string) $goal->recheck_every] ?? 0);
        if ($today->lt($remindOn)) {
            return null;
        }
        $name = in_array($goal->measure, [PhrGoal::WEIGHT, PhrGoal::BLOOD_PRESSURE], true) ? lcfirst($goal->name) : $goal->name;
        $dueIn = (int) $today->diffInDays($dueOn, false);

        return [
            'key' => self::KIND_RECHECK.'-'.$goal->id.'-'.$dueOn->format('Ymd').'-'.($newest->id ?? 0),
            'kind' => self::KIND_RECHECK,
            'title' => 'Recheck '.$name,
            'due_on' => $dueOn->toDateString(),
            'remind_on' => $remindOn->toDateString(),
            'due_in_days' => $dueIn,
            'status' => self::dueStatus($dueIn),
            'state' => self::OPEN,
            'snoozed_until' => null,
            'goal' => [
                'id' => (int) $goal->id,
                'name' => $goal->name,
                'measure' => $goal->measure,
                'unit' => $goal->unit,
                ...PhrGoalService::target($goal),
            ],
        ];
    }

    private static function dueStatus(int $dueIn): string
    {
        return match (true) {
            $dueIn > 0 => 'upcoming',
            $dueIn === 0 => 'due',
            default => 'overdue',
        };
    }

    /** @return array{0: string, 1: int} */
    private static function order(PhrMedicationFill $fill): array
    {
        return [$fill->filled_on->toDateString(), (int) $fill->id];
    }

    /** @return Reminder|null */
    private static function refill(?PhrMedication $medication, PhrMedicationFill $fill, CarbonImmutable $today): ?array
    {
        $supply = $fill->days_supply;
        if ($medication === null || $supply === null || $supply < 1) {
            return null;
        }
        $filledOn = self::date($fill->filled_on);
        $dueOn = $filledOn->addDays($supply);
        // A course that ends by the day the supply runs out needs no refill.
        $ends = $medication->ended_at ?? $medication->ended_on;
        if ($ends !== null && self::date($ends)->lte($dueOn)) {
            return null;
        }
        $remindOn = $dueOn->subDays(self::leadDays());
        if ($today->lt($remindOn) || $today->gt($dueOn->addDays(self::overdueDays()))) {
            return null;
        }
        $dueIn = (int) $today->diffInDays($dueOn, false);

        return [
            'key' => self::KIND_REFILL.'-'.$fill->id,
            'kind' => self::KIND_REFILL,
            'title' => 'Refill '.$medication->name,
            'due_on' => $dueOn->toDateString(),
            'remind_on' => $remindOn->toDateString(),
            'due_in_days' => $dueIn,
            'status' => self::dueStatus($dueIn),
            'state' => self::OPEN,
            'snoozed_until' => null,
            'medication' => ['id' => (int) $medication->id, 'name' => (string) $medication->name],
            'fill' => [
                'id' => (int) $fill->id,
                'filled_on' => $filledOn->toDateString(),
                'days_supply' => $supply,
                'pharmacy_name' => $fill->pharmacy_name,
            ],
        ];
    }

    /**
     * A snooze whose date has arrived no longer hides the item.
     *
     * @template TItem of Reminder|Recheck
     *
     * @param  TItem  $item
     * @return TItem
     */
    private static function withState(array $item, ?PhrReminderState $state, CarbonImmutable $today): array
    {
        $until = $state?->snoozed_until !== null ? self::date($state->snoozed_until) : null;
        $item['state'] = match (true) {
            $state?->status === PhrReminderState::DISMISSED => PhrReminderState::DISMISSED,
            $state?->status === PhrReminderState::SNOOZED && $until !== null && $until->gt($today) => PhrReminderState::SNOOZED,
            default => self::OPEN,
        };
        $item['snoozed_until'] = $item['state'] === PhrReminderState::SNOOZED ? $until?->toDateString() : null;

        return $item;
    }

    /** Running, by its status: an end date that has arrived has already made it completed. */
    private static function isActive(PhrMedication $medication): bool
    {
        return $medication->status === 'active';
    }

    /**
     * Standing records: not deleted (the global scope), not retracted, not rejected.
     *
     * @template TModel of PhrMedication|PhrMedicationFill
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function standing(Builder $query): Builder
    {
        PhrRecordLifecycle::scopeLive($query);

        return $query->where($query->getModel()->qualifyColumn('review_status'), '<>', PhrReviewStatus::REJECTED);
    }

    private static function date(DateTimeInterface $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->format('Y-m-d'));
    }
}

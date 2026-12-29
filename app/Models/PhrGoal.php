<?php

namespace App\Models;

use App\Services\PHR\Goals\PhrGoalProgress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A person's target for one measurement. How it is going is never stored: see
 * {@see PhrGoalProgress}, which reads it from the lab results and vitals.
 *
 * @property int $id
 * @property int $patient_id
 * @property int|null $created_by_user_id
 * @property string $measure
 * @property string|null $analyte
 * @property string $name
 * @property string|null $unit
 * @property string $direction
 * @property string|null $target_low
 * @property string|null $target_high
 * @property string|null $target_secondary
 * @property string|null $clinician_name
 * @property Carbon $set_on
 * @property Carbon|null $target_date
 * @property string|null $recheck_every
 * @property string $status
 * @property Carbon|null $finished_on
 * @property string|null $visit_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PhrGoal extends Model
{
    public const string LAB = 'lab';

    public const string WEIGHT = 'weight';

    public const string BLOOD_PRESSURE = 'blood_pressure';

    /** Anything else with a number, logged as a vital under the goal's name. */
    public const string VITAL = 'vital';

    public const array MEASURES = [self::LAB, self::WEIGHT, self::BLOOD_PRESSURE, self::VITAL];

    public const string UNDER = 'under';

    public const string OVER = 'over';

    public const string BETWEEN = 'between';

    public const array DIRECTIONS = [self::UNDER, self::OVER, self::BETWEEN];

    public const string ACTIVE = 'active';

    public const string PAUSED = 'paused';

    public const string FINISHED = 'finished';

    public const array STATUSES = [self::ACTIVE, self::PAUSED, self::FINISHED];

    /** How often to measure again => [days, months]. */
    public const array RECHECKS = [
        'week' => [7, 0],
        'month' => [0, 1],
        '3_months' => [0, 3],
        '6_months' => [0, 6],
        'year' => [0, 12],
    ];

    protected $table = 'phr_goals';

    protected $fillable = [
        'patient_id',
        'created_by_user_id',
        'measure',
        'analyte',
        'name',
        'unit',
        'direction',
        'target_low',
        'target_high',
        'target_secondary',
        'clinician_name',
        'set_on',
        'target_date',
        'recheck_every',
        'status',
        'finished_on',
        'visit_note',
    ];

    protected function casts(): array
    {
        return [
            'patient_id' => 'integer',
            'created_by_user_id' => 'integer',
            'target_low' => 'decimal:6',
            'target_high' => 'decimal:6',
            'target_secondary' => 'decimal:6',
            'set_on' => 'date',
            'target_date' => 'date',
            'finished_on' => 'date',
        ];
    }

    /** @return BelongsTo<PhrPatient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(PhrPatient::class, 'patient_id');
    }

    /** @return HasMany<PhrGoalPlanItem, $this> */
    public function planItems(): HasMany
    {
        return $this->hasMany(PhrGoalPlanItem::class, 'goal_id')->orderBy('position')->orderBy('id');
    }

    /** What the goal measures, so that two goals of one measurement can be told to be that. */
    public function measureKey(): string
    {
        return match ($this->measure) {
            self::LAB => 'lab:'.$this->analyte,
            self::VITAL => 'vital:'.self::fold($this->name),
            default => $this->measure,
        };
    }

    /**
     * Another goal of the patient for the same measurement that is not finished. There may be only
     * one, so whatever would add this goal, or take it up again, asks here first.
     */
    public function otherInProgress(int $patientId): ?self
    {
        return self::query()->where('patient_id', $patientId)->where('status', '!=', self::FINISHED)->where('measure', $this->measure)
            ->when($this->exists, fn (Builder $query): Builder => $query->whereKeyNot($this->getKey()))
            ->get()->first(fn (self $other): bool => $other->measureKey() === $this->measureKey());
    }

    /** A name or unit as it is compared: "Resting  Pulse" and "resting pulse" are one. */
    public static function fold(?string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $text)));
    }
}

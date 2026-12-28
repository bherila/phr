<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a person is doing about a goal: a medication of theirs, or a line of their own.
 *
 * @property int $id
 * @property int $patient_id
 * @property int $goal_id
 * @property int $position
 * @property int|null $medication_id
 * @property string|null $body
 */
class PhrGoalPlanItem extends Model
{
    protected $table = 'phr_goal_plan_items';

    protected $fillable = ['patient_id', 'goal_id', 'position', 'medication_id', 'body'];

    protected function casts(): array
    {
        return [
            'patient_id' => 'integer',
            'goal_id' => 'integer',
            'position' => 'integer',
            'medication_id' => 'integer',
        ];
    }

    /** @return BelongsTo<PhrGoal, $this> */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(PhrGoal::class, 'goal_id');
    }

    /** @return BelongsTo<PhrMedication, $this> */
    public function medication(): BelongsTo
    {
        return $this->belongsTo(PhrMedication::class, 'medication_id');
    }
}

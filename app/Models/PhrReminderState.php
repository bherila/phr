<?php

namespace App\Models;

use App\Services\PHR\Reminders\PhrReminderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A person's snooze or dismissal of one upcoming item (#491), by the item's stable key.
 * The item is computed from the record on every read ({@see PhrReminderService});
 * this row only hides it, and changes nothing in the record.
 *
 * @property int $id
 * @property int $patient_id
 * @property string $item_key
 * @property string $status
 * @property Carbon|null $snoozed_until
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PhrReminderState extends Model
{
    public const string SNOOZED = 'snoozed';

    public const string DISMISSED = 'dismissed';

    protected $table = 'phr_reminder_states';

    protected $fillable = [
        'patient_id',
        'item_key',
        'status',
        'snoozed_until',
    ];

    protected function casts(): array
    {
        return [
            'patient_id' => 'integer',
            'snoozed_until' => 'date',
        ];
    }

    /** @return BelongsTo<PhrPatient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(PhrPatient::class, 'patient_id');
    }
}

<?php

namespace App\Models;

use App\Support\Database\BinaryColumnCast;
use App\Traits\SerializesDatesAsLocal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The one canonical Sinus Sentinel feedback document for a respiratory event. Devices
 * derive their classifier examples from it; the event's `false_positive_at` and
 * `corrected_*` columns are its projection and are written in the same transaction
 * (PhrSinusEventFeedbackService is the only writer).
 *
 * @property int $id
 * @property int $phr_patient_id
 * @property int $respiratory_event_id
 * @property string $state
 * @property string|null $target_class
 * @property string|null $embedding little-endian f32 bytes
 * @property int|null $embedding_dim
 * @property string|null $model_version
 * @property float|null $peak_dbfs
 * @property float|null $mean_dbfs
 * @property float|null $noise_floor_dbfs
 * @property string|null $capture_device_id
 * @property string $actor_device_id
 * @property string $feedback_updated_at in TIMESTAMP_FORMAT, compared byte for byte
 * @property int $server_revision
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PhrRespiratoryEvent $respiratoryEvent
 */
class PhrSinusEventFeedback extends Model
{
    use SerializesDatesAsLocal;

    public const string STATE_NONE = 'none';

    public const string STATE_CONFIRMED = 'confirmed';

    public const string STATE_CORRECTED = 'corrected';

    public const string STATE_FALSE_POSITIVE = 'false_positive';

    /** @var list<string> */
    public const array STATES = [
        self::STATE_NONE,
        self::STATE_CONFIRMED,
        self::STATE_CORRECTED,
        self::STATE_FALSE_POSITIVE,
    ];

    /** UTC, fixed width, so byte order is time order: `2026-01-02T03:04:05.678901Z`. */
    public const string TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    /** The actor of a change that came through the legacy flag endpoint, which names no device. */
    public const string LEGACY_FLAG_ACTOR = 'legacy-flag';

    protected $table = 'phr_sinus_event_feedback';

    protected $fillable = [
        'phr_patient_id',
        'respiratory_event_id',
        'state',
        'target_class',
        'embedding',
        'embedding_dim',
        'model_version',
        'peak_dbfs',
        'mean_dbfs',
        'noise_floor_dbfs',
        'capture_device_id',
        'actor_device_id',
        'feedback_updated_at',
        'server_revision',
    ];

    /**
     * `embedding` is raw binary, so only the binary cast may touch it, and
     * `feedback_updated_at` is deliberately left as the text it was stored as.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'phr_patient_id' => 'integer',
            'respiratory_event_id' => 'integer',
            'embedding' => BinaryColumnCast::class,
            'embedding_dim' => 'integer',
            'peak_dbfs' => 'float',
            'mean_dbfs' => 'float',
            'noise_floor_dbfs' => 'float',
            'server_revision' => 'integer',
        ];
    }

    /** @return BelongsTo<PhrPatient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(PhrPatient::class, 'phr_patient_id');
    }

    /** @return BelongsTo<PhrRespiratoryEvent, $this> */
    public function respiratoryEvent(): BelongsTo
    {
        return $this->belongsTo(PhrRespiratoryEvent::class, 'respiratory_event_id');
    }
}

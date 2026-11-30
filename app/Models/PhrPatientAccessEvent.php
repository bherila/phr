<?php

namespace App\Models;

use App\Services\PHR\Access\PhrPatientAccessRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A person opening a shared patient's records in PHR (#492). Written by
 * {@see PhrPatientAccessRecorder}, one row for repeats of the same access within its window.
 * It names what was opened, never what it says.
 *
 * @property int $id
 * @property int $patient_id
 * @property int|null $user_id
 * @property string $kind
 * @property string|null $resource_type
 * @property int|null $resource_id
 * @property Carbon $occurred_at
 * @property string $dedup_key
 * @property-read User|null $user
 */
class PhrPatientAccessEvent extends Model
{
    /** A record list or a record. */
    public const string VIEWED = 'viewed';

    /** A stored file opened in the browser or downloaded: a document, or an imaging study. */
    public const string DOWNLOADED = 'downloaded';

    /** An interoperability export created or downloaded. */
    public const string EXPORTED = 'exported';

    /** A native backup created or downloaded. */
    public const string BACKED_UP = 'backed_up';

    /** @var list<string> */
    public const array KINDS = [
        self::VIEWED,
        self::DOWNLOADED,
        self::EXPORTED,
        self::BACKED_UP,
    ];

    public $timestamps = false;

    protected $table = 'phr_patient_access_events';

    protected $fillable = [
        'patient_id',
        'user_id',
        'kind',
        'resource_type',
        'resource_id',
        'occurred_at',
        'dedup_key',
    ];

    protected function casts(): array
    {
        return [
            'patient_id' => 'integer',
            'user_id' => 'integer',
            'resource_id' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<PhrPatient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(PhrPatient::class, 'patient_id');
    }
}

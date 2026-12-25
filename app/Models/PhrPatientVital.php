<?php

namespace App\Models;

use App\Models\Concerns\SoftDeletesWithIdentity;
use App\Support\PHR\MeasuredValue;
use App\Traits\SerializesDatesAsLocal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $patient_id
 * @property int $user_id
 * @property string|null $import_source
 * @property string|null $external_id
 * @property int|null $source_document_id
 * @property string $review_status
 * @property string|null $vital_name
 * @property Carbon|null $vital_date
 * @property Carbon|null $observed_at
 * @property string|null $vital_value
 * @property string|null $value_numeric
 * @property string|null $value_numeric_secondary
 * @property string|null $unit
 * @property string|null $secondary_unit
 * @property string|null $body_site
 * @property string|null $source
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PhrPatientVital extends Model
{
    use SerializesDatesAsLocal;
    use SoftDeletesWithIdentity;

    protected $table = 'phr_patient_vitals';

    protected $fillable = [
        'patient_id',
        'user_id',
        'import_source',
        'external_id',
        'source_document_id',
        'review_status',
        'vital_name',
        'vital_date',
        'observed_at',
        'vital_value',
        'value_numeric',
        'value_numeric_secondary',
        'unit',
        'secondary_unit',
        'body_site',
        'source',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'retracted_at' => 'datetime',
            'patient_id' => 'integer',
            'user_id' => 'integer',
            'source_document_id' => 'integer',
            'vital_date' => 'date',
            'observed_at' => 'datetime',
            'value_numeric' => 'decimal:10',
            'value_numeric_secondary' => 'decimal:10',
        ];
    }

    /** @return BelongsTo<PhrPatient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(PhrPatient::class, 'patient_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<PhrDocument, $this> */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(PhrDocument::class, 'source_document_id');
    }

    /**
     * The reading as a person should see it, to go beside its unit: a two-part one (blood
     * pressure) as systolic/diastolic, else the recorded text without the unit a source wrote in
     * it as well, else the number, without the zeros its column pads it with. Two parts in
     * different units each carry their own, and displayUnit() then gives none to add.
     */
    public function displayValue(): ?string
    {
        $number = static fn (mixed $value): ?string => match (true) {
            $value === null || $value === '' => null,
            str_contains((string) $value, '.') => rtrim(rtrim((string) $value, '0'), '.'),
            default => (string) $value,
        };
        $primary = $number($this->value_numeric);
        $secondary = $number($this->value_numeric_secondary);
        if ($primary !== null && $secondary !== null) {
            return self::unitsDiffer($this->unit, $this->secondary_unit) ? "{$primary} {$this->unit} / {$secondary} {$this->secondary_unit}" : $primary.'/'.$secondary;
        }
        $text = trim((string) $this->vital_value);

        return $text === '' ? $primary : MeasuredValue::withoutUnit($text, $this->unit);
    }

    /** The unit to show beside displayValue(). */
    public function displayUnit(): ?string
    {
        // Where a part is only a limit (">200 mmHg / 13.3 kPa"), the text states both units.
        $stated = ($this->value_numeric !== null && $this->value_numeric_secondary !== null)
            || str_contains((string) $this->vital_value, (string) $this->secondary_unit);

        return $stated && self::unitsDiffer($this->unit, $this->secondary_unit) ? null : $this->unit ?? $this->secondary_unit;
    }

    /** Whether a two-part reading's parts are in different units: "mmHg" and "mm[Hg]" are one. */
    public static function unitsDiffer(?string $unit, ?string $secondaryUnit): bool
    {
        $plain = static fn (?string $unit): string => mb_strtolower(str_replace(['[', ']', ' '], '', (string) $unit));
        [$first, $second] = [$plain($unit), $plain($secondaryUnit)];

        return $first !== '' && $second !== '' && $first !== $second;
    }

    /**
     * @param  Builder<PhrPatientVital>  $query
     * @return Builder<PhrPatientVital>
     */
    public function scopeForPatient(Builder $query, int $patientId): Builder
    {
        return $query->where('patient_id', $patientId);
    }

    /**
     * @param  Builder<PhrPatientVital>  $query
     * @return Builder<PhrPatientVital>
     */
    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\SoftDeletesWithIdentity;
use App\Support\PHR\PhrVisitParticipants;
use App\Traits\SerializesDatesAsLocal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $patient_id
 * @property int $user_id
 * @property string|null $import_source
 * @property string|null $external_id
 * @property int|null $source_document_id
 * @property string $review_status
 * @property Carbon|null $visit_date
 * @property Carbon|null $visit_started_at
 * @property Carbon|null $visit_ended_at
 * @property string|null $visit_type
 * @property string|null $provider_name
 * @property string|null $provider_specialty
 * @property string|null $facility_name
 * @property string|null $chief_complaint
 * @property string|null $assessment
 * @property string|null $plan
 * @property string|null $subjective
 * @property string|null $objective
 * @property array<int, array{code: string, description: string}>|null $icd10_codes
 * @property array<int, array{code: string, description: string}>|null $cpt_codes
 * @property string|null $raw_text
 * @property string|null $encounter_category
 * @property string|null $encounter_status
 * @property list<array<string, string|bool|null>>|null $encounter_diagnoses
 * @property string|null $visit_date_source
 * @property string|null $visit_started_source
 * @property string|null $visit_started_precision
 * @property string|null $visit_started_timezone
 * @property string|null $visit_ended_source
 * @property string|null $visit_ended_precision
 * @property string|null $visit_ended_timezone
 * @property string|null $encounter_class
 * @property string|null $encounter_state
 * @property string|null $location
 * @property string|null $admit_source
 * @property string|null $admit_source_text
 * @property string|null $discharge_disposition
 * @property string|null $discharge_disposition_text
 * @property string|null $participants_digest
 * @property-read Collection<int, PhrOfficeVisitParticipant> $participants
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PhrOfficeVisit extends Model
{
    use SerializesDatesAsLocal;
    use SoftDeletesWithIdentity;

    protected $fillable = [
        'patient_id',
        'user_id',
        'import_source',
        'external_id',
        'fhir_withdrawn_at',
        'source_document_id',
        'review_status',
        'visit_date',
        'visit_started_at',
        'visit_ended_at',
        'visit_type',
        'provider_name',
        'provider_specialty',
        'facility_name',
        'chief_complaint',
        'assessment',
        'plan',
        'subjective',
        'objective',
        'icd10_codes',
        'cpt_codes',
        'raw_text',
        'encounter_category',
        'encounter_status',
        'encounter_diagnoses',
        'visit_date_source',
        'visit_started_source',
        'visit_started_precision',
        'visit_started_timezone',
        'visit_ended_source',
        'visit_ended_precision',
        'visit_ended_timezone',
        'encounter_class',
        'encounter_state',
        'location',
        'admit_source',
        'admit_source_text',
        'discharge_disposition',
        'discharge_disposition_text',
    ];

    /**
     * The care team a fill() was given, written once the visit is saved. Null when the
     * fill named no team, or named the one the visit already has.
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $pendingParticipants = null;

    /**
     * Coded encounter columns added after the EHI encounter context (#410). See
     * PhrEncounterVocabulary for their values.
     */
    public const array ENCOUNTER_CORE = [
        'encounter_class',
        'encounter_state',
        'location',
        'admit_source',
        'admit_source_text',
        'discharge_disposition',
        'discharge_disposition_text',
    ];

    /** What a source said about one date: the text it was read from, and its zone. */
    public const array DATE_PROVENANCE = [
        'visit_date' => ['visit_date_source'],
        'visit_started_at' => ['visit_started_source', 'visit_started_precision', 'visit_started_timezone'],
        'visit_ended_at' => ['visit_ended_source', 'visit_ended_precision', 'visit_ended_timezone'],
    ];

    /**
     * An edited date must not keep the provenance of the date it replaced, or an
     * export would treat a person's own time as an unzoned source wall clock.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function fill(array $attributes): static
    {
        // The care team (#412) is not a column: `participants` replaces the visit's whole
        // list. Its digest is, so a changed team is a change to the visit, and an
        // unchanged one is not.
        $participants = null;
        if (array_key_exists('participants', $attributes)) {
            $participants = PhrVisitParticipants::normalize($attributes['participants']);
            unset($attributes['participants']);
        }

        parent::fill($attributes);

        foreach (self::DATE_PROVENANCE as $column => $provenance) {
            if (array_key_exists($column, $attributes) && $this->isDirty($column)) {
                foreach ($provenance as $described) {
                    if (! array_key_exists($described, $attributes)) {
                        $this->setAttribute($described, null);
                    }
                }
            }
        }

        if ($participants !== null) {
            $this->setAttribute('participants_digest', PhrVisitParticipants::digest($participants));
            $this->pendingParticipants = $this->isDirty('participants_digest') || ! $this->exists ? $participants : null;
            // provider_name stays the denormalised primary attending, so search, the PDF
            // summary and the narrative exports keep naming them. A writer that names a
            // provider itself keeps it; a team with no attending leaves it as it is.
            $provider = PhrVisitParticipants::providerName($participants);
            $named = $attributes['provider_name'] ?? null;
            if ($provider !== null && (! is_string($named) || trim($named) === '')) {
                $this->setAttribute('provider_name', mb_substr($provider, 0, 255));
            }
        }

        return $this;
    }

    /**
     * A save that replaces the care team writes the visit (its participants_digest) and
     * the team's rows in one transaction, with the visit row locked before it is
     * written. Two replacements of one team then run one after the other, so the rows
     * stored are always the team the digest describes, whichever path wrote it: the
     * browser, the agent API or an import. A save that leaves the team alone is
     * unchanged.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if ($this->pendingParticipants === null) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options): bool {
            if ($this->exists) {
                static::query()->withoutGlobalScopes()->whereKey($this->getKey())->lockForUpdate()->value($this->getKeyName());
            }

            return parent::save($options);
        });
    }

    protected static function booted(): void
    {
        static::saved(static function (self $visit): void {
            $participants = $visit->pendingParticipants;
            if ($participants === null) {
                return;
            }
            $visit->pendingParticipants = null;
            $visit->participants()->delete();
            if ($participants !== []) {
                $now = $visit->freshTimestampString();
                PhrOfficeVisitParticipant::query()->insert(array_map(static fn (array $member): array => [
                    ...$member,
                    'patient_id' => $visit->patient_id,
                    'office_visit_id' => $visit->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $participants));
            }
            $visit->unsetRelation('participants');
        });
    }

    /**
     * Whether a stored end time is a wall clock in a zone nobody recorded. It is shown
     * as written, but an export must not state it as UTC, so it exports the date alone.
     * Null is a record from before zones were recorded, or a time a person entered.
     */
    public function endZoneIsUnrecorded(): bool
    {
        return in_array($this->visit_ended_timezone, ['local', 'unspecified'], true);
    }

    /** The same for the start, which falls back to the visit's date when it has no time. */
    public function startZoneIsUnrecorded(): bool
    {
        return in_array($this->visit_started_timezone, ['local', 'unspecified'], true)
            || ($this->visit_started_at === null && $this->visit_date_source !== null);
    }

    protected function casts(): array
    {
        return [
            'retracted_at' => 'datetime',
            'patient_id' => 'integer',
            'user_id' => 'integer',
            'source_document_id' => 'integer',
            'visit_date' => 'date',
            'visit_started_at' => 'datetime',
            'visit_ended_at' => 'datetime',
            'icd10_codes' => 'array',
            'cpt_codes' => 'array',
            'encounter_diagnoses' => 'array',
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
     * The care team, in the source's order.
     *
     * @return HasMany<PhrOfficeVisitParticipant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(PhrOfficeVisitParticipant::class, 'office_visit_id')->orderBy('id');
    }

    /** @return BelongsToMany<PhrEob, $this> */
    public function eobs(): BelongsToMany
    {
        return $this->belongsToMany(PhrEob::class, 'phr_office_visit_eobs', 'office_visit_id', 'eob_id')
            ->withPivot('patient_id')
            ->withTimestamps();
    }

    /** @return BelongsToMany<PhrDicomStudy, $this> */
    public function imagingStudies(): BelongsToMany
    {
        return $this->belongsToMany(PhrDicomStudy::class, 'phr_office_visit_dicom_studies', 'office_visit_id', 'dicom_study_id')
            ->withPivot('patient_id')
            ->withTimestamps();
    }

    /*
     * The records made during this encounter (#411). A link is evidence: see
     * PhrEncounterLinks, which writes and reads them.
     */

    /** @return BelongsToMany<PhrDocument, $this> */
    public function linkedDocuments(): BelongsToMany
    {
        return $this->belongsToMany(PhrDocument::class, 'phr_office_visit_documents', 'office_visit_id', 'document_id')
            ->withPivot('patient_id')
            ->withTimestamps();
    }

    /** @return BelongsToMany<PhrLabResult, $this> */
    public function linkedLabResults(): BelongsToMany
    {
        return $this->belongsToMany(PhrLabResult::class, 'phr_office_visit_lab_results', 'office_visit_id', 'lab_result_id')
            ->withPivot('patient_id')
            ->withTimestamps();
    }

    /** @return BelongsToMany<PhrPatientVital, $this> */
    public function linkedVitals(): BelongsToMany
    {
        return $this->belongsToMany(PhrPatientVital::class, 'phr_office_visit_vitals', 'office_visit_id', 'vital_id')
            ->withPivot('patient_id')
            ->withTimestamps();
    }

    /** @return BelongsToMany<PhrMedication, $this> */
    public function linkedMedications(): BelongsToMany
    {
        return $this->belongsToMany(PhrMedication::class, 'phr_office_visit_medications', 'office_visit_id', 'medication_id')
            ->withPivot('patient_id')
            ->withTimestamps();
    }

    /** @return BelongsToMany<PhrProcedure, $this> */
    public function linkedProcedures(): BelongsToMany
    {
        return $this->belongsToMany(PhrProcedure::class, 'phr_office_visit_procedures', 'office_visit_id', 'procedure_id')
            ->withPivot('patient_id')
            ->withTimestamps();
    }

    /** @return HasMany<PhrMedicationTransition, $this> what happened to each home medication during the stay (#414) */
    public function medicationTransitions(): HasMany
    {
        return $this->hasMany(PhrMedicationTransition::class, 'office_visit_id');
    }
}

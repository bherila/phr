<?php

namespace App\Services\PHR\Encounters;

use App\Models\PhrDocument;
use App\Models\PhrEpisode;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrMedicationTransition;
use App\Models\PhrOfficeVisit;
use App\Models\PhrOfficeVisitParticipant;
use App\Models\PhrPatient;
use App\Models\PhrPatientVital;
use App\Models\PhrProcedure;
use App\Support\PHR\PhrClinicalNote;
use App\Support\PHR\PhrEncounterVocabulary;
use App\Support\PHR\PhrLabReferenceRangeNotation;
use App\Support\PHR\PhrMedicationCategory;
use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\PhrVisitParticipants;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One summary of a visit or hospital stay (#493), to hand to a primary care doctor: the stay's
 * dates, facility and class, its care team, the encounters its episodes of care group with it,
 * what happened to each home medication, the labs, vitals and procedures attached to it or dated
 * inside it, and its attached clinical notes and documents. The visit page, its PDF and the
 * agent's `office_visits.summary` all read this, so they say the same thing.
 *
 * Only standing records are read: retracted and deleted ones are left out, and so are rejected
 * ones, which a person refused. A record still pending review is kept and carries its
 * review_status, so every reader labels it; `pending_review_count` counts them.
 *
 * Labs, vitals and procedures come from two places, told apart by `attached`: the records linked
 * to this visit, and those dated inside the stay's window (PhrLinkSuggestions::window, no margin)
 * that no visit holds. One another visit holds belongs to that visit and is left out. Documents
 * and notes are the attached ones only, and are read only with documents access.
 *
 * Each section holds at most SECTION_LIMIT items, by date, with the total it found.
 *
 * @phpstan-type Section array{items: list<array<string, mixed>>, total: int}
 */
final class PhrStaySummary
{
    public const int SECTION_LIMIT = 200;

    /** Encounter classes of a stay in a facility, as opposed to a visit (as the FHIR export reads them). */
    public const array STAY_CLASSES = ['IMP', 'ACUTE', 'NONAC', 'OBSENC', 'SS'];

    /** HL7 v3 ParticipationType roles as the visit page names them; PART names no role of its own. */
    private const array ROLE_LABELS = [
        'ATND' => 'Attending',
        'CON' => 'Consultant',
        'ADM' => 'Admitting',
        'DIS' => 'Discharging',
        'PPRF' => 'Primary performer',
        'SPRF' => 'Secondary performer',
    ];

    public function __construct(
        private PhrEncounterLinks $links,
        private PhrEpisodeLinks $episodes,
    ) {}

    /**
     * The summary of one of the patient's standing visits; a visit that is not the patient's, or
     * was withdrawn, is a 404.
     *
     * @return array<string, mixed>
     */
    public function build(PhrPatient $patient, int $visitId, bool $documents = true, ?CarbonInterface $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $patientId = (int) $patient->id;
        $visit = PhrOfficeVisit::query()
            ->where('patient_id', $patientId)
            ->whereNull('retracted_at')
            ->with('participants')
            ->findOrFail($visitId);
        $window = PhrLinkSuggestions::window($visit, 0, $now);

        [$episodes, $encounters] = $this->encounters($patientId, $visit);
        $summary = [
            'title' => in_array($visit->encounter_class, self::STAY_CLASSES, true) ? 'Hospital stay summary' : 'Visit summary',
            'generated_at' => CarbonImmutable::instance($now)->toDateTimeString(),
            'patient' => [
                'id' => $patientId,
                'name' => $this->patientName($patient),
                'birth_date' => $patient->birth_date?->toDateString(),
            ],
            'stay' => $this->stay($visit),
            'window' => $window === null ? null : ['from' => $window['from'], 'to' => $window['to'], 'open' => $window['open']],
            'care_team' => $this->section($visit->participants->map(fn (PhrOfficeVisitParticipant $member): array => $this->member($member))->all()),
            'episodes' => $this->section($episodes),
            'encounters' => $this->section($encounters),
            'medication_changes' => $this->section($this->medicationChanges($patientId, (int) $visit->id)),
            'lab_results' => $this->datedRecords($patientId, (int) $visit->id, $window, 'lab-result', PhrLabResult::class, fn (PhrLabResult $lab): array => [
                'name' => $this->text($lab->analyte) ?? $this->text($lab->test_name) ?? 'Lab result',
                'panel' => $this->text($lab->analyte) !== null && $this->text($lab->test_name) !== $this->text($lab->analyte) ? $this->text($lab->test_name) : null,
                'value' => $this->text($lab->displayValue()),
                'unit' => $this->text($lab->unit),
                'abnormal_flag' => $this->text($lab->abnormal_flag),
                'reference_range' => $this->text($lab->reference_range_text) ?? $this->text(PhrLabReferenceRangeNotation::fromBounds($lab)),
            ]),
            'vitals' => $this->datedRecords($patientId, (int) $visit->id, $window, 'vital', PhrPatientVital::class, fn (PhrPatientVital $vital): array => [
                'name' => $this->text($vital->vital_name) ?? 'Vital sign',
                'value' => $this->vitalValue($vital),
                'unit' => $this->text($vital->unit),
            ]),
            'procedures' => $this->datedRecords($patientId, (int) $visit->id, $window, 'procedure', PhrProcedure::class, fn (PhrProcedure $procedure): array => [
                'name' => $this->text($procedure->name) ?? 'Procedure',
                'status' => $this->text($procedure->status),
                'performer_name' => $this->text($procedure->performer_name),
            ]),
        ];
        if ($documents) {
            $summary['clinical_notes'] = $this->documents($patientId, (int) $visit->id, true);
            $summary['documents'] = $this->documents($patientId, (int) $visit->id, false);
        }
        $summary['pending_review_count'] = $this->pendingCount($summary);

        return $summary;
    }

    private function patientName(PhrPatient $patient): string
    {
        foreach ($patient->real_names ?? [] as $name) {
            if (trim($name) !== '') {
                return trim($name);
            }
        }

        return $this->text($patient->display_name) ?? 'Patient '.$patient->id;
    }

    /** @return array<string, mixed> */
    private function stay(PhrOfficeVisit $visit): array
    {
        $class = $visit->encounter_class;
        $state = $visit->encounter_state;

        return [
            'id' => (int) $visit->id,
            'review_status' => $visit->review_status,
            'visit_type' => $this->text($visit->visit_type),
            'visit_date' => $visit->visit_date?->toDateString(),
            'started_at' => $visit->visit_started_at?->toDateTimeString(),
            'ended_at' => $visit->visit_ended_at?->toDateTimeString(),
            'encounter_class' => $class,
            'encounter_class_label' => $this->classLabel($class),
            'encounter_state' => $state,
            'encounter_state_label' => $state === null ? null : ucfirst(str_replace('-', ' ', $state)),
            'facility_name' => $this->text($visit->facility_name),
            'location' => $this->text($visit->location),
            'provider_name' => $this->text($visit->provider_name),
            'admitted_from' => $this->text($visit->admit_source_text)
                ?? ($visit->admit_source === null ? null : (PhrEncounterVocabulary::ADMIT_SOURCES[$visit->admit_source] ?? $visit->admit_source)),
            'discharged_to' => $this->text($visit->discharge_disposition_text)
                ?? ($visit->discharge_disposition === null ? null : (PhrEncounterVocabulary::DISCHARGE_DISPOSITIONS[$visit->discharge_disposition] ?? $visit->discharge_disposition)),
            'chief_complaint' => $this->text($visit->chief_complaint),
            'assessment' => $this->text($visit->assessment),
            'plan' => $this->text($visit->plan),
            'diagnoses' => $this->diagnoses($visit),
        ];
    }

    /**
     * The diagnoses the visit records: its encounter diagnoses, then any ICD-10 code they do not
     * already name.
     *
     * @return list<array{code: string|null, name: string|null, primary: bool}>
     */
    private function diagnoses(PhrOfficeVisit $visit): array
    {
        $diagnoses = [];
        $codes = [];
        foreach ($visit->encounter_diagnoses ?? [] as $diagnosis) {
            $code = $this->text($diagnosis['code'] ?? null);
            $name = $this->text($diagnosis['name'] ?? null);
            if ($code === null && $name === null) {
                continue;
            }
            $diagnoses[] = ['code' => $code, 'name' => $name, 'primary' => ($diagnosis['primary'] ?? null) === true];
            if ($code !== null) {
                $codes[strtoupper($code)] = true;
            }
        }
        foreach ($visit->icd10_codes ?? [] as $entry) {
            $code = $this->text($entry['code']);
            $name = $this->text($entry['description']);
            if (($code === null && $name === null) || ($code !== null && isset($codes[strtoupper($code)]))) {
                continue;
            }
            $diagnoses[] = ['code' => $code, 'name' => $name, 'primary' => false];
        }

        return $diagnoses;
    }

    private function classLabel(?string $class): ?string
    {
        if ($class === null) {
            return null;
        }

        return isset(PhrEncounterVocabulary::CLASSES[$class]) ? ucfirst(PhrEncounterVocabulary::CLASSES[$class]) : $class;
    }

    /** @return array<string, mixed> */
    private function member(PhrOfficeVisitParticipant $member): array
    {
        $label = $this->text($member->role_label);

        return [
            'name' => PhrVisitParticipants::display(['name' => $member->name, 'credentials' => $member->credentials]),
            'role' => $label ?? (self::ROLE_LABELS[$member->role_code] ?? null),
            'role_code' => $member->role_code,
            'specialty' => $this->text($member->specialty),
            'is_primary' => $member->is_primary,
            'period_start' => $member->period_start?->toDateTimeString(),
            'period_end' => $member->period_end?->toDateTimeString(),
        ];
    }

    /**
     * The standing episodes of care the visit is grouped under, and every standing encounter they
     * group (this visit among them), earliest first. Rejected episodes and visits are left out.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function encounters(int $patientId, PhrOfficeVisit $visit): array
    {
        $visitId = (int) $visit->id;
        $episodeIds = $this->episodes->episodeIds($patientId, [$visitId])[$visitId] ?? [];
        if ($episodeIds === []) {
            return [[], []];
        }
        $episodes = PhrEpisode::query()
            ->where('patient_id', $patientId)
            ->whereIn('id', $episodeIds)
            ->whereNull('retracted_at')
            ->where('review_status', '!=', PhrReviewStatus::REJECTED)
            ->get()
            ->sortBy(static fn (PhrEpisode $episode): array => [$episode->started_at === null, $episode->started_at?->toDateTimeString() ?? '', $episode->id])
            ->values();
        if ($episodes->isEmpty()) {
            return [[], []];
        }

        $byVisit = [];
        foreach ($this->episodes->encounterIds($patientId, $episodes->modelKeys()) as $episodeId => $visitIds) {
            foreach ($visitIds as $id) {
                $byVisit[$id][] = (int) $episodeId;
            }
        }
        $visits = PhrOfficeVisit::query()
            ->where('patient_id', $patientId)
            ->whereIn('id', array_keys($byVisit))
            ->whereNull('retracted_at')
            ->where(static fn (Builder $standing) => $standing->where('review_status', '!=', PhrReviewStatus::REJECTED)->orWhere('id', $visitId))
            ->get()
            ->sortBy(static function (PhrOfficeVisit $encounter): array {
                $start = $encounter->visit_started_at?->toDateTimeString() ?? $encounter->visit_date?->toDateString();

                return [$start === null, $start ?? '', $encounter->id];
            })
            ->values();

        return [
            $episodes->map(fn (PhrEpisode $episode): array => [
                'id' => (int) $episode->id,
                'title' => $episode->title,
                'kind' => $episode->kind,
                'status' => $episode->status,
                'started_at' => $episode->started_at?->toDateTimeString(),
                'ended_at' => $episode->ended_at?->toDateTimeString(),
                'review_status' => $episode->review_status,
            ])->all(),
            $visits->map(fn (PhrOfficeVisit $encounter): array => [
                'id' => (int) $encounter->id,
                'visit_type' => $this->text($encounter->visit_type),
                'encounter_class' => $encounter->encounter_class,
                'encounter_class_label' => $this->classLabel($encounter->encounter_class),
                'facility_name' => $this->text($encounter->facility_name),
                'started_at' => $encounter->visit_started_at?->toDateTimeString() ?? $encounter->visit_date?->toDateString(),
                'ended_at' => $encounter->visit_ended_at?->toDateTimeString(),
                'review_status' => $encounter->review_status,
                'is_this_visit' => (int) $encounter->id === $visitId,
                'episode_ids' => $byVisit[(int) $encounter->id] ?? [],
            ])->all(),
        ];
    }

    /**
     * What happened to each home medication during the stay (#414), admission before discharge,
     * then each order a `new` transition names. Rejected and retracted transitions are left out.
     *
     * @return list<array<string, mixed>>
     */
    private function medicationChanges(int $patientId, int $visitId): array
    {
        $transitions = PhrMedicationTransition::query()
            ->where('patient_id', $patientId)
            ->where('office_visit_id', $visitId)
            ->whereNull('retracted_at')
            ->where('review_status', '!=', PhrReviewStatus::REJECTED)
            // A medication withdrawn since its transition was recorded is no longer a treatment the
            // summary may show: only standing medications are loaded.
            ->with([
                'homeMedication' => static fn ($medication) => $medication->whereNull('retracted_at')->where('review_status', '!=', PhrReviewStatus::REJECTED),
                'orderMedication' => static fn ($medication) => $medication->whereNull('retracted_at')->where('review_status', '!=', PhrReviewStatus::REJECTED),
            ])
            ->orderBy('id')
            ->get()
            ->sortBy(static fn (PhrMedicationTransition $transition): array => [(int) array_search($transition->phase, PhrMedicationTransition::PHASES, true), $transition->id]);

        $groups = [];
        foreach ($transitions as $transition) {
            $home = $transition->home_medication_id !== null;
            // A step about a withdrawn home medication, or a new order that was withdrawn, says
            // nothing about a standing treatment: it is left out with its medication.
            if (($home && $transition->homeMedication === null)
                || (! $home && $transition->order_medication_id !== null && $transition->orderMedication === null)) {
                continue;
            }
            $key = $home ? 'home-'.$transition->home_medication_id : 'new-'.($transition->order_medication_id ?? 't'.$transition->id);
            $groups[$key] ??= [
                'kind' => $home ? 'home' : 'new',
                'medication' => $this->medication($home ? $transition->homeMedication : $transition->orderMedication),
                'steps' => [],
            ];
            $groups[$key]['steps'][] = [
                'id' => (int) $transition->id,
                'phase' => $transition->phase,
                'action' => $transition->action,
                'order_medication' => $home ? $this->medication($transition->orderMedication) : null,
                'note' => $this->text($transition->note),
                'review_status' => $transition->review_status,
            ];
        }
        $groups = array_values($groups);
        usort($groups, static fn (array $a, array $b): int => ($a['kind'] === 'new') <=> ($b['kind'] === 'new'));

        return $groups;
    }

    /** @return array<string, mixed>|null */
    private function medication(?PhrMedication $medication): ?array
    {
        if ($medication === null) {
            return null;
        }
        $schedule = array_values(array_filter([
            $this->text($medication->frequency),
            $medication->as_needed === true ? ($this->text($medication->as_needed_reason) !== null ? 'as needed for '.$this->text($medication->as_needed_reason) : 'as needed') : null,
            $this->text($medication->rate) !== null ? 'at '.$this->text($medication->rate) : null,
        ]));
        $regimen = array_values(array_filter([
            $this->text(trim(($medication->dose ?? '').' '.($medication->dose_unit ?? ''))),
            $this->text($medication->route),
            $schedule === [] ? null : implode(', ', $schedule),
        ]));

        return [
            'id' => (int) $medication->id,
            'name' => $medication->name,
            'regimen' => $regimen === [] ? null : implode(' · ', $regimen),
            'category' => $medication->category,
            'category_label' => PhrMedicationCategory::label($medication->category),
            'review_status' => $medication->review_status,
        ];
    }

    /**
     * The records of one type attached to the visit, and those dated inside its window that no
     * visit holds, by date.
     *
     * @template TRecord of Model
     *
     * @param  array{from: string, to: string, open: bool, margin_days: int}|null  $window
     * @param  class-string<TRecord>  $modelClass  the type's model (PhrEncounterLinks::TYPES)
     * @param  Closure(TRecord): array<string, mixed>  $row
     * @return Section
     */
    private function datedRecords(int $patientId, int $visitId, ?array $window, string $type, string $modelClass, Closure $row): array
    {
        $natural = PhrLinkableRecords::naturalDateSql($type);
        $qualify = PhrLinkableRecords::qualifier($type);
        $linked = $this->links->linkedRecords($patientId, $visitId, $type)
            ->where($qualify('review_status'), '!=', PhrReviewStatus::REJECTED);
        $sources = [[$linked, true]];
        if ($window !== null) {
            $dated = PhrLinkSuggestions::windowQuery($patientId, $visitId, $type, PhrLinkSuggestions::SUGGESTED, $window)
                ->select($qualify('id'))
                ->toBase();
            $sources[] = [$modelClass::query()->whereIn($qualify('id'), $dated), false];
        }

        $items = [];
        $total = 0;
        foreach ($sources as [$query, $attached]) {
            /** @var Builder<Model> $query */
            $total += (clone $query)->toBase()->getCountForPagination();
            foreach ($query->orderByRaw("{$natural} ASC")->orderBy($qualify('id'))->limit(self::SECTION_LIMIT)->get() as $record) {
                if (! $record instanceof $modelClass) {
                    continue;
                }
                $items[] = [
                    'id' => (int) $record->getKey(),
                    ...$row($record),
                    'date' => $this->naturalDate($record, PhrLinkableRecords::FIELDS[$type]['dates']),
                    'review_status' => (string) $record->getAttribute('review_status'),
                    'attached' => $attached,
                ];
            }
        }
        usort($items, static fn (array $a, array $b): int => [$a['date'] === null, $a['date'] ?? '', $a['id']] <=> [$b['date'] === null, $b['date'] ?? '', $b['id']]);

        return ['items' => array_slice($items, 0, self::SECTION_LIMIT), 'total' => $total];
    }

    /**
     * The visit's attached clinical notes (PhrClinicalNote::NOTE_TYPES), or its other attached
     * documents, by date.
     *
     * @return Section
     */
    private function documents(int $patientId, int $visitId, bool $notes): array
    {
        $qualify = PhrLinkableRecords::qualifier('document');
        $query = $this->links->linkedRecords($patientId, $visitId, 'document')
            ->where($qualify('review_status'), '!=', PhrReviewStatus::REJECTED);
        $notes
            ? $query->whereIn($qualify('document_type'), PhrClinicalNote::NOTE_TYPES)
            : $query->whereNotIn($qualify('document_type'), PhrClinicalNote::NOTE_TYPES);
        $total = (clone $query)->toBase()->getCountForPagination();
        $natural = PhrLinkableRecords::naturalDateSql('document');
        $items = [];
        foreach ($query->orderByRaw("{$natural} IS NULL")->orderByRaw("{$natural} ASC")->orderBy($qualify('id'))->limit(self::SECTION_LIMIT)->get() as $document) {
            if (! $document instanceof PhrDocument) {
                continue;
            }
            $items[] = [
                'id' => (int) $document->id,
                'title' => $this->text($document->title) ?? $this->text($document->original_filename) ?? 'Document '.$document->id,
                'document_type' => $document->document_type,
                'document_type_label' => ucfirst(str_replace('_', ' ', $document->document_type)),
                'date' => $this->naturalDate($document, PhrLinkableRecords::FIELDS['document']['dates']),
                'author_name' => $this->text($document->author_name),
                'review_status' => $document->review_status,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return Section
     */
    private function section(array $items): array
    {
        return ['items' => array_slice($items, 0, self::SECTION_LIMIT), 'total' => count($items)];
    }

    /**
     * How many distinct records the summary shows that still wait for review, the stay included.
     *
     * @param  array<string, mixed>  $summary
     */
    private function pendingCount(array $summary): int
    {
        $pending = [];
        $note = static function (string $kind, mixed $record) use (&$pending): void {
            if (is_array($record) && ($record['review_status'] ?? null) === PhrReviewStatus::PENDING) {
                $pending[$kind.':'.$record['id']] = true;
            }
        };
        $note('visit', $summary['stay']);
        foreach ($summary['episodes']['items'] as $episode) {
            $note('episode', $episode);
        }
        foreach ($summary['encounters']['items'] as $encounter) {
            $note('visit', $encounter);
        }
        foreach ($summary['medication_changes']['items'] as $group) {
            $note('medication', $group['medication']);
            foreach ($group['steps'] as $step) {
                $note('transition', $step);
                $note('medication', $step['order_medication']);
            }
        }
        foreach (['lab_results', 'vitals', 'procedures', 'clinical_notes', 'documents'] as $section) {
            foreach ($summary[$section]['items'] ?? [] as $record) {
                $note($section, $record);
            }
        }

        return count($pending);
    }

    /** @param  non-empty-list<string>  $columns */
    private function naturalDate(Model $record, array $columns): ?string
    {
        foreach ($columns as $column) {
            $value = $record->getAttribute($column);
            if ($value instanceof CarbonInterface) {
                return $record->hasCast($column, ['date', 'immutable_date']) ? $value->toDateString() : $value->toDateTimeString();
            }
        }

        return null;
    }

    /**
     * As the Vitals page shows it: a two-part reading (blood pressure) as systolic/diastolic,
     * else the recorded text, else the number.
     */
    private function vitalValue(PhrPatientVital $vital): ?string
    {
        $primary = $this->number($vital->value_numeric);
        $secondary = $this->number($vital->value_numeric_secondary);
        if ($primary !== null && $secondary !== null) {
            return $primary.'/'.$secondary;
        }

        return $this->text($vital->vital_value) ?? $primary;
    }

    /** A stored decimal without its trailing zeros: 120.0000000000 → 120, 37.50 → 37.5. */
    private function number(mixed $value): ?string
    {
        $text = $this->text($value);
        if ($text === null || ! is_numeric($text)) {
            return $text;
        }

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}

<?php

namespace Tests\Feature\PHR;

use App\Models\PhrAllergy;
use App\Models\PhrCondition;
use App\Models\PhrDocument;
use App\Models\PhrImmunization;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Models\PhrPatientVital;
use App\Models\PhrProcedure;
use App\Models\User;
use App\Services\PHR\Export\PhrExportDataService;
use App\Services\PHR\Export\PhrFhirExporter;
use App\Services\PHR\Import\PhrFhirImporter;
use App\Services\PHR\Import\PhrImportResult;
use App\Support\PHR\PhrReviewStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What a FHIR bundle states and what it takes back: every type of value an Observation can
 * have, both numbers of a blood pressure, and entries that are not facts about the patient
 * (entered in error, canceled, not given) or not lab results. Synthetic data only.
 */
final class PhrFhirObservationImportTest extends TestCase
{
    private const string LOINC = 'http://loinc.org';

    private User $owner;

    private PhrPatient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->createUser();
        $this->patient = PhrPatient::query()->findOrFail((int) $this->actingAs($this->owner)->postJson('/api/phr/patients', ['display_name' => 'Synthetic Patient'])->json('patient.id'));
    }

    /** @return array<string, array{array<string, mixed>, array{string|null, string|null, string|null}}> */
    public static function values(): array
    {
        return [
            'a quantity' => [['valueQuantity' => ['value' => 140, 'unit' => 'mmol/L']], ['140 mmol/L', '140', 'mmol/L']],
            'a limit' => [['valueQuantity' => ['value' => 5, 'comparator' => '<', 'unit' => 'mg/L']], ['<5 mg/L', null, 'mg/L']],
            'a quantity with no number' => [['valueQuantity' => ['unit' => 'mg/L']], [null, null, 'mg/L']],
            'words' => [['valueString' => 'Synthetic words'], ['Synthetic words', null, null]],
            'a concept with text' => [['valueCodeableConcept' => ['text' => 'Not detected', 'coding' => [['display' => 'Undetected']]]], ['Not detected', null, null]],
            'a concept with only codings' => [['valueCodeableConcept' => ['coding' => [['code' => '260385009'], ['code' => '260385009', 'display' => 'Negative']]]], ['Negative', null, null]],
            'a bare numeric code is no measurement' => [['valueCodeableConcept' => ['coding' => [['code' => '260385009']]]], ['Code 260385009', null, null]],
            'a bare letter code' => [['valueCodeableConcept' => ['coding' => [['code' => 'NEG']]]], ['NEG', null, null]],
            'a whole number' => [['valueInteger' => 0], ['0', '0', null]],
            'a titer' => [['valueRatio' => ['numerator' => ['value' => 1], 'denominator' => ['value' => 128, 'code' => '1']]], ['1:128', null, null]],
            'a titer beyond the last dilution' => [['valueRatio' => ['numerator' => ['value' => 1], 'denominator' => ['value' => 640, 'comparator' => '>']]], ['1:>640', null, null]],
            'a ratio of amounts' => [['valueRatio' => ['numerator' => ['value' => 30, 'unit' => 'mg'], 'denominator' => ['value' => 1, 'unit' => 'g']]], ['30 mg / 1 g', null, null]],
            'a ratio missing a side' => [['valueRatio' => ['numerator' => ['value' => 1]]], [null, null, null]],
            'a range' => [['valueRange' => ['low' => ['value' => 5, 'unit' => '/HPF'], 'high' => ['value' => 10, 'unit' => '/HPF']]], ['5-10 /HPF', null, '/HPF']],
            'a range with one end' => [['valueRange' => ['high' => ['value' => 2, 'unit' => '/HPF']]], ['<=2 /HPF', null, '/HPF']],
            'yes or no' => [['valueBoolean' => false], ['No', null, null]],
            'a year is no measurement' => [['valueDateTime' => '2026'], ['2026', null, null]],
            'a date' => [['valueDateTime' => '2026-01-02'], ['2026-01-02', null, null]],
            'components' => [['component' => [
                ['code' => ['text' => 'Synthetic part A'], 'valueQuantity' => ['value' => 2, 'comparator' => '<', 'unit' => 'g/L']],
                ['code' => ['coding' => [['display' => 'Synthetic part B']]], 'valueCodeableConcept' => ['coding' => [['display' => 'Positive']]]],
                ['code' => ['text' => 'Synthetic part C'], 'dataAbsentReason' => ['text' => 'unknown']],
            ]], ['Synthetic part A: <2 g/L; Synthetic part B: Positive', null, null]],
            'no value' => [['dataAbsentReason' => ['text' => 'unknown']], [null, null, null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array{string|null, string|null, string|null}  $expected  text, number, unit
     */
    #[DataProvider('values')]
    public function test_a_lab_result_keeps_the_value_its_source_states(array $value, array $expected): void
    {
        $bundle = [$this->observation('lab', 'laboratory', $value)];
        $this->import($bundle);

        $lab = PhrLabResult::query()->sole();
        $this->assertSame($expected, [$lab->value, $this->number($lab->value_numeric), $lab->unit]);
        $this->assertSame(1, $this->import($bundle)->unchanged, 'Importing it again changes nothing.');
    }

    public function test_long_components_fit_the_column(): void
    {
        $this->import([$this->observation('lab', 'laboratory', ['component' => array_map(static fn (int $n): array => ['code' => ['text' => "Synthetic long component {$n}"], 'valueString' => 'Synthetic value'], range(1, 12))])]);

        $this->assertSame(255, mb_strlen((string) PhrLabResult::query()->sole()->value));
    }

    /** @return array<string, array{array<string, mixed>, array{string|null, string|null, string|null, string|null, string|null}}> */
    public static function bloodPressures(): array
    {
        $part = static fn (string $code, string $name, ?int $value, bool $coded): array => [
            'code' => $coded ? ['coding' => [['system' => self::LOINC, 'code' => $code]]] : ['text' => $name],
            ...($value === null ? ['dataAbsentReason' => ['text' => 'unknown']] : ['valueQuantity' => ['value' => $value, 'unit' => 'mmHg', 'code' => 'mm[Hg]']]),
        ];
        $both = static fn (?int $systolic, ?int $diastolic, bool $coded = true): array => ['component' => [
            // Diastolic first: what a component is comes from its code or name, not its place.
            $part('8462-4', 'Diastolic blood pressure', $diastolic, $coded),
            $part('8480-6', 'Systolic blood pressure', $systolic, $coded),
            $part('8478-0', 'Mean blood pressure', 93, $coded),
        ]];

        return [
            'by code' => [$both(120, 80), ['120/80', '120', '80', 'mmHg', 'mmHg']],
            'by name' => [$both(120, 80, false), ['120/80', '120', '80', 'mmHg', 'mmHg']],
            'a limit in another unit than the other part' => [['component' => [
                ['code' => ['text' => 'Systolic'], 'valueQuantity' => ['value' => 200, 'comparator' => '>', 'unit' => 'mmHg']],
                ['code' => ['text' => 'Diastolic'], 'valueQuantity' => ['value' => 13.3, 'unit' => 'kPa']],
            ]], ['>200 mmHg / 13.3 kPa', null, '13.3', 'mmHg', 'kPa']],
            'a limit has no number' => [['component' => [
                ['code' => ['text' => 'Systolic'], 'valueQuantity' => ['value' => 200, 'comparator' => '>', 'unit' => 'mmHg']],
                ['code' => ['text' => 'Diastolic'], 'valueQuantity' => ['value' => 100, 'unit' => 'mmHg']],
            ]], ['>200/100', null, '100', 'mmHg', 'mmHg']],
            'only systolic' => [$both(120, null), ['Systolic 120', '120', null, 'mmHg', null]],
            'only diastolic' => [$both(null, 80), ['Diastolic 80', null, '80', 'mmHg', 'mmHg']],
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array{string|null, string|null, string|null, string|null, string|null}  $expected
     */
    #[DataProvider('bloodPressures')]
    public function test_a_blood_pressure_keeps_both_numbers(array $value, array $expected): void
    {
        $bundle = [$this->observation('bp', 'vital-signs', $value, 'Blood pressure')];
        $this->import($bundle);

        $vital = PhrPatientVital::query()->sole();
        $this->assertSame($expected, [$vital->vital_value, $this->number($vital->value_numeric), $this->number($vital->value_numeric_secondary), $vital->unit, $vital->secondary_unit]);
        $this->assertSame(1, $this->import($bundle)->unchanged);
    }

    /** @return array<string, array{0: string, 1: string|null, 2?: string|null, 3?: string}> */
    public static function exportedPressures(): array
    {
        return ['both' => ['120/80', '120'], 'only diastolic' => ['Diastolic 80', null], 'a limit' => ['>200/80', null], 'a second part that is a limit' => ['120/>100', '120', null], 'that limit in another unit' => ['120 mmHg / >13.3 kPa', '120', null, 'kPa']];
    }

    #[DataProvider('exportedPressures')]
    public function test_a_blood_pressure_phr_exported_comes_back_whole(string $value, ?string $systolic, ?string $diastolic = '80', string $secondUnit = 'mmHg'): void
    {
        PhrPatientVital::query()->create(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED, 'vital_name' => 'Blood pressure', 'vital_date' => '2026-01-01', 'vital_value' => $value, 'value_numeric' => $systolic, 'value_numeric_secondary' => $diastolic, 'unit' => 'mmHg', 'secondary_unit' => $secondUnit]);
        $exported = json_decode(app(PhrFhirExporter::class)->bundleJson(app(PhrExportDataService::class)->load($this->patient)), true);
        PhrPatientVital::query()->delete();

        app(PhrFhirImporter::class)->importBundle($exported, $this->patient, $this->owner->id);

        $vital = PhrPatientVital::query()->where('import_source', 'fhir')->sole();
        $this->assertSame([$value, $systolic, $diastolic, 'mmHg', $secondUnit], [$vital->vital_value, $this->number($vital->value_numeric), $this->number($vital->value_numeric_secondary), $vital->unit, $vital->secondary_unit]);
    }

    public function test_a_vital_that_is_a_limit_keeps_its_comparator(): void
    {
        $this->import([$this->observation('spo2', 'vital-signs', ['valueQuantity' => ['value' => 98, 'comparator' => '>', 'unit' => '%']], 'Oxygen saturation')]);

        $vital = PhrPatientVital::query()->sole();
        $this->assertSame(['>98 %', null, '%'], [$vital->vital_value, $vital->value_numeric, $vital->unit]);
    }

    public function test_a_vital_with_a_value_and_other_components_keeps_its_own_value(): void
    {
        $this->import([$this->observation('spo2', 'vital-signs', ['valueQuantity' => ['value' => 97, 'unit' => '%'], 'component' => [['code' => ['text' => 'Flow rate'], 'valueQuantity' => ['value' => 2, 'unit' => 'L/min']]]], 'Oxygen saturation')]);

        $vital = PhrPatientVital::query()->sole();
        $this->assertSame(['97 %', '97', null, '%'], [$vital->vital_value, $this->number($vital->value_numeric), $vital->value_numeric_secondary, $vital->unit]);
    }

    public function test_what_the_source_withdrew_or_says_was_not_given_is_not_imported(): void
    {
        $result = $this->import([...$this->withdrawn(), ...$this->standing()]);

        $this->assertSame(['Synthetic standing'], [
            ...PhrLabResult::query()->pluck('analyte'), ...PhrPatientVital::query()->pluck('vital_name'), ...PhrImmunization::query()->pluck('vaccine_name'),
            ...PhrMedication::query()->pluck('name'), ...PhrCondition::query()->pluck('name'), ...PhrAllergy::query()->pluck('substance'), ...PhrProcedure::query()->pluck('name'),
        ]);
        $this->assertSame([1, count($this->withdrawn())], [$result->created, $result->skipped]);
        $this->assertSame([
            '6 record(s) the source marks as entered in error were not imported.',
            '1 canceled test(s) were not imported.',
            '1 vaccine(s) the source says were not given were not imported.',
            '1 medication(s) the source says should not be given were not imported.',
        ], $result->warnings);
    }

    public function test_a_record_an_earlier_import_made_goes_back_to_review_once_and_says_why(): void
    {
        // As an import before PHR read these would have left them, and a person confirmed them.
        $bundle = $this->withdrawn();
        $standing = array_map(static function (array $resource): array {
            unset($resource['doNotPerform'], $resource['verificationStatus']);

            return [...$resource, 'status' => match ($resource['resourceType']) {
                'Observation' => 'final', 'MedicationRequest', 'MedicationStatement' => 'active', default => 'completed',
            }];
        }, $bundle);
        $this->assertSame(count($bundle), $this->import($standing)->created);
        $models = [PhrLabResult::class, PhrPatientVital::class, PhrImmunization::class, PhrMedication::class, PhrCondition::class, PhrAllergy::class, PhrProcedure::class];
        $confirm = static function () use ($models): void {
            foreach ($models as $model) {
                $model::query()->where('review_status', PhrReviewStatus::PENDING)->update(['review_status' => PhrReviewStatus::CONFIRMED]);
            }
        };
        $confirm();
        PhrLabResult::query()->where('external_id', 'Observation/lab-error')->update(['notes' => 'A person wrote this.']);
        PhrLabResult::query()->where('external_id', 'Observation/lab-canceled')->update(['review_status' => PhrReviewStatus::REJECTED]);

        $result = $this->import($bundle);

        $this->assertSame(['created' => 0, 'updated' => count($bundle) - 1, 'skipped' => 1], ['created' => $result->created, 'updated' => $result->updated, 'skipped' => $result->skipped]);
        $this->assertContains((count($bundle) - 1).' record(s) an earlier import made of such entries went back to review, each saying why.', $result->warnings);
        $lab = PhrLabResult::query()->where('external_id', 'Observation/lab-error')->sole();
        $this->assertSame(["The source says this was entered in error.\nA person wrote this.", 'entered-in-error', '5 mg/L', PhrReviewStatus::PENDING], [$lab->notes, $lab->result_status, $lab->value, $lab->review_status]);
        $rejected = PhrLabResult::query()->where('external_id', 'Observation/lab-canceled')->sole();
        $this->assertSame([PhrReviewStatus::REJECTED, null], [$rejected->review_status, $rejected->notes], "A person's rejection stands.");

        $page = $this->getJson("/api/phr/patients/{$this->patient->id}/review")->assertOk()->getContent();
        preg_match_all('/"flags":\[\{"code":"(\w+)"/', (string) $page, $matches);
        $flags = array_count_values($matches[1]);
        ksort($flags);
        $this->assertSame(['do_not_give' => 1, 'entered_in_error' => 6, 'not_given' => 1], $flags);

        $confirm();
        $again = $this->import($bundle);
        $this->assertSame([0, count($bundle) - 1], [$again->updated, $again->unchanged], 'A person who kept them is not asked again.');

        $older = $this->import($standing);
        $this->assertSame([0, 'entered-in-error', PhrReviewStatus::CONFIRMED], [$older->updated, $lab->refresh()->result_status, $lab->review_status], 'The file from before undoes no withdrawal.');
        $this->assertContains((count($bundle) - 1).' record(s) stay withdrawn: the source withdrew them, and this file does not say its version is newer.', $older->warnings);
    }

    /** @return array<string, array{string|null, string|null, bool}> */
    public static function restatements(): array
    {
        return [
            'an older file' => ['2026-01-03T08:00:00Z', '2026-01-02T08:00:00Z', false],
            'the same moment' => ['2026-01-03T08:00:00Z', '2026-01-03T09:00:00+01:00', false],
            'a file that gives no date' => ['2026-01-03T08:00:00Z', null, false],
            'a withdrawal that gave no date' => [null, '2026-01-04T08:00:00Z', false],
            'a later statement' => ['2026-01-03T08:00:00Z', '2026-01-03T08:00:01.500Z', true],
        ];
    }

    #[DataProvider('restatements')]
    public function test_only_a_later_statement_undoes_a_withdrawal(?string $withdrawnAt, ?string $restatedAt, bool $undone): void
    {
        $lab = $this->observation('lab', 'laboratory', ['valueQuantity' => ['value' => 5, 'unit' => 'mg/L']]);
        $drug = ['resourceType' => 'MedicationRequest', 'id' => 'drug', 'status' => 'active', 'intent' => 'order', 'medicationCodeableConcept' => ['text' => 'Synthetic drug'], 'category' => [['coding' => [['code' => 'inpatient']]]]];
        $dated = static fn (array $resource, ?string $at): array => $at === null ? $resource : [...$resource, 'meta' => ['lastUpdated' => $at]];
        $trends = fn (): array => $this->actingAs($this->owner)->getJson("/api/phr/patients/{$this->patient->id}/lab-trends")->assertOk()->json('unmatched');
        $this->import([$lab, $drug]);
        $this->assertCount(1, $trends());
        $this->import([$dated([...$lab, 'status' => 'entered-in-error'], $withdrawnAt), $dated([...$drug, 'status' => 'entered-in-error'], $withdrawnAt)]);
        $this->assertSame([], $trends());

        $result = $this->import([$dated($lab, $restatedAt), $dated($drug, $restatedAt)]);

        $this->assertCount($undone ? 1 : 0, $trends());
        $this->assertSame($undone ? [2, 0] : [0, 2], [$result->updated, $result->unchanged]);
        $this->assertSame($undone, PhrLabResult::query()->sole()->notes === null);
        $this->assertSame($undone, PhrMedication::query()->sole()->review_flags === null);
    }

    public function test_a_withdrawal_reaches_no_other_record_that_has_the_same_id(): void
    {
        $value = ['valueQuantity' => ['value' => 5, 'unit' => 'mg/L']];
        $stored = $this->observation('123', 'laboratory', $value, 'Synthetic sodium');
        $this->import([$stored]);
        PhrLabResult::query()->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        // Another server's 123, of another test on another day.
        $other = [...$this->observation('123', 'laboratory', $value, 'Synthetic glucose'), 'status' => 'cancelled', 'effectiveDateTime' => '2026-02-02T08:00:00Z'];

        $result = $this->import([$other]);

        $lab = PhrLabResult::query()->sole();
        $this->assertSame([1, null, null, PhrReviewStatus::CONFIRMED], [$result->skipped, $lab->notes, $lab->result_status, $lab->review_status]);
        $this->assertContains('1 record(s) the source withdrew have the ID of a different record in PHR, which was left as it is. Check whether they are the same.', $result->warnings);

        // One fact in common is enough: a person may have corrected the name.
        PhrLabResult::query()->update(['analyte' => 'Synthetic natrium', 'test_name' => null]);
        $this->assertSame(1, $this->import([[...$stored, 'status' => 'cancelled']])->updated);
        $this->assertSame('cancelled', $lab->refresh()->result_status);

        // The other server's own result is not held back by this one's withdrawal.
        $this->import([[...$other, 'status' => 'final']]);
        $this->assertSame(['Synthetic natrium', 'cancelled'], [$lab->refresh()->analyte, $lab->result_status]);
        $glucose = PhrLabResult::query()->whereKeyNot($lab->id)->sole();
        $this->assertSame(['Synthetic glucose', null], [$glucose->analyte, $glucose->result_status]);
    }

    public function test_a_withdrawal_that_states_only_its_id_is_taken_at_its_word(): void
    {
        $this->import([$this->observation('123', 'laboratory', ['valueInteger' => 5])]);

        $this->assertSame(1, $this->import([['resourceType' => 'Observation', 'id' => '123', 'status' => 'entered-in-error']])->updated);
    }

    public function test_a_document_its_source_withdrew_goes_back_to_review_and_a_new_one_is_not_imported(): void
    {
        $document = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'docStatus' => 'final', 'description' => 'Synthetic note', 'date' => '2026-01-01T08:00:00Z', 'content' => [['attachment' => ['contentType' => 'text/plain', 'title' => 'Synthetic note']]]];
        $this->import([$document]);
        PhrDocument::query()->update(['review_status' => PhrReviewStatus::CONFIRMED]);

        $withdrawn = $this->import([[...$document, 'status' => 'entered-in-error'], [...$document, 'id' => 'other', 'status' => 'entered-in-error']]);

        $stored = PhrDocument::query()->sole();
        $this->assertSame([1, 1, 'entered-in-error', PhrReviewStatus::PENDING], [$withdrawn->updated, $withdrawn->skipped, $stored->doc_status, $stored->review_status]);
    }

    public function test_an_assessment_its_source_withdrew_goes_back_to_review_and_a_new_one_is_not_imported(): void
    {
        $impression = ['resourceType' => 'ClinicalImpression', 'id' => 'note', 'status' => 'completed', 'date' => '2026-01-01', 'summary' => 'Synthetic assessment'];
        $this->import([$impression]);
        PhrOfficeVisit::query()->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        $withdrawal = [[...$impression, 'status' => 'entered-in-error'], [...$impression, 'id' => 'other', 'status' => 'entered-in-error']];

        $withdrawn = $this->import($withdrawal);

        $stored = PhrOfficeVisit::query()->sole();
        $this->assertSame([1, 1, 'entered-in-error', PhrReviewStatus::PENDING, 'Synthetic assessment'], [$withdrawn->updated, $withdrawn->skipped, $stored->encounter_state, $stored->review_status, $stored->assessment]);
        $records = $this->actingAs($this->owner)->getJson("/api/phr/patients/{$this->patient->id}/review")->assertOk()->json('groups.0.items');
        $this->assertSame([['entered_in_error']], array_map(static fn (array $record): array => array_column($record['flags'], 'code'), $records));

        PhrOfficeVisit::query()->update(['review_status' => PhrReviewStatus::REJECTED, 'encounter_state' => null]);
        $this->assertSame(0, $this->import($withdrawal)->updated);
    }

    public function test_an_observation_stored_as_a_lab_and_as_a_vital_is_withdrawn_from_both(): void
    {
        $value = ['valueQuantity' => ['value' => 5, 'unit' => 'mg/L']];
        $this->import([$this->observation('both', 'laboratory', $value)]);
        $this->import([$this->observation('both', 'vital-signs', $value)]);

        $result = $this->import([[...$this->observation('both', 'vital-signs', $value), 'status' => 'entered-in-error']]);

        $note = 'The source says this was entered in error.';
        $this->assertSame([2, $note, $note], [$result->updated, PhrLabResult::query()->sole()->notes, PhrPatientVital::query()->sole()->notes]);
    }

    public function test_a_prohibited_order_does_not_flag_the_home_medication_of_the_same_id(): void
    {
        $request = static fn (string $category, bool $prohibited): array => ['resourceType' => 'MedicationRequest', 'id' => 'x', 'status' => 'active', 'intent' => 'order', 'doNotPerform' => $prohibited, 'category' => [['coding' => [['code' => $category]]]], 'medicationCodeableConcept' => ['text' => 'Synthetic drug']];
        $this->import([$request('community', false)]);

        $this->assertSame(1, $this->import([$request('inpatient', true)])->skipped);
        $this->assertNull(PhrMedication::query()->sole()->review_flags);

        // A row from before settings were kept has no category, and is the same order.
        PhrMedication::query()->update(['category' => null]);
        $this->assertSame(1, $this->import([$request('inpatient', true)])->updated);
        $this->assertSame(['do_not_give'], array_column(PhrMedication::query()->sole()->review_flags ?? [], 'code'));
    }

    public function test_a_prohibited_medication_is_not_paired_with_the_statement_of_the_same_one(): void
    {
        $this->import([
            ['resourceType' => 'MedicationStatement', 'id' => 'statement', 'status' => 'active', 'category' => ['coding' => [['code' => 'community']]], 'medicationCodeableConcept' => ['text' => 'Synthetic drug']],
            ['resourceType' => 'MedicationRequest', 'id' => 'request', 'status' => 'active', 'intent' => 'order', 'doNotPerform' => true, 'category' => [['coding' => [['code' => 'community']]]], 'medicationCodeableConcept' => ['text' => 'Synthetic drug'], 'dosageInstruction' => [['text' => 'Synthetic instruction']]],
        ]);

        $medication = PhrMedication::query()->sole();
        $this->assertSame([null, null], [$medication->frequency, $medication->review_flags]);
    }

    public function test_an_assessment_entered_in_error_is_not_read_onto_its_visit(): void
    {
        $this->import([
            ['resourceType' => 'Encounter', 'id' => 'visit', 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']],
            ['resourceType' => 'ClinicalImpression', 'id' => 'wrong', 'status' => 'entered-in-error', 'encounter' => ['reference' => 'Encounter/visit'], 'summary' => 'Synthetic mistaken assessment'],
        ]);

        $this->assertNull(PhrOfficeVisit::query()->sole()->assessment);
    }

    public function test_social_history_and_questionnaires_are_not_filed_under_labs(): void
    {
        $category = static fn (string ...$codes): array => ['category' => array_map(static fn (string $code): array => ['coding' => [['code' => $code]]], $codes)];
        $smoking = $this->observation('smoking', 'social-history', ['valueCodeableConcept' => ['coding' => [['display' => 'Synthetic smoking status']]]], 'Smoking status');
        $result = $this->import([
            $smoking,
            $this->observation('phq', 'survey', ['valueInteger' => 2], 'Questionnaire score'),
            [...$this->observation('screened', 'survey', ['valueInteger' => 3], 'Survey a lab also lists'), ...$category('survey', 'laboratory')],
            [...$this->observation('local', 'x', ['valueInteger' => 4], 'Local category'), ...$category('CHEM')],
            array_diff_key($this->observation('none', 'x', ['valueInteger' => 5], 'No category'), ['category' => true]),
        ]);

        $this->assertSame(['Local category', 'No category', 'Survey a lab also lists'], PhrLabResult::query()->orderBy('analyte')->pluck('analyte')->all());
        $this->assertSame([3, 2], [$result->created, $result->skipped]);
        $this->assertSame(['2 observation(s) that are not lab results or vital signs, such as social history and questionnaires, were not imported: PHR has no place for them.'], $result->warnings);

        // One an earlier import filed under Labs keeps what it says, and is flagged.
        PhrLabResult::query()->create(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'import_source' => 'fhir', 'external_id' => 'Observation/smoking', 'analyte' => 'Smoking status', 'review_status' => PhrReviewStatus::CONFIRMED]);
        $this->import([$smoking]);
        $filed = PhrLabResult::query()->where('external_id', 'Observation/smoking')->sole();
        $this->assertSame(['The source does not list this as a lab result.', null, PhrReviewStatus::PENDING], [$filed->notes, $filed->result_status, $filed->review_status]);
    }

    /** @return list<array<string, mixed>> */
    private function withdrawn(): array
    {
        $value = ['valueQuantity' => ['value' => 5, 'unit' => 'mg/L']];

        return [
            ['status' => 'entered-in-error', ...array_diff_key($this->observation('lab-error', 'laboratory', $value), ['status' => true])],
            [...$this->observation('lab-canceled', 'laboratory', $value), 'status' => 'cancelled'],
            [...$this->observation('vital-error', 'vital-signs', $value), 'status' => 'entered-in-error'],
            ['resourceType' => 'Immunization', 'id' => 'vaccine-error', 'status' => 'entered-in-error', 'vaccineCode' => ['text' => 'Synthetic mistaken vaccine'], 'occurrenceDateTime' => '2026-01-01'],
            ['resourceType' => 'Immunization', 'id' => 'vaccine-refused', 'status' => 'not-done', 'vaccineCode' => ['text' => 'Synthetic refused vaccine'], 'occurrenceDateTime' => '2026-01-01'],
            ['resourceType' => 'MedicationRequest', 'id' => 'prohibited', 'status' => 'active', 'intent' => 'order', 'doNotPerform' => true, 'medicationCodeableConcept' => ['text' => 'Synthetic prohibited drug'], 'category' => [['coding' => [['code' => 'inpatient']]]]],
            ['resourceType' => 'Condition', 'id' => 'condition-error', 'verificationStatus' => ['coding' => [['code' => 'entered-in-error']]], 'code' => ['text' => 'Synthetic mistaken condition']],
            ['resourceType' => 'AllergyIntolerance', 'id' => 'allergy-error', 'verificationStatus' => ['coding' => [['code' => 'entered-in-error']]], 'code' => ['text' => 'Synthetic mistaken allergy']],
            ['resourceType' => 'Procedure', 'id' => 'procedure-error', 'status' => 'entered-in-error', 'code' => ['text' => 'Synthetic mistaken procedure']],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function standing(): array
    {
        return [$this->observation('standing', 'laboratory', ['valueString' => 'Synthetic'], 'Synthetic standing')];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function observation(string $id, string $category, array $value, string $name = 'Synthetic observation'): array
    {
        return ['resourceType' => 'Observation', 'id' => $id, 'status' => 'final', 'category' => [['coding' => [['code' => $category]]]], 'code' => ['text' => $name], 'effectiveDateTime' => '2026-01-01T08:00:00Z', ...$value];
    }

    /** @param  list<array<string, mixed>>  $resources */
    private function import(array $resources): PhrImportResult
    {
        return app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => array_map(static fn (array $resource): array => ['resource' => $resource], $resources)], $this->patient, $this->owner->id);
    }

    private function number(?string $value): ?string
    {
        return $value === null ? null : (str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value);
    }
}

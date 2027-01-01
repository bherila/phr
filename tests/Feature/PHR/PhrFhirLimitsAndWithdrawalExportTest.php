<?php

namespace Tests\Feature\PHR;

use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrPatient;
use App\Models\PhrPatientVital;
use App\Models\User;
use App\Services\PHR\Export\PhrExportDataService;
use App\Services\PHR\Export\PhrFhirExporter;
use App\Services\PHR\Import\PhrFhirImporter;
use App\Support\PHR\PhrReviewStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhrFhirLimitsAndWithdrawalExportTest extends TestCase
{
    private User $owner;

    private PhrPatient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->createUser();
        $response = $this->actingAs($this->owner)->postJson('/api/phr/patients', ['display_name' => 'Synthetic Patient']);
        $this->patient = PhrPatient::query()->findOrFail((int) $response->json('patient.id'));
    }

    /** @return array<string, array{string, string, ?string, string}> */
    public static function limits(): array
    {
        return [
            'systolic only' => ['Systolic >200', 'mmHg', null, 'Systolic >200 mmHg'],
            'diastolic only' => ['Diastolic <50', 'mm[Hg]', 'mm[Hg]', 'Diastolic <50 mm[Hg]'],
            'both' => ['>200/>100', 'mmHg', 'mmHg', '>200/>100 mmHg'],
            'different units' => ['>=200 mmHg / >13.3 kPa', 'mmHg', 'kPa', '>=200 mmHg / >13.3 kPa'],
        ];
    }

    #[DataProvider('limits')]
    public function test_pressure_limits_keep_their_units_and_never_become_measured_numbers(string $value, string $unit, ?string $secondUnit, string $expected): void
    {
        PhrPatientVital::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED,
            'vital_name' => 'Blood pressure', 'vital_date' => '2026-01-01', 'vital_value' => $value, 'unit' => $unit, 'secondary_unit' => $secondUnit,
        ]);
        $bundle = $this->export();
        $this->assertSame($expected, $bundle['entry'][1]['resource']['valueString']);

        app(PhrFhirImporter::class)->importBundle($bundle, $this->patient, $this->owner->id);
        $read = PhrPatientVital::query()->where('import_source', 'fhir')->sole();
        $this->assertSame([$value, $unit, $secondUnit, null, null], [$read->vital_value, $read->unit, $read->secondary_unit, $read->value_numeric, $read->value_numeric_secondary]);
    }

    public function test_unrelated_text_is_not_reinterpreted_as_a_pressure(): void
    {
        PhrPatientVital::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED,
            'vital_name' => 'Synthetic ratio', 'vital_date' => '2026-01-01', 'vital_value' => '>5/>2', 'notes' => 'Private notes',
        ]);
        $observation = $this->export()['entry'][1]['resource'];
        $this->assertSame('>5/>2', $observation['valueString']);
        $this->assertArrayNotHasKey('component', $observation);
        $this->assertArrayNotHasKey('note', $observation);
    }

    public function test_export_reports_a_withdrawal_after_confirmation_without_exposing_private_notes_or_other_review_flags(): void
    {
        $observation = ['resourceType' => 'Observation', 'status' => 'final', 'code' => ['text' => 'Synthetic reading'], 'effectiveDateTime' => '2026-01-01', 'valueQuantity' => ['value' => 5]];
        $medication = ['status' => 'active', 'medicationCodeableConcept' => ['text' => 'Synthetic medication']];
        $resources = [
            [...$observation, 'id' => 'lab', 'category' => [['coding' => [['code' => 'laboratory']]]]],
            [...$observation, 'id' => 'vital', 'category' => [['coding' => [['code' => 'vital-signs']]]]],
            [...$medication, 'id' => 'order', 'resourceType' => 'MedicationRequest', 'intent' => 'order', 'category' => [['coding' => [['code' => 'inpatient']]]]],
            [...$medication, 'id' => 'home', 'resourceType' => 'MedicationStatement', 'medicationCodeableConcept' => ['text' => 'Synthetic home medication']],
        ];
        $importer = app(PhrFhirImporter::class);
        foreach (['final', 'entered-in-error'] as $status) {
            $entries = array_map(static fn (array $row): array => ['resource' => $status === 'final' ? $row : [...$row, 'status' => $status, 'meta' => ['lastUpdated' => '2026-01-02T05:00:00Z']]], $resources);
            $importer->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => $entries], $this->patient, $this->owner->id);
            if ($status === 'final') {
                PhrPatientVital::query()->update(['notes' => 'Private notes']);
                PhrLabResult::query()->update(['notes' => 'Private notes']);
                PhrMedication::query()->update(['review_flags' => json_encode([['code' => 'unrelated', 'message' => 'Private flags']])]);
            } else {
                $this->assertCount(1, $this->export()['entry'], 'The withdrawn records await review.');
            }
            foreach ([PhrPatientVital::class, PhrLabResult::class, PhrMedication::class] as $model) {
                $model::query()->update(['review_status' => PhrReviewStatus::CONFIRMED]);
            }
        }

        $exported = $this->export();
        $this->assertCount(5, $exported['entry']);
        foreach (array_slice($exported['entry'], 1) as $entry) {
            $this->assertSame([['text' => 'The source says this was entered in error. Dated 2026-01-02 05:00:00 UTC.']], $entry['resource']['note'] ?? null, $entry['resource']['id']);
        }
    }

    /** @return array<string, mixed> */
    private function export(): array
    {
        return json_decode(app(PhrFhirExporter::class)->bundleJson(app(PhrExportDataService::class)->load($this->patient)), true, flags: JSON_THROW_ON_ERROR);
    }
}

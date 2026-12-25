<?php

namespace Tests\Feature\PHR;

use App\Models\PhrLabResult;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Models\PhrPatientVital;
use App\Services\PHR\Encounters\PhrStaySummary;
use App\Services\PHR\Export\PhrCcdaExporter;
use App\Services\PHR\Export\PhrCcdaResultEntries;
use App\Services\PHR\Export\PhrExportDataService;
use App\Services\PHR\Export\PhrPdfSummaryRenderer;
use App\Services\PHR\Import\PhrFhirImporter;
use App\Support\PHR\PhrReviewStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\TestCase;
use XMLWriter;

/**
 * A FHIR quantity is stored as its text ("140 mmol/L") and its unit. Everything that shows the
 * two side by side shows the unit once. All values are synthetic.
 */
final class PhrMeasuredValueTest extends TestCase
{
    public function test_a_unit_written_in_the_value_is_shown_and_exported_once(): void
    {
        $owner = $this->createUser();
        $patient = PhrPatient::query()->findOrFail((int) $this->actingAs($owner)->postJson('/api/phr/patients', ['display_name' => 'Synthetic Patient'])->json('patient.id'));
        $observation = static fn (string $id, string $category, float $value, string $unit): array => ['resource' => [
            'resourceType' => 'Observation', 'id' => $id, 'status' => 'final', 'code' => ['text' => $id],
            'category' => [['coding' => [['code' => $category]]]], 'effectiveDateTime' => '2026-01-02T08:00:00Z',
            'valueQuantity' => ['value' => $value, 'unit' => $unit],
        ]];
        app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [
            $observation('Synthetic sodium', 'laboratory', 140, 'mmol/L'),
            $observation('Synthetic weight', 'vital-signs', 70.5, 'kg'),
        ]], $patient, $owner->id);
        $lab = PhrLabResult::query()->sole();
        $vital = PhrPatientVital::query()->sole();
        $this->assertSame(['140 mmol/L', '70.5 kg'], [$lab->value, $vital->vital_value], 'What the source wrote is kept');

        // Search, the review queue, the PDF summary, a stay's summary and a visit's linked records.
        $shown = [
            $this->getJson("/api/phr/patients/{$patient->id}/search?q=synthetic")->assertOk()->getContent(),
            $this->getJson("/api/phr/patients/{$patient->id}/review")->assertOk()->getContent(),
            $this->pdfText($patient),
        ];
        foreach ($shown as $text) {
            $text = str_replace('\\/', '/', (string) $text);
            $this->assertStringContainsString('140 mmol/L', $text);
            $this->assertStringContainsString('70.5 kg', $text);
            $this->assertStringNotContainsString('mmol/L mmol/L', $text);
            $this->assertStringNotContainsString('kg kg', $text);
        }

        $visit = PhrOfficeVisit::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'visit_date' => '2026-01-02', 'visit_type' => 'Synthetic visit']);
        $visit->linkedLabResults()->attach($lab->id, ['patient_id' => $patient->id]);
        $visit->linkedVitals()->attach($vital->id, ['patient_id' => $patient->id]);
        $summary = app(PhrStaySummary::class)->build($patient, $visit->id);
        $linked = $this->getJson("/api/phr/patients/{$patient->id}/office-visits/{$visit->id}")->assertOk()->json('office_visit.linked_records');
        foreach ([$summary['lab_results']['items'][0], $linked['lab_results'][0]] as $item) {
            $this->assertSame(['140', 'mmol/L'], [$item['value'], $item['unit']]);
        }
        foreach ([$summary['vitals']['items'][0], $linked['vitals'][0]] as $item) {
            $this->assertSame(['70.5', 'kg'], [$item['value'], $item['unit']]);
        }
    }

    public function test_a_c_cda_export_gives_each_part_of_a_reading_its_own_unit_when_they_differ(): void
    {
        $owner = $this->createUser();
        $patient = PhrPatient::query()->create(['owner_user_id' => $owner->id, 'display_name' => 'Synthetic Patient']);
        PhrPatientVital::query()->create(['patient_id' => $patient->id, 'user_id' => $owner->id, 'vital_name' => 'Blood pressure', 'vital_value' => '120/10.7', 'value_numeric' => '120', 'value_numeric_secondary' => '10.7', 'unit' => 'mmHg', 'secondary_unit' => 'kPa', 'vital_date' => '2026-01-01']);

        $xml = app(PhrCcdaExporter::class)->documentXml(app(PhrExportDataService::class)->load($patient));

        $this->assertStringContainsString('120 mmHg / 10.7 kPa', $xml);
        $this->assertStringNotContainsString('120/10.7', $xml);
    }

    /** @return array<string, array{string, string, string}> */
    public static function exportedValues(): array
    {
        return [
            'a number' => ['140 mmol/L', 'mmol/L', '<value xsi:type="PQ" value="140" unit="mmol/L"/>'],
            'grouped thousands' => ['1,234 mmol/L', 'mmol/L', '<value xsi:type="PQ" value="1234" unit="mmol/L"/>'],
            'a comma that may be a decimal one' => ['5,4 mmol/L', 'mmol/L', '<value xsi:type="ST">5,4 mmol/L</value>'],
            'a range' => ['5-10 /HPF', '/HPF', '<value xsi:type="ST">5-10 /HPF</value>'],
        ];
    }

    #[DataProvider('exportedValues')]
    public function test_a_c_cda_export_states_such_a_value_as_a_number_and_its_unit_or_as_written(string $value, string $unit, string $expected): void
    {
        $patient = PhrPatient::query()->findOrFail((int) $this->actingAs($this->createUser())->postJson('/api/phr/patients', ['display_name' => 'Synthetic Patient'])->json('patient.id'));
        $lab = PhrLabResult::query()->create(['patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'analyte' => 'Synthetic sodium', 'value' => $value, 'unit' => $unit]);
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startElement('entries');
        $xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        (new PhrCcdaResultEntries('synthetic-key'))->write($xml, [$lab]);
        $xml->endElement();

        $this->assertStringContainsString($expected, $xml->outputMemory());
    }

    public function test_a_blood_pressure_reads_as_both_numbers_and_a_bare_number_without_padding(): void
    {
        $this->assertSame('120/80', (new PhrPatientVital(['value_numeric' => '120.0000000000', 'value_numeric_secondary' => '80.0000000000', 'unit' => 'mmHg']))->displayValue());
        $sameUnit = new PhrPatientVital(['value_numeric' => '120', 'value_numeric_secondary' => '80', 'unit' => 'mmHg', 'secondary_unit' => 'mm[Hg]']);
        $this->assertSame(['120/80', 'mmHg'], [$sameUnit->displayValue(), $sameUnit->displayUnit()]);
        $mixed = new PhrPatientVital(['value_numeric' => '120', 'value_numeric_secondary' => '10.7', 'unit' => 'mmHg', 'secondary_unit' => 'kPa']);
        $this->assertSame(['120 mmHg / 10.7 kPa', null], [$mixed->displayValue(), $mixed->displayUnit()]);
        $limit = new PhrPatientVital(['vital_value' => '>200 mmHg / 13.3 kPa', 'value_numeric_secondary' => '13.3', 'unit' => 'mmHg', 'secondary_unit' => 'kPa']);
        $this->assertSame(['>200 mmHg / 13.3 kPa', null], [$limit->displayValue(), $limit->displayUnit()]);
        $this->assertSame('98.6', (new PhrPatientVital(['value_numeric' => '98.6000000000', 'unit' => 'F']))->displayValue());
        $this->assertNull((new PhrPatientVital(['vital_name' => 'Synthetic']))->displayValue());
    }

    private function pdfText(PhrPatient $patient): string
    {
        // Only reviewed records are exported.
        PhrLabResult::query()->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        PhrPatientVital::query()->update(['review_status' => PhrReviewStatus::CONFIRMED]);

        return (new Parser)->parseContent(app(PhrPdfSummaryRenderer::class)->render(app(PhrExportDataService::class)->load($patient)))->getText();
    }
}

<?php

namespace Tests\Feature\PHR;

use App\Models\PhrLabResult;
use App\Models\PhrPatient;
use App\Models\PhrPatientAccessEvent;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Services\PHR\Export\PhrCcdaExporter;
use App\Services\PHR\Export\PhrExportDataService;
use App\Services\PHR\Export\PhrFhirExporter;
use App\Services\PHR\Import\Ehi\Mapping\EhiTargetDigest;
use App\Services\PHR\Import\PhrCcdaImporter;
use App\Services\PHR\Import\PhrFhirImporter;
use App\Services\PHR\Import\PhrStructuredDataImporter;
use App\Services\PHR\Labs\LabReading;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use App\Support\AgentApi\AgentApiScopes;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\TestCase;

/** The same test from every lab as one series, and a panel across dates. */
final class PhrLabTrendsTest extends TestCase
{
    use ConfiguresPassportKeys;

    private User $owner;

    private PhrPatient $patient;

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->createUser();
        $this->patient = $this->patientOf($this->owner);
    }

    public function test_one_test_from_several_labs_is_one_line_in_one_unit(): void
    {
        $bmp = $this->lab(['test_name' => 'Basic Metabolic Panel', 'analyte' => 'Glucose', 'value' => '99', 'unit' => 'mg/dL', 'range_min' => 70, 'range_max' => 99, 'collection_datetime' => '2024-01-10 08:00:00']);
        $cmp = $this->lab(['test_name' => 'CMP', 'analyte' => 'GLUCOSE, SERUM', 'value' => '5.5', 'unit' => 'mmol/L', 'range_min' => 3.9, 'range_max' => 5.5, 'collection_datetime' => '2025-01-10 08:00:00']);
        $coded = $this->lab(['analyte' => 'Glukose', 'loinc_code' => '2345-7', 'value' => '101', 'unit' => 'mg/dL', 'result_datetime' => '2026-01-10 08:00:00']);
        $urine = $this->lab(['test_name' => 'Urinalysis', 'analyte' => 'Glucose', 'value' => '50', 'unit' => 'mg/dL', 'collection_datetime' => '2025-06-10 08:00:00']);

        $trend = $this->trend('glucose');
        $this->assertSame([$bmp->id, $cmp->id, $coded->id], array_column($trend['points'], 'result_id'));
        $this->assertEquals([99, 99.09, 101], array_column($trend['points'], 'value'));
        $this->assertSame([false, true, false], array_column($trend['points'], 'converted'));
        $this->assertSame(['name', 'name', 'loinc'], array_column($trend['points'], 'matched_by'));
        $this->assertSame(['mg/dL', ['bmp', 'cmp'], 3], [$trend['unit'], $trend['panels'], $trend['total_points']]);
        $this->assertEqualsWithDelta(70.26, $trend['points'][1]['range_min'], 0.01);
        $this->assertSame(['GLUCOSE, SERUM', '5.5', 'mmol/L'], [$trend['points'][1]['source_name'], $trend['points'][1]['source_value'], $trend['points'][1]['source_unit']]);
        $this->assertSame($trend, $this->trend((string) $cmp->id), 'Any of its results names the test');
        $this->assertSame([$urine->id], array_column($this->trend((string) $urine->id)['points'], 'result_id'));
        $this->assertSame('5.5', $cmp->refresh()->value, 'Reading changes no record');
    }

    public function test_results_that_do_not_stand_are_left_out(): void
    {
        $this->sodium('139', '2026-01-01', ['review_status' => 'pending_review']);
        $this->sodium('150', '2026-01-02', ['review_status' => 'rejected']);
        $this->sodium('151', '2026-01-03', ['retracted_at' => now()]);
        $this->sodium('152', '2026-01-04', ['result_status' => 'Entered-in-error']);
        $this->sodium('153', '2026-01-05')->delete();
        $this->sodium('154', '2026-01-06', ['patient_id' => $this->patientOf($this->owner)->id]);

        $points = $this->trend('sodium')['points'];
        $this->assertEquals([139], array_column($points, 'value'));
        $this->assertSame(['pending_review'], array_column($points, 'review_status'));
    }

    public function test_the_panel_arrow_ignores_a_rejected_result_and_sees_other_names(): void
    {
        $this->sodium('135', '2026-01-01', ['analyte' => 'Na', 'unit' => 'mEq/L']);
        $this->sodium('150', '2026-01-02', ['review_status' => 'rejected']);
        $latest = $this->sodium('140', '2026-01-03');
        $this->assertSame('up', $this->arrow($latest));

        $this->sodium('<150', '2026-01-04');
        $this->assertNull($this->arrow($this->sodium('>120', '2026-01-05')), 'A bound has no direction');
        $this->assertNull($this->arrow($this->sodium('140', '2026-01-06')), 'A bound is not compared with, nor skipped for an older result');
        // Two records of one draw are each compared with the draw before.
        $first = $this->sodium('138', '2026-01-07');
        $second = $this->sodium('138', '2026-01-07');
        $this->assertSame(['down', 'down'], [$this->arrow($first), $this->arrow($second)]);
        $this->assertNull($this->arrow($this->lab(['analyte' => 'Sodium', 'value' => 'Hemolyzed', 'collection_datetime' => '2026-01-08'])));
        $this->assertSame('up', $this->arrow($this->sodium('139', '2026-01-09')), 'Words are passed over');
        $this->sodium('<130', '2026-01-10', ['unit' => null]);
        $this->assertNull($this->arrow($this->sodium('137', '2026-01-11')), 'A bound that cannot be converted still ends the comparison');
        $this->assertSame('up', $this->arrow($this->sodium('138', '2026-01-12')));
    }

    public function test_only_a_result_that_stands_has_a_trend_to_open(): void
    {
        $standing = $this->sodium('139', '2026-01-01');
        $rejected = $this->sodium('150', '2026-01-01', ['review_status' => 'rejected']);
        $canceled = $this->sodium('151', '2026-01-01', ['result_status' => 'canceled']);
        $rows = $this->actingAs($this->owner)->getJson($this->url("labs/{$rejected->id}"))->assertOk()->json('panel.rows');
        $this->assertSame([$standing->id => true, $rejected->id => false, $canceled->id => false], array_column($rows, 'has_trend', 'id'));
    }

    /** @return iterable<string, array{0: string, 1: float|null, 2: float|null, 3: string|null}> */
    public static function writtenValues(): iterable
    {
        // text, stored number, number read, comparator read
        yield 'a limit with its unit' => ['<5 mmol/L', 5.0, 5.0, '<'];
        yield 'a limit with its unit and no number' => ['> 60 mL/min/1.73', null, 60.0, '>'];
        yield 'a limit in words' => ['> or = 60', 60.0, 60.0, '>='];
        yield 'a limit in a sign' => ['≥1,200', null, 1200.0, '>='];
        yield 'a limit in scientific notation' => ['<1.0E+01 IU/mL', null, 10.0, '<'];
        yield 'a small limit in scientific notation' => ['<=1.2e-3', null, 0.0012, '<='];
        yield 'a limit whose unit starts with E' => ['<5E3/uL', null, 5.0, '<'];
        yield 'a negative limit' => ['<-1.2 mmol/L', null, -1.2, '<'];
        yield 'a signed limit with its number' => ['>= +3', 3.0, 3.0, '>='];
        yield 'a number past what can be held' => ['1e999', null, null, null];
        yield 'thousands' => ['1,234', null, 1234.0, null];
        yield 'a decimal comma an import misread' => ['5,4', 54.0, null, null];
        yield 'a decimal comma beside its number' => ['5,4', 5.4, 5.4, null];
        yield 'a limit with a decimal comma' => ['<0,9', null, null, null];
        yield 'a stored number' => ['140 mmol/L', 140.0, 140.0, null];
    }

    #[DataProvider('writtenValues')]
    public function test_a_value_is_read_as_the_lab_wrote_it(string $text, ?float $stored, ?float $number, ?string $comparator): void
    {
        $reading = LabReading::of($this->sodium($text, '2026-01-01', ['value_numeric' => $stored, 'value_comparator' => '']));
        $this->assertSame([$number, $comparator], [$reading->value, $reading->comparator]);
    }

    public function test_a_value_repeated_after_a_correction_is_the_one_shown(): void
    {
        $first = $this->sodium('139', '2026-01-01');
        $second = $this->sodium('141', '2026-01-01');
        $third = $this->sodium('139', '2026-01-01');
        $cell = $this->panel('bmp')['draws'][0]['results']['sodium'];
        $this->assertSame([$third->id, [$first->id, $third->id], [$second->id]], [$cell['result_id'], $cell['result_ids'], $cell['other_result_ids']]);
        $this->assertSame($third->id, $this->actingAs($this->owner)->getJson($this->url('lab-trends'))->json('tests.0.latest.result_id'));
    }

    public function test_the_loinc_code_a_migration_added_leaves_a_pending_ehi_proposals_digest_as_it_was(): void
    {
        $lab = $this->sodium('139', '2026-01-01');
        $older = (new PhrLabResult)->setRawAttributes(array_diff_key($lab->getAttributes(), ['loinc_code' => true]), true);
        $this->assertSame(EhiTargetDigest::of($older), EhiTargetDigest::of($lab));
        $this->assertNotSame(EhiTargetDigest::of($older), EhiTargetDigest::of($lab->forceFill(['loinc_code' => '2951-2'])));
    }

    public function test_one_measurement_from_two_sources_is_one_point_and_what_has_no_place_says_why(): void
    {
        $first = $this->sodium('140', '2026-01-01 08:00:00');
        $second = $this->sodium('140.0', '2026-01-01 08:00:00', ['analyte' => 'Sodium Level']);
        $bound = $this->sodium('<120', '2026-01-02');
        $noUnit = $this->sodium('141', '2026-01-03', ['unit' => null]);
        $words = $this->sodium('Hemolyzed', '2026-01-04');
        $noDate = $this->sodium('142', null);
        $otherUnit = $this->sodium('3', '2026-01-05', ['unit' => 'g/L', 'loinc_code' => '2951-2']);

        $trend = $this->trend('sodium');
        $this->assertSame([[$first->id, $second->id], [$bound->id]], array_column($trend['points'], 'result_ids'));
        $this->assertSame([null, '<'], array_column($trend['points'], 'comparator'));
        $this->assertEquals(120, $trend['points'][1]['value']);
        $this->assertSame(
            [[$noDate->id, 'no_date'], [$noUnit->id, 'no_unit'], [$words->id, 'not_numeric'], [$otherUnit->id, 'other_unit']],
            array_map(static fn (array $point): array => [$point['result_id'], $point['reason']], $trend['not_comparable']),
        );
    }

    public function test_values_a_conversion_rounds_to_one_number_are_not_one_measurement(): void
    {
        $wbc = fn (string $value, string $unit): PhrLabResult => $this->lab(['analyte' => 'WBC', 'value' => $value, 'unit' => $unit, 'collection_datetime' => '2026-01-01 08:00:00']);
        $first = $wbc('10001', 'cells/uL');
        $second = $wbc('10002', 'cells/uL');
        $again = $wbc('10.002', 'K/uL');

        $this->assertSame([[$first->id], [$second->id, $again->id]], array_column($this->trend('wbc')['points'], 'result_ids'));
        $cell = $this->panel('cbc')['draws'][0]['results']['wbc'];
        $this->assertSame([$again->id, [$first->id]], [$cell['result_id'], $cell['other_result_ids']]);

        // The pair labs publish for one creatinine.
        $creatinine = array_map(fn (array $written): int => $this->lab(['analyte' => 'Creatinine', 'value' => $written[0], 'unit' => $written[1], 'collection_datetime' => '2026-01-01 08:00:00'])->id, [['88.4', 'umol/L'], ['1', 'mg/dL']]);
        $this->assertSame([$creatinine], array_column($this->trend('creatinine')['points'], 'result_ids'));

        // 1400 * 0.001 is not quite the float 1.4, but it is one value in two units.
        $eosinophils = array_map(fn (array $written): int => $this->lab(['analyte' => 'Eosinophils', 'value' => $written[0], 'unit' => $written[1], 'collection_datetime' => '2026-01-01 08:00:00'])->id, [['1400', 'cells/uL'], ['1.4', 'K/uL']]);
        $this->assertSame([$eosinophils], array_column($this->trend((string) $eosinophils[0])['points'], 'result_ids'));
    }

    public function test_an_unknown_test_with_no_unit_is_listed_and_one_that_has_none_is_charted(): void
    {
        $percent = $this->lab(['analyte' => 'Neutrophils', 'value' => '60', 'collection_datetime' => '2026-01-01']);
        $count = $this->lab(['analyte' => 'Neutrophils', 'value' => '4.2', 'unit' => ' ', 'collection_datetime' => '2026-01-02']);
        $trend = $this->trend((string) $count->id);
        $this->assertSame([[], [[$percent->id, 'no_unit'], [$count->id, 'no_unit']]], [
            $trend['points'],
            array_map(static fn (array $point): array => [$point['result_id'], $point['reason']], $trend['not_comparable']),
        ]);
        $this->assertNull($this->arrow($count));

        $this->lab(['analyte' => 'INR', 'value' => '1.1', 'collection_datetime' => '2026-01-01']);
        $this->assertEquals([1.1], array_column($this->trend('inr')['points'], 'value'));
        $stated = $this->lab(['analyte' => 'Hepatitis B surface antigen', 'value' => '0.2', 'unit' => 'index', 'collection_datetime' => '2026-01-01']);
        $this->assertEquals([0.2], array_column($this->trend((string) $stated->id)['points'], 'value'), 'An index says what it is');
    }

    public function test_a_point_says_whether_its_range_includes_its_bounds(): void
    {
        $this->sodium('139', '2026-01-01', ['range_min' => 135, 'range_max' => 145, 'range_min_inclusive' => true, 'range_max_inclusive' => false]);
        $this->sodium('139', '2026-01-02', ['range_max' => 145]);
        $points = $this->trend('sodium')['points'];
        $this->assertSame([[true, false], [null, null]], array_map(static fn (array $point): array => [$point['range_min_inclusive'], $point['range_max_inclusive']], $points));
    }

    public function test_a_number_with_no_text_reads_without_its_columns_zeros(): void
    {
        $this->lab(['analyte' => 'Potassium', 'value_numeric' => '4.1', 'unit' => 'mmol/L', 'collection_datetime' => '2026-01-01']);
        $this->lab(['analyte' => 'Potassium', 'value_numeric' => '10', 'unit' => 'mmol/L', 'collection_datetime' => '2026-01-02']);
        $this->assertSame(['4.1', '10'], array_column($this->trend('potassium')['points'], 'source_value'));
    }

    public function test_the_summary_lists_tests_in_catalog_order_and_names_what_it_does_not_know(): void
    {
        $this->sodium('138', '2026-01-01');
        $latest = $this->sodium('140', '2026-01-02');
        $this->lab(['analyte' => 'WBC', 'value' => '6.1', 'unit' => 'K/uL', 'collection_datetime' => '2026-01-01']);
        $this->lab(['analyte' => 'Zinc', 'value' => '80', 'unit' => 'mcg/dL', 'collection_datetime' => '2026-01-01']);
        $zinc = $this->lab(['analyte' => 'ZINC', 'value' => '82', 'unit' => 'ug/dL', 'collection_datetime' => '2026-01-02']);

        $summary = $this->actingAs($this->owner)->getJson($this->url('lab-trends'))->assertOk()->json();
        $this->assertSame([['wbc', 1], ['sodium', 2]], array_map(static fn (array $test): array => [$test['key'], $test['count']], $summary['tests']));
        $this->assertSame($latest->id, $summary['tests'][1]['latest']['result_id']);
        $this->assertSame([['ZINC', 2, $zinc->id]], array_map(static fn (array $test): array => [$test['name'], $test['count'], $test['latest']['result_id']], $summary['unmatched']));
        $this->assertSame(['cbc', 'bmp', 'cmp'], array_column($summary['panels'], 'key'));
        $this->assertCount(2, $this->trend((string) $zinc->id)['points']);
    }

    public function test_the_list_carries_each_tests_newest_measurements_for_a_small_trend(): void
    {
        $this->sodium('<120', '2025-12-01');
        foreach (range(1, 10) as $day) {
            $this->sodium((string) (130 + $day), sprintf('2026-01-%02d', $day));
        }
        $this->sodium('Hemolyzed', '2026-01-11');
        $this->sodium('150', '2026-01-12', ['review_status' => 'rejected']);

        $test = $this->actingAs($this->owner)->getJson($this->url('lab-trends'))->assertOk()->json('tests.0');
        // The latest result is what the lab last reported; the trend is only of what can be drawn.
        $this->assertSame(['Hemolyzed', 12], [$test['latest']['source_value'], $test['count']]);
        $this->assertEquals([133, 134, 135, 136, 137, 138, 139, 140], array_column($test['recent'], 'value'));
        $this->assertSame('2026-01-10 00:00:00', $test['recent'][7]['at']);
        $this->assertNull($test['previous']);
    }

    public function test_the_list_names_the_measurement_the_latest_one_moved_from(): void
    {
        $previous = fn (): mixed => $this->actingAs($this->owner)->getJson($this->url('lab-trends'))->assertOk()->json('tests.0.previous');
        $this->sodium('138', '2026-01-01');
        $this->assertNull($previous());

        // A correction is of the same moment, so it did not move from what it corrects.
        $this->sodium('150', '2026-01-03');
        $this->sodium('141', '2026-01-03');
        $this->assertEquals(['at' => '2026-01-01 00:00:00', 'value' => 138], $previous());

        // Words are passed over; a bound is not, and has no number to have moved from.
        $this->sodium('Hemolyzed', '2026-01-04');
        $this->sodium('142', '2026-01-05');
        $this->assertEquals(['at' => '2026-01-03 00:00:00', 'value' => 141], $previous());
        $this->sodium('<120', '2026-01-06');
        $this->assertNull($previous());
        $this->sodium('139', '2026-01-07');
        $this->assertNull($previous());
    }

    public function test_a_panel_is_its_tests_across_draws_whatever_was_ordered(): void
    {
        $this->sodium('138', '2026-01-01 08:00:00', ['test_name' => 'BMP']);
        $this->lab(['test_name' => 'BMP', 'analyte' => 'Creatinine', 'value' => '0.9', 'unit' => 'mg/dL', 'collection_datetime' => '2026-01-01 08:00:00']);
        $this->lab(['test_name' => 'CMP', 'analyte' => 'ALT', 'value' => '20', 'unit' => 'U/L', 'collection_datetime' => '2026-02-01 08:00:00']);
        $old = $this->sodium('139', '2026-02-01 08:00:00', ['test_name' => 'CMP']);
        $corrected = $this->sodium('141', '2026-02-01 08:00:00', ['test_name' => 'CMP']);

        $bmp = $this->panel('bmp');
        $this->assertSame(['creatinine', 'sodium'], array_column($bmp['tests'], 'key'));
        $this->assertSame(['2026-02-01 08:00:00', '2026-01-01 08:00:00'], array_column($bmp['draws'], 'at'));
        $this->assertSame([$corrected->id, [$old->id]], [$bmp['draws'][0]['results']['sodium']['result_id'], $bmp['draws'][0]['results']['sodium']['other_result_ids']]);
        $this->assertSame(['creatinine', 'sodium', 'alt'], array_column($this->panel('cmp')['tests'], 'key'));
        $this->assertSame([[], 0, []], array_values(array_intersect_key($this->panel('lipid'), array_flip(['tests', 'total_draws', 'draws']))));
        $this->actingAs($this->owner)->getJson($this->url('lab-panels/thyroid'))->assertNotFound();
    }

    public function test_only_people_with_access_read_them_and_a_shared_read_is_recorded(): void
    {
        $lab = $this->sodium('140', '2026-01-01');
        $paths = ['lab-trends', 'lab-trends/sodium', "lab-trends/{$lab->id}", 'lab-panels/bmp'];
        $stranger = $this->createUser();
        foreach ($paths as $path) {
            $this->actingAs($stranger)->getJson($this->url($path))->assertNotFound();
        }
        $this->actingAs($this->owner)->getJson($this->url('lab-trends/unobtainium'))->assertNotFound();
        $this->getJson($this->url('lab-trends/999999'))->assertNotFound();
        $other = $this->lab(['patient_id' => $this->patientOf($stranger)->id, 'analyte' => 'Sodium', 'value' => '1', 'unit' => 'mmol/L']);
        $this->getJson($this->url("lab-trends/{$other->id}"))->assertNotFound();

        $this->grant($this->patient, $stranger, PhrPatientUserAccess::LEVEL_VIEWER);
        foreach ($paths as $path) {
            PhrPatientAccessEvent::query()->delete();
            $this->actingAs($stranger)->getJson($this->url($path))->assertOk();
            $this->assertSame(['viewed', 'lab-results'], array_values(PhrPatientAccessEvent::query()->sole()->only(['kind', 'resource_type'])), $path);
        }
    }

    public function test_the_list_groups_panels_by_what_their_names_mean(): void
    {
        $this->lab(['test_name' => 'CBC', 'analyte' => 'WBC']);
        $this->lab(['test_name' => 'Complete Blood Count w/ Diff', 'analyte' => 'WBC']);
        $this->lab(['test_name' => 'Hepatic Panel', 'analyte' => 'ALT']);
        $labs = collect($this->actingAs($this->owner)->getJson($this->url('lab-results'))->assertOk()->json('lab_results'));
        $this->assertSame(['CBC' => 'Complete blood count', 'Complete Blood Count w/ Diff' => 'Complete blood count', 'Hepatic Panel' => null], $labs->sortBy('id')->pluck('panel_group', 'test_name')->all());
    }

    public function test_a_loinc_code_is_written_checked_and_goes_with_its_analyte(): void
    {
        $url = $this->url('lab-results');
        $this->actingAs($this->owner)->postJson($url, ['analyte' => 'Glukose', 'loinc_code' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('loinc_code');
        $id = (int) $this->postJson($url, ['analyte' => 'Glukose', 'value' => '90', 'unit' => 'mg/dL', 'loinc_code' => '2345-7', 'result_datetime' => '2026-01-01 08:00:00'])
            ->assertCreated()->assertJsonPath('lab_result.loinc_code', '2345-7')->json('lab_result.id');
        $this->assertSame('glucose', $this->trend((string) $id)['key']);
        $this->patchJson("{$url}/{$id}", ['analyte' => 'Kreatinin'])->assertOk()->assertJsonPath('lab_result.loinc_code', null);
    }

    public function test_a_manager_is_offered_the_tests_an_unrecognized_result_could_be(): void
    {
        $offered = fn (PhrLabResult $lab): array => array_column($this->actingAs($this->owner)->getJson($this->url("lab-trends/{$lab->id}"))->assertOk()->json('choices'), 'loinc_code', 'name');
        $unknown = $this->lab(['analyte' => 'Natrium', 'value' => '140', 'unit' => 'mmol/L']);
        $this->assertSame('2951-2', $offered($unknown)['Sodium']);
        $this->assertArrayNotHasKey('Hematocrit', $offered($unknown), 'Not a unit it is reported in');
        $this->assertSame('14749-6', $offered($unknown)['Glucose'], 'The code for moles, as the result is');
        $this->assertArrayNotHasKey('Vitamin D, 25-hydroxy', $offered($this->lab(['analyte' => 'Vit D', 'value' => '75', 'unit' => 'nmol/L'])), 'No code for moles');
        $this->assertSame('2345-7', $offered($this->lab(['analyte' => 'Glukose', 'value' => '90', 'unit' => 'mg/dL']))['Glucose']);
        $this->assertSame([], $offered($this->lab(['analyte' => 'Sodium', 'test_name' => 'Urine electrolytes', 'value' => '40', 'unit' => 'mmol/L'])));
        $this->assertSame([], $offered($this->lab(['analyte' => 'Glucose', 'loinc_code' => '2339-0', 'value' => '90', 'unit' => 'mg/dL'])));
        $this->assertSame([], $offered($this->sodium('140', '2026-01-01')), 'Already recognized');

        $viewer = $this->createUser();
        $this->grant($this->patient, $viewer, PhrPatientUserAccess::LEVEL_VIEWER);
        $this->actingAs($viewer)->getJson($this->url("lab-trends/{$unknown->id}"))->assertOk()->assertJsonPath('choices', [])->assertJsonPath('can_manage', false);
    }

    public function test_choosing_a_test_sets_all_the_results_shown_or_none(): void
    {
        $natrium = fn (string $value, string $at, array $more = []): PhrLabResult => $this->lab(['analyte' => 'Natrium', 'value' => $value, 'unit' => 'mmol/L', 'collection_datetime' => $at, ...$more]);
        $first = $natrium('140', '2026-01-01');
        $second = $natrium('141', '2026-01-02');
        $third = $natrium('Hemolyzed', '2026-01-03');
        $ids = [$third->id, $first->id, $second->id];
        $seen = $this->actingAs($this->owner)->getJson($this->url("lab-trends/{$first->id}"))->assertOk()->json('series');
        $codes = fn (): array => PhrLabResult::withTrashed()->whereKey($ids)->orderBy('id')->pluck('loinc_code')->all();
        $choose = fn (array $with = []): TestResponse => $this->patchJson($this->url('lab-results/loinc-code'), ['loinc_code' => '2951-2', 'series' => $seen, 'result_ids' => $ids, ...$with]);

        // Any one of them no longer the test the person saw refuses them all.
        foreach ([
            'renamed' => ['analyte' => 'Kalium'], 'given another unit' => ['unit' => 'g/L'], 'given a code' => ['loinc_code' => '2823-3'],
            'rejected' => ['review_status' => 'rejected'], 'canceled' => ['result_status' => 'canceled'], 'deleted' => ['deleted_at' => now()],
            'another patient\'s' => ['patient_id' => $this->patientOf($this->owner)->id],
        ] as $change => $attributes) {
            $before = array_intersect_key($second->getAttributes(), $attributes) + array_fill_keys(array_keys($attributes), null);
            PhrLabResult::withTrashed()->whereKey($second->id)->update($attributes);
            $choose()->assertConflict();
            $this->assertSame([null, $attributes['loinc_code'] ?? null, null], $codes(), "One was {$change}");
            PhrLabResult::withTrashed()->whereKey($second->id)->update($before);
        }
        $choose(['loinc_code' => '718-7'])->assertUnprocessable()->assertJsonValidationErrors('loinc_code');
        $this->assertSame([null, null, null], $codes(), 'Hemoglobin is not reported in mmol/L here');

        $viewer = $this->createUser();
        $this->grant($this->patient, $viewer, PhrPatientUserAccess::LEVEL_VIEWER);
        $this->actingAs($viewer)->getJson($this->url("lab-trends/{$first->id}"))->assertOk()->assertJsonPath('series', null);
        $choose()->assertForbidden();
        $this->actingAs($this->createUser());
        $choose()->assertNotFound();

        $this->actingAs($this->owner);
        $choose()->assertNoContent();
        $this->assertSame(['2951-2', '2951-2', '2951-2'], $codes());
        $this->assertSame('sodium', $this->trend((string) $third->id)['key']);
        $choose()->assertConflict();
        $this->getJson($this->url('lab-trends/sodium'))->assertOk()->assertJsonPath('series', null);
    }

    public function test_a_code_filled_on_import_reopens_review_only_where_it_names_another_test(): void
    {
        $import = function (?string $loinc, string $analyte, string $panel = 'BMP'): PhrLabResult {
            app(PhrStructuredDataImporter::class)->importUnreviewed($this->patient, $this->owner->id, 'phr_lab_result', [[
                'external_id' => "result-{$analyte}", 'test_name' => $panel, 'analyte' => $analyte, 'loinc_code' => $loinc, 'value' => '90', 'unit' => 'mg/dL',
            ]], ['import_source' => 'synthetic']);

            return PhrLabResult::query()->where(['patient_id' => $this->patient->id, 'external_id' => "result-{$analyte}"])->sole();
        };
        foreach ([
            ['Glucose', '2345-7', 'confirmed', 'BMP'],
            ['Glucose, Serum', '3094-0', 'pending_review', 'BMP'],
            ['GLUCOSE', '2339-0', 'pending_review', 'BMP'],
            ['Glukose', '2345-7', 'confirmed', 'BMP'],
            // The panel says it is not the ordinary glucose the code names; an unknown code agrees.
            ['Glucose 1', '2345-7', 'pending_review', 'Glucose Tolerance Test'],
            ['Glucose 2', '20438-8', 'confirmed', 'Glucose Tolerance Test'],
        ] as [$analyte, $loinc, $status, $panel]) {
            $import(null, $analyte, $panel)->update(['review_status' => 'confirmed']);
            $this->assertSame([$loinc, $status], array_values($import($loinc, $analyte, $panel)->only(['loinc_code', 'review_status'])), "{$analyte} {$loinc}");
        }
    }

    public function test_a_fhir_result_without_its_report_keeps_its_panel_and_only_a_loinc_system_gives_a_code(): void
    {
        $coding = static fn (string $system, string $code): array => ['system' => $system, 'code' => $code, 'display' => 'Natrium'];
        $observation = static fn (string $id, array $code): array => ['fullUrl' => "urn:uuid:{$id}", 'resource' => [
            'resourceType' => 'Observation', 'id' => $id, 'status' => 'final', 'category' => [['coding' => [['code' => 'laboratory']]]],
            'code' => $code, 'effectiveDateTime' => '2026-01-01T08:00:00Z', 'valueQuantity' => ['value' => 140, 'unit' => 'mmol/L'],
        ]];
        $results = [
            $observation('na', ['text' => 'Natrium', 'coding' => [$coding('https://lab.example.test/loinc-local', '2823-3'), $coding('urn:oid:2.16.840.1.113883.6.1', '2951-2')]]),
            $observation('untexted', ['coding' => [$coding('https://lab.example.test/loinc-local', '2823-3')]]),
        ];
        $report = ['fullUrl' => 'urn:uuid:report', 'resource' => ['resourceType' => 'DiagnosticReport', 'id' => 'report', 'status' => 'final', 'code' => ['text' => 'BMP'], 'result' => [['reference' => 'urn:uuid:na'], ['reference' => 'urn:uuid:untexted']]]];
        $import = function (array $entries): array {
            app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => $entries], $this->patient, $this->owner->id);

            return PhrLabResult::query()->where('patient_id', $this->patient->id)->orderBy('id')->get()->map(static fn (PhrLabResult $lab): array => [$lab->test_name, $lab->loinc_code, $lab->review_status])->all();
        };

        $this->assertSame([['BMP', '2951-2', 'pending_review'], ['BMP', null, 'pending_review']], $import([...$results, $report]));
        PhrLabResult::query()->where('patient_id', $this->patient->id)->update(['review_status' => 'confirmed']);
        $kept = [['BMP', '2951-2', 'confirmed'], ['BMP', null, 'confirmed']];
        $this->assertSame($kept, $import($results), 'The bundle says nothing of the panel');
        $this->assertSame($kept, $import([...$results, $report]));

        // A bundle that does name the panel is still followed, and a result's own name follows its source.
        $report['resource']['code']['text'] = 'Metabolic panel';
        $this->assertSame([['Metabolic panel', '2951-2', 'pending_review'], ['Metabolic panel', null, 'pending_review']], $import([...$results, $report]));
        PhrLabResult::query()->where('patient_id', $this->patient->id)->update(['test_name' => 'Natrium']);
        $results[0]['resource']['code']['text'] = 'Sodium';
        $this->assertSame('Sodium', $import($results)[0][0]);
    }

    public function test_fhir_keeps_the_code_and_the_reports_name_and_round_trips(): void
    {
        $observation = static fn (string $id, string $text, ?string $loinc, array $more = []): array => ['fullUrl' => "urn:uuid:{$id}", 'resource' => [
            'resourceType' => 'Observation', 'id' => $id, 'status' => 'final',
            'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'laboratory']]]],
            'code' => array_filter(['text' => $text, 'coding' => $loinc === null ? null : [['system' => 'http://loinc.org', 'code' => $loinc]]]),
            'effectiveDateTime' => '2026-01-01T08:00:00Z', 'valueQuantity' => ['value' => 140, 'unit' => 'mmol/L'], ...$more,
        ]];
        $bundle = ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [
            $observation('na', 'Natrium', '2951-2'),
            $observation('k', 'Potassium', null),
            $observation('tsh', 'TSH', null),
            ['fullUrl' => 'urn:uuid:report', 'resource' => ['resourceType' => 'DiagnosticReport', 'id' => 'report', 'status' => 'final', 'code' => ['text' => 'Basic Metabolic Panel'], 'result' => [['reference' => 'urn:uuid:na'], ['reference' => 'Observation/k']]]],
        ]];
        app(PhrFhirImporter::class)->importBundle($bundle, $this->patient, $this->owner->id);
        $labs = PhrLabResult::query()->where('patient_id', $this->patient->id)->orderBy('id')->get()->keyBy('analyte');
        $this->assertSame(['2951-2', null, null], [$labs['Natrium']->loinc_code, $labs['Potassium']->loinc_code, $labs['TSH']->loinc_code]);
        $this->assertSame(['Basic Metabolic Panel', 'Basic Metabolic Panel', 'TSH'], [$labs['Natrium']->test_name, $labs['Potassium']->test_name, $labs['TSH']->test_name]);

        // A row read before codes and panels were kept gains its code without its review being reopened.
        PhrLabResult::query()->whereKey($labs['Natrium']->id)->update(['loinc_code' => null, 'test_name' => 'Natrium', 'review_status' => 'confirmed']);
        app(PhrFhirImporter::class)->importBundle($bundle, $this->patient, $this->owner->id);
        $this->assertSame(['2951-2', 'Natrium', 'confirmed'], array_values($labs['Natrium']->refresh()->only(['loinc_code', 'test_name', 'review_status'])));
        $this->assertSame(3, PhrLabResult::query()->where('patient_id', $this->patient->id)->count());

        // Nor one whose code has no text, which was read with no panel at all.
        unset($bundle['entry'][0]['resource']['code']['text']);
        $bundle['entry'][0]['resource']['code']['coding'][0]['display'] = 'Natrium';
        PhrLabResult::query()->whereKey($labs['Natrium']->id)->update(['test_name' => null, 'review_status' => 'confirmed']);
        app(PhrFhirImporter::class)->importBundle($bundle, $this->patient, $this->owner->id);
        $this->assertSame([null, 'confirmed'], array_values($labs['Natrium']->refresh()->only(['test_name', 'review_status'])));

        // A code a person cleared is not put back; one they never touched is.
        $this->actingAs($this->owner)->patchJson($this->url("lab-results/{$labs['Natrium']->id}"), ['loinc_code' => null])->assertOk()->assertJsonPath('lab_result.loinc_code', null);
        app(PhrFhirImporter::class)->importBundle($bundle, $this->patient, $this->owner->id);
        $this->assertNull($labs['Natrium']->refresh()->loinc_code);
        $this->patchJson($this->url("lab-results/{$labs['Natrium']->id}"), ['loinc_code' => null])->assertOk();
        app(PhrFhirImporter::class)->importBundle($bundle, $this->patient, $this->owner->id);
        $this->assertNull($labs['Natrium']->refresh()->loinc_code, 'Cleared twice is still cleared');
        $this->patchJson($this->url("lab-results/{$labs['Natrium']->id}"), ['loinc_code' => '2951-2'])->assertOk()->assertJsonPath('lab_result.loinc_code', '2951-2');

        // PHR's own exports state the code, and read back with it and the source's name.
        PhrLabResult::query()->where('patient_id', $this->patient->id)->update(['review_status' => 'confirmed']);
        $data = app(PhrExportDataService::class)->load($this->patient);
        $codes = [];
        foreach (['fhir', 'ccda'] as $format) {
            $copy = $this->patientOf($this->owner);
            $format === 'fhir'
                ? app(PhrFhirImporter::class)->importBundle(json_decode(app(PhrFhirExporter::class)->bundleJson($data), true, flags: JSON_THROW_ON_ERROR), $copy, $this->owner->id)
                : app(PhrCcdaImporter::class)->importXml(app(PhrCcdaExporter::class)->documentXml($data), $copy, $this->owner->id);
            $codes[$format] = PhrLabResult::query()->where('patient_id', $copy->id)->pluck('loinc_code', 'analyte')->sortKeys()->all();
        }
        $expected = ['Natrium' => '2951-2', 'Potassium' => null, 'TSH' => null];
        $this->assertSame(['fhir' => $expected, 'ccda' => $expected], $codes);
    }

    public function test_a_fhir_limit_is_not_read_as_a_measurement(): void
    {
        $limit = ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [['fullUrl' => 'urn:uuid:crp', 'resource' => [
            'resourceType' => 'Observation', 'id' => 'crp', 'status' => 'final', 'category' => [['coding' => [['code' => 'laboratory']]]],
            'code' => ['text' => 'CRP'], 'effectiveDateTime' => '2026-01-01T08:00:00Z',
            'valueQuantity' => ['value' => 5, 'comparator' => '<', 'unit' => 'mg/L'],
        ]]]];
        app(PhrFhirImporter::class)->importBundle($limit, $this->patient, $this->owner->id);
        $lab = PhrLabResult::query()->where('patient_id', $this->patient->id)->sole();
        $this->assertSame(['<5 mg/L', null], [$lab->value, $lab->value_numeric]);
        $point = $this->trend('crp')['points'][0];
        $this->assertEquals([5, '<'], [$point['value'], $point['comparator']]);

        // It goes out as a limit in its unit, and reads back as the same result.
        $lab->update(['review_status' => 'confirmed']);
        $this->lab(['analyte' => 'Ferritin', 'value' => '<5 (diluted sample)', 'unit' => 'ng/mL']);
        $this->lab(['analyte' => 'Base excess', 'value' => '<-1.2 mmol/L', 'unit' => 'mmol/L']);
        $export = json_decode(app(PhrFhirExporter::class)->bundleJson(app(PhrExportDataService::class)->load($this->patient)), true, flags: JSON_THROW_ON_ERROR);
        $stated = array_column(array_filter(array_column($export['entry'], 'resource'), static fn (array $resource): bool => $resource['resourceType'] === 'Observation'), null, 'id');
        $this->assertEquals(['value' => 5, 'comparator' => '<', 'unit' => 'mg/L'], $stated["phr-lab-{$lab->id}"]['valueQuantity']);
        $this->assertContains('<5 (diluted sample)', array_column($stated, 'valueString'));
        $this->assertContainsEquals(['value' => -1.2, 'comparator' => '<', 'unit' => 'mmol/L'], array_column($stated, 'valueQuantity'));
        $copy = $this->patientOf($this->owner);
        app(PhrFhirImporter::class)->importBundle($export, $copy, $this->owner->id);
        $this->assertSame(['value' => '<5 mg/L', 'unit' => 'mg/L'], PhrLabResult::query()->where(['patient_id' => $copy->id, 'analyte' => 'CRP'])->sole()->only(['value', 'unit']));
        $signed = PhrLabResult::query()->where(['patient_id' => $copy->id, 'analyte' => 'Base excess'])->sole();
        $this->assertSame(['<-1.2 mmol/L', [-1.2, '<']], [$signed->value, LabReading::number($signed)]);
    }

    public function test_an_agent_reads_the_same_trends_over_rest_and_mcp(): void
    {
        $this->configurePassportKeys();
        $this->sodium('138', '2026-01-01', ['range_min' => 135, 'range_max' => 145]);
        $this->sodium('140', '2026-01-02', ['loinc_code' => '2951-2']);
        $this->sodium('Hemolyzed', '2026-01-03');
        $this->sodium('Clotted', '2026-01-04');
        $zinc = $this->lab(['analyte' => 'Zinc', 'value' => '80', 'unit' => 'ug/dL', 'collection_datetime' => '2026-01-01']);
        $browser = [
            'lab_trends.list' => $this->actingAs($this->owner)->getJson($this->url('lab-trends'))->json(),
            'lab_trends.get' => $this->trend('sodium'),
            'lab_panels.get' => $this->panel('bmp'),
        ];
        // The small trends are the page's own; an agent asks for a test's points.
        foreach (['tests', 'unmatched'] as $list) {
            $browser['lab_trends.list'][$list] = array_map(static fn (array $test): array => array_diff_key($test, ['recent' => true, 'previous' => true]), $browser['lab_trends.list'][$list]);
        }
        $client = Client::query()->create([
            'name' => 'Synthetic Lab Client', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
        ]);
        $v1 = "/api/v1/patients/{$this->patient->id}";
        $paths = ['lab_trends.list' => "{$v1}/lab-trends", 'lab_trends.get' => "{$v1}/lab-trends/sodium", 'lab_panels.get' => "{$v1}/lab-panels/bmp"];

        Passport::actingAs($this->owner, [AgentApiScopes::CLINICAL_READ], 'api', $client);
        foreach ($paths as $operation => $path) {
            $response = $this->getJson($path)->assertOk()->assertJsonPath('patient_id', $this->patient->id);
            $this->assertSame($browser[$operation], $response->json('data'), $operation);
            $body = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR);
            $this->assertSame([], (new SchemaValidator)->validateAgainstJsonSchema($body, AgentApiResponseSchemaCatalog::forOperation($operation)), $operation);
        }
        // The newest are kept, and the total still counts the rest.
        $limited = $this->getJson("{$paths['lab_trends.get']}?limit=1")->assertOk()->json('data');
        $this->assertSame([2, ['140']], [$limited['total_points'], array_column($limited['points'], 'source_value')]);
        $this->assertSame([2, ['Clotted']], [$limited['total_not_comparable'], array_column($limited['not_comparable'], 'source_value')]);
        $this->getJson("{$paths['lab_panels.get']}?limit=1")->assertOk()->assertJsonCount(1, 'data.draws')->assertJsonPath('data.total_draws', 4);
        $this->getJson("{$paths['lab_panels.get']}?limit=201")->assertUnprocessable();
        $this->getJson("{$v1}/lab-trends/{$zinc->id}")->assertOk()->assertJsonPath('data.key', null)->assertJsonPath('data.name', 'Zinc');
        $this->getJson("{$v1}/lab-trends/unobtainium")->assertNotFound();
        $stranger = $this->patientOf($this->createUser());
        $this->getJson("/api/v1/patients/{$stranger->id}/lab-trends")->assertNotFound();
        Passport::actingAs($this->owner, [AgentApiScopes::DOCUMENTS_READ], 'api', $client);
        foreach ($paths as $operation => $path) {
            $this->getJson($path)->assertForbidden()->assertJsonPath('operation', $operation);
        }

        Passport::actingAs($this->owner, [AgentApiScopes::MCP_USE, AgentApiScopes::CLINICAL_READ], 'api', $client);
        $session = (string) $this->mcp(null, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'Synthetic', 'version' => '1.0.0']])->headers->get('Mcp-Session-Id');
        foreach (['lab_trends.list' => [], 'lab_trends.get' => ['test' => 'sodium'], 'lab_panels.get' => ['panel' => 'bmp']] as $tool => $arguments) {
            $result = $this->mcp($session, 'tools/call', ['name' => $tool, 'arguments' => ['patient_id' => $this->patient->id, ...$arguments]])->json('result');
            $this->assertFalse($result['isError'] ?? false, json_encode($result) ?: '');
            $this->assertSame($browser[$tool], $result['structuredContent']['data']);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    private function mcp(?string $session, string $method, array $params): TestResponse
    {
        $headers = ['Mcp-Protocol-Version' => '2025-06-18', ...($session === null ? [] : ['Mcp-Session-Id' => $session])];

        return $this->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => $this->nextId++, 'method' => $method, 'params' => $params], $headers)->assertOk();
    }

    /** @param array<string, mixed> $attributes */
    private function lab(array $attributes): PhrLabResult
    {
        return PhrLabResult::query()->forceCreate(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => 'confirmed', ...$attributes])->refresh();
    }

    /** @param array<string, mixed> $attributes */
    private function sodium(string $value, ?string $at, array $attributes = []): PhrLabResult
    {
        return $this->lab(['test_name' => 'BMP', 'analyte' => 'Sodium', 'value' => $value, 'unit' => 'mmol/L', 'collection_datetime' => $at, ...$attributes]);
    }

    /** @return array<string, mixed> */
    private function trend(string $test): array
    {
        return $this->actingAs($this->owner)->getJson($this->url("lab-trends/{$test}"))->assertOk()->json('trend');
    }

    /** @return array<string, mixed> */
    private function panel(string $panel): array
    {
        return $this->actingAs($this->owner)->getJson($this->url("lab-panels/{$panel}"))->assertOk()->json('panel');
    }

    private function arrow(PhrLabResult $lab): ?string
    {
        $rows = $this->actingAs($this->owner)->getJson($this->url("labs/{$lab->id}"))->assertOk()->json('panel.rows');

        return array_column($rows, 'trend', 'id')[$lab->id];
    }

    private function url(string $path): string
    {
        return "/api/phr/patients/{$this->patient->id}/{$path}";
    }

    private function patientOf(User $owner): PhrPatient
    {
        $patient = PhrPatient::query()->create(['owner_user_id' => $owner->id, 'display_name' => 'Labs', 'relationship' => 'self']);
        $this->grant($patient, $owner, PhrPatientUserAccess::LEVEL_OWNER);

        return $patient;
    }

    private function grant(PhrPatient $patient, User $user, string $level): void
    {
        PhrPatientUserAccess::query()->create(['patient_id' => $patient->id, 'user_id' => $user->id, 'access_level' => $level, 'granted_by_user_id' => $patient->owner_user_id]);
    }
}

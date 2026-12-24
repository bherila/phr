<?php

namespace Tests\Unit\Support\PHR\Labs;

use App\Support\PHR\Labs\LabAnalyteCatalog;
use App\Support\PHR\Labs\LabAnalyteMatcher;
use App\Support\PHR\Labs\LabUnits;
use App\Support\PHR\PhrClinicalNote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LabAnalyteMatcherTest extends TestCase
{
    /** @return iterable<string, array{0: string|null, 1: string|null, 2: string|null, 3: string|null, 4: string|null}> */
    public static function results(): iterable
    {
        // LOINC, analyte, panel, unit, the test
        yield 'a code decides alone' => ['2951-2', 'Natrium', null, 'mmol/L', 'sodium'];
        yield 'an unknown code is not overridden by the name' => ['2339-0', 'Glucose', 'BMP', 'mg/dL', null];
        yield 'a code wins over the name' => ['2160-0', 'Sodium', null, null, 'creatinine'];
        yield 'a common name' => [null, 'SODIUM', 'Comprehensive Metabolic Panel', 'mEq/L', 'sodium'];
        yield 'punctuation and case' => [null, 'BUN/Creatinine  Ratio', 'BMP', null, 'bun_creatinine_ratio'];
        yield 'a specimen that is blood' => [null, 'Glucose, Serum', null, 'mg/dL', 'glucose'];
        yield 'a LOINC display name kept without its code' => [null, 'Hemoglobin [Mass/volume] in Blood', null, 'g/dL', 'hemoglobin'];
        yield 'a percentage' => [null, 'Neutrophils', 'CBC', '%', 'neutrophils_pct'];
        yield 'a count of the same name' => [null, 'Neutrophils', 'CBC', 'x10E3/uL', 'neutrophils_abs'];
        yield 'neither, without a unit' => [null, 'Neutrophils', 'CBC', null, null];
        yield 'a name that says which' => [null, 'Neutrophils (Absolute)', 'CBC', null, 'neutrophils_abs'];
        yield 'RDW by its unit' => [null, 'RDW', 'CBC', 'fL', 'rdw_sd'];
        yield 'a unit the test never has' => [null, 'Glucose', 'BMP', 'g/L', null];
        yield 'a longer name' => [null, 'Glucose, 2 hour', null, 'mg/dL', null];
        yield 'a urine panel' => [null, 'Glucose', 'Urinalysis, Complete', 'mg/dL', null];
        yield 'a urine ratio panel' => [null, 'Creatinine', 'Microalbumin/Creatinine Ratio, Random Urine', 'mg/dL', null];
        foreach (['Protein/Creatinine Ratio', 'Protein/Creat Ratio, Ur', 'Prot+CreatU (Random)', 'U/A Complete', 'Electrolytes, Random U', 'Electrolytes, U', 'UPEP', 'Dialysate', 'UDS'] as $panel) {
            yield "a urine or dialysate panel: {$panel}" => [null, 'Creatinine', $panel, 'mg/dL', null];
        }
        foreach (['Glucose, 2 hour', 'Glucose 1hr', 'Glucose, 30 min', 'Two Hour Glucose', 'Glucose 2 h post 75 g', 'Glucose, Fasting and 2 Hour', 'Glucose, Fasting & 2 Hour', 'Glucose, fasting for 12 hours, 1 hr'] as $panel) {
            yield "a time after a dose: {$panel}" => [null, 'Glucose', $panel, 'mg/dL', null];
        }
        yield 'a timed panel with the code' => ['2345-7', 'Glucose', 'Glucose, 2 hour', 'mg/dL', 'glucose'];
        foreach (['Basic Metabolic Panel (8)', 'BMP, 12 hour fasting', 'BMP, fasting 12 hours', 'BMP, fasting for 12 hours', 'BMP, fasting 8-12 hours', 'BMP (10+ hr fast)', 'BMP w/ eGFR mL/min/1.73m2'] as $panel) {
            yield "no time after a dose: {$panel}" => [null, 'Glucose', $panel, 'mg/dL', 'glucose'];
        }
        yield 'the hour of a sedimentation rate' => [null, 'ESR', 'Sed Rate, 1 hour', 'mm/hr', 'esr'];
        foreach (['Glucose Tol Test', '2 Hour Post Prandial', 'Protein Electro'] as $panel) {
            yield "a timed or fractionated test: {$panel}" => [null, 'Glucose', $panel, 'mg/dL', null];
        }
        foreach (['Random Glucose', 'Electrolytes', 'BUN/Creatinine Ratio', 'Dialysis Labs, Monthly', 'Renal Function Panel'] as $panel) {
            yield "a blood panel: {$panel}" => [null, 'Creatinine', $panel, 'mg/dL', 'creatinine'];
        }
        yield 'another fluid' => [null, 'Albumin', 'Body Fluid Panel', 'g/dL', null];
        yield 'ionized calcium' => [null, 'Calcium, Ionized', null, 'mg/dL', null];
        yield 'electrophoresis' => [null, 'Albumin', 'Protein Electrophoresis', 'g/dL', null];
        yield 'nothing' => [null, null, null, null, null];
        yield 'a blank code' => [' ', 'TSH', null, 'uIU/mL', 'tsh'];
    }

    #[DataProvider('results')]
    public function test_a_result_is_recognized_or_left_alone(?string $loinc, ?string $analyte, ?string $panel, ?string $unit, ?string $expected): void
    {
        $match = LabAnalyteMatcher::match($loinc, $analyte, $panel, $unit);
        $this->assertSame($expected, $match['analyte'] ?? null);
        if ($match !== null) {
            $this->assertSame(trim((string) $loinc) === '' ? LabAnalyteMatcher::BY_NAME : LabAnalyteMatcher::BY_LOINC, $match['by']);
        }
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function spellings(): iterable
    {
        yield 'thousands' => ['10*3/ul', ['10*3/uL', '10^3/uL', 'x10E3/uL', 'X10(3)/MCL', 'K/uL', 'K/mcL', 'Thousand/uL', 'thou/mcL', '10*9/L', '10^9/L', 'x10³/µL', 'K/mm3', '10e3/uL', '10*3/mm3', '[10*3]/uL']];
        yield 'millions' => ['10*6/ul', ['10*6/uL', 'M/uL', 'Million/uL', 'x10E6/uL', '10*12/L', '10^12/L']];
        yield 'cells' => ['cells/ul', ['cells/uL', '/uL', 'cells/mcL', '{cells}/uL', 'cells/cumm']];
        yield 'micrograms' => ['ug/dl', ['ug/dL', 'mcg/dL', 'µg/dL', 'μg/dL']];
        yield 'enzyme units' => ['u/l', ['U/L', 'IU/L', '[IU]/L', 'units/L']];
        yield 'an annotated unit' => ['mg/dl', ['mg/dL', 'mg/dL (calc)', 'MG/DL', 'mg / dL']];
        yield 'filtration' => ['ml/min/1.73m2', ['mL/min/1.73 m2', 'mL/min/1.73m2', 'mL/min/1.73', 'mL/min/{1.73_m2}', 'mL/min/1.73 m²', 'mL/min/1.73m*2']];
        yield 'no unit' => ['', ['', ' ', 'ratio', '(calc)', '{ratio}']];
        yield 'rate' => ['mm/hr', ['mm/h', 'mm/hr', 'mm/1h']];
    }

    /** @param list<string> $spellings */
    #[DataProvider('spellings')]
    public function test_spellings_of_a_unit_are_one_unit(string $unit, array $spellings): void
    {
        foreach ($spellings as $spelling) {
            $this->assertSame($unit, LabUnits::fold($spelling), $spelling);
        }
    }

    public function test_values_convert_to_the_tests_unit(): void
    {
        // Published equivalents, not this catalog's own factors multiplied back.
        foreach ([
            ['glucose', 5.5, 'mmol/L', 99.09],
            ['creatinine', 88.4, 'umol/L', 1.0],
            ['cholesterol', 5.17, 'mmol/L', 199.9],
            ['hba1c', 53.0, 'mmol/mol', 7.0],
            ['hemoglobin', 140.0, 'g/L', 14.0],
            ['hematocrit', 0.42, 'L/L', 42.0],
            ['wbc', 6500.0, 'cells/uL', 6.5],
            ['bilirubin_total', 17.1, 'umol/L', 0.9998],
            ['calcium', 2.5, 'mmol/L', 10.02],
            ['vitamin_d', 75.0, 'nmol/L', 30.05],
            ['crp', 0.5, 'mg/dL', 5.0],
        ] as [$analyte, $value, $unit, $expected]) {
            $this->assertEqualsWithDelta($expected, LabAnalyteCatalog::convert($analyte, $value, $unit), 0.0001 + abs($expected) * 0.0005, "{$analyte} {$unit}");
        }
        $this->assertSame(LabAnalyteCatalog::convertExactly('creatinine', 88.4, 'umol/L'), 1.0, 'The published pair is one value');
        $this->assertSame(141.123456, LabAnalyteCatalog::convert('sodium', 141.123456, 'mEq/L'), 'Its own unit is not rounded');
        $this->assertNull(LabAnalyteCatalog::convert('glucose', 5.5, null));
        $this->assertNull(LabAnalyteCatalog::convert('glucose', 5.5, 'g/L'));
        $this->assertSame(0.0, LabAnalyteCatalog::convert('basophils_abs', 0.0, 'cells/uL'));
    }

    public function test_the_catalog_is_consistent(): void
    {
        $codes = [];
        foreach (LabAnalyteCatalog::ANALYTES as $key => $entry) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]{0,63}$/', $key);
            $this->assertSame(1.0, $entry['units'][LabUnits::fold($entry['unit'])] ?? null, "{$key}'s own unit is its scale");
            foreach (array_keys($entry['units']) as $unit) {
                $this->assertSame($unit, LabUnits::fold($unit), "{$key} lists units as they fold");
            }
            foreach ($entry['loinc'] as $code) {
                $this->assertSame($code, PhrClinicalNote::loinc($code));
                $this->assertArrayHasKey($code, LabAnalyteCatalog::LOINC_NAMES);
                $codes[] = $code;
            }
            // Each name reaches its test when the result has the test's unit.
            foreach ($entry['aliases'] as $alias) {
                $match = LabAnalyteMatcher::match(null, $alias, null, $entry['unit']);
                $this->assertSame($key, $match['analyte'] ?? null, $alias);
            }
        }
        $this->assertSame($codes, array_unique($codes), 'No code names two tests');
        $this->assertSame([], array_diff(array_keys(LabAnalyteCatalog::LOINC_NAMES), $codes));
        foreach (LabAnalyteCatalog::PANELS as $panel) {
            $this->assertSame([], array_diff($panel['analytes'], array_keys(LabAnalyteCatalog::ANALYTES)));
        }
        $this->assertSame(['bmp', 'cmp'], LabAnalyteCatalog::panelsOf('sodium'));
        $this->assertSame([], LabAnalyteCatalog::panelsOf('tsh'));
    }

    public function test_a_panel_is_known_by_its_names(): void
    {
        foreach ([
            'CBC' => 'cbc', 'CBC (includes Diff/PLT)' => 'cbc', 'Complete Blood Count w/ Auto Diff' => 'cbc', 'CBC With Differential/Platelet' => 'cbc',
            'Basic Metabolic Panel (8)' => 'bmp', 'BMP' => 'bmp', 'Comp. Metabolic Panel (14)' => 'cmp', 'COMPREHENSIVE METABOLIC PANEL' => 'cmp',
            'Lipid Panel' => 'lipid', 'Lipid Profile, Fasting' => 'lipid',
            'CBC and Comprehensive Metabolic Panel' => null, 'Urinalysis' => null, 'Hepatic Function Panel' => null, '' => null,
        ] as $name => $panel) {
            $this->assertSame($panel, LabAnalyteCatalog::panelNamed($name), $name);
        }
    }
}

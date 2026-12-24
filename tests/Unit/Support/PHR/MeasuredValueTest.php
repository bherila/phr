<?php

namespace Tests\Unit\Support\PHR;

use App\Support\PHR\MeasuredValue;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The same cases as `valueWithoutUnit()` in resources/js/lib/measureUnits.test.ts. */
final class MeasuredValueTest extends TestCase
{
    #[TestWith(['140 mmol/L', 'mmol/L', '140'])]
    #[TestWith(['<5mg/L', 'MG/L', '<5'])]
    #[TestWith(['120/80 mmHg', 'mmHg', '120/80'])]
    #[TestWith(['5 µg/dL', 'µg/dL', '5'])]
    #[TestWith(['42 %', '%', '42'])]
    #[TestWith(['2.31', '1', '2.31'])]
    #[TestWith(['2.31 1', '1', '2.31'])]
    #[TestWith(['Trace mg/dL', 'mg/dL', 'Trace mg/dL'])]
    #[TestWith(['Negative', null, 'Negative'])]
    #[TestWith(['140 mmol/L', 'mg/dL', '140 mmol/L'])]
    #[TestWith([null, 'mg/dL', null])]
    public function test_a_value_is_read_without_the_unit_written_in_it(?string $value, ?string $unit, ?string $expected): void
    {
        $this->assertSame($expected, MeasuredValue::withoutUnit($value, $unit));
    }
}

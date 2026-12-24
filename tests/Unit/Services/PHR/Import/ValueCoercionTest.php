<?php

namespace Tests\Unit\Services\PHR\Import;

use App\Services\PHR\Import\ValueCoercion;
use PHPUnit\Framework\TestCase;

final class ValueCoercionTest extends TestCase
{
    public function test_a_comma_is_dropped_only_where_it_groups_thousands(): void
    {
        foreach (['5.4' => '5.4', '1,234' => '1234', '1,234,567.8' => '1234567.8', '1,50,000' => '150000', '-1,200' => '-1200', '5,4' => null, '0,900' => null, '12,34' => null, '1.234,5' => null, '<5' => null, ' ' => null] as $written => $number) {
            $this->assertSame($number, ValueCoercion::numeric($written), "\"{$written}\"");
        }
        $this->assertSame('5.4', ValueCoercion::numeric(5.4));
    }
}

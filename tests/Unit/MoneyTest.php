<?php

namespace Tests\Unit;

use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_exact_decimal_arithmetic_avoids_float_drift(): void
    {
        $this->assertSame('0.3000', Money::add('0.1', '0.2'));
        $this->assertSame('13000.00', Money::percent('100000', '13'));
        $this->assertSame('1500.00', Money::percent('100000', '1.5'));
        $this->assertSame('13550.00', Money::toBaseNpr('100.00', '135.50'));
    }

    public function test_half_up_rounding(): void
    {
        $this->assertSame('10.01', Money::round('10.005', 2));
        $this->assertSame('10.00', Money::round('10.004', 2));
        $this->assertSame('-10.01', Money::round('-10.005', 2));
    }

    public function test_rejects_invalid_numbers_and_zero_division(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::normalize('12.34abc');
    }

    public function test_rejects_division_by_zero(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::div('100', '0');
    }
}

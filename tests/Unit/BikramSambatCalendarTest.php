<?php

namespace Tests\Unit;

use App\Support\BikramSambatCalendar;
use PHPUnit\Framework\TestCase;

class BikramSambatCalendarTest extends TestCase
{
    public function test_verified_ad_to_bs_conversions(): void
    {
        $nov30 = BikramSambatCalendar::adToBs('2026-11-30');
        $this->assertSame('2083-08-15', $nov30['formatted']);
        $this->assertSame('2083-08', $nov30['vat_period']);
        $this->assertSame('Mangsir', $nov30['month_name']);

        $newYear2082 = BikramSambatCalendar::adToBs('2025-04-14');
        $this->assertSame('2082-01-01', $newYear2082['formatted']);

        $newYear2083 = BikramSambatCalendar::adToBs('2026-04-14');
        $this->assertSame('2083-01-01', $newYear2083['formatted']);

        $newYear2084 = BikramSambatCalendar::adToBs('2027-04-14');
        $this->assertSame('2084-01-01', $newYear2084['formatted']);
    }

    public function test_round_trip_bs_to_ad_conversion(): void
    {
        $this->assertSame('2026-11-30', BikramSambatCalendar::bsToAd(2083, 8, 15));
        $this->assertSame('2025-04-14', BikramSambatCalendar::bsToAd(2082, 1, 1));
        $this->assertSame('2024-04-13', BikramSambatCalendar::bsToAd(2081, 1, 1));
        $this->assertSame('2023-04-14', BikramSambatCalendar::bsToAd(2080, 1, 1));
    }

    public function test_generates_twelve_nepal_fiscal_year_periods(): void
    {
        $periods = BikramSambatCalendar::generateFiscalYearPeriods(2083);

        $this->assertCount(12, $periods);
        $this->assertSame('2083-04', $periods[0]['period_code']);
        $this->assertSame('Shrawan', $periods[0]['month_name']);
        $this->assertSame('2084-03', $periods[11]['period_code']);
        $this->assertSame('Ashadh', $periods[11]['month_name']);
    }
}

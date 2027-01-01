<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollTaxSlab;
use App\Support\BikramSambatCalendar;
use App\Support\NepalPayrollRules;
use Illuminate\Support\Facades\DB;

class FiscalYearService
{
    /** The calendar covers all months of the fiscal years that start in these BS years. */
    public const FIRST_START_YEAR = 2075;

    public const LAST_START_YEAR = 2089;

    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * BS year in which today's fiscal year started. The day begins earlier in Nepal than on the server.
     */
    public static function currentStartYear(): int
    {
        $today = BikramSambatCalendar::adToBs(now('Asia/Kathmandu')->toDateString());

        return BikramSambatCalendar::fiscalStartYearFromBs($today['year'], $today['month']);
    }

    public function createFiscalYear(int $startBsYear, bool $activate = false): FiscalYear
    {
        return DB::transaction(function () use ($startBsYear, $activate) {
            $periods = BikramSambatCalendar::generateFiscalYearPeriods($startBsYear);
            $first = $periods[0];
            $last = $periods[count($periods) - 1];
            $code = BikramSambatCalendar::fiscalYearCodeFromBs($startBsYear, 4);

            if ($activate) {
                FiscalYear::query()->update(['is_active' => false]);
            }

            $fiscalYear = FiscalYear::create([
                'code' => $code,
                'name' => "FY {$code} BS",
                'start_bs_year' => $startBsYear,
                'start_date' => $first['start_date'],
                'end_date' => $last['end_date'],
                'start_bs_date' => sprintf('%04d-%02d-%02d', $first['bs_year'], $first['bs_month'], 1),
                'end_bs_date' => sprintf(
                    '%04d-%02d-%02d',
                    $last['bs_year'],
                    $last['bs_month'],
                    BikramSambatCalendar::daysInMonth($last['bs_year'], $last['bs_month'])
                ),
                'is_active' => $activate,
                'is_closed' => false,
            ]);

            foreach ($periods as $period) {
                FiscalPeriod::create([
                    'fiscal_year_id' => $fiscalYear->id,
                    ...$period,
                ]);
            }

            $this->createPayrollRules($fiscalYear);

            if ($activate) {
                CompanySetting::query()->update(['active_fiscal_year_id' => $fiscalYear->id]);
            }

            $this->auditLogger->log('fiscal_year.created', $fiscalYear, null, $fiscalYear->toArray());

            return $fiscalYear->load('periods');
        });
    }

    public function activate(FiscalYear $fiscalYear): FiscalYear
    {
        return DB::transaction(function () use ($fiscalYear) {
            FiscalYear::query()->update(['is_active' => false]);
            $fiscalYear->update(['is_active' => true]);
            CompanySetting::query()->update(['active_fiscal_year_id' => $fiscalYear->id]);

            $this->auditLogger->log('fiscal_year.activated', $fiscalYear, null, ['is_active' => true]);

            return $fiscalYear->fresh('periods');
        });
    }

    /**
     * A year whose rules are not known gets none, and payroll for it stops with a clear message.
     */
    private function createPayrollRules(FiscalYear $fiscalYear): void
    {
        $owner = [
            'fiscal_year_id' => $fiscalYear->id,
            'effective_from' => $fiscalYear->start_date->toDateString(),
            'effective_to' => $fiscalYear->end_date->toDateString(),
            'is_active' => true,
        ];

        foreach (NepalPayrollRules::slabs($fiscalYear->start_bs_year) as $slab) {
            PayrollTaxSlab::create([...$slab, ...$owner]);
        }

        $rates = NepalPayrollRules::statutoryRates($fiscalYear->start_bs_year);

        if ($rates !== null) {
            PayrollStatutoryConfig::create([...$rates, ...$owner, 'code' => "NEPAL-{$fiscalYear->code}"]);
        }
    }
}

<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Support\BikramSambatCalendar;
use Illuminate\Support\Facades\DB;

class FiscalYearService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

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
}

<?php

namespace App\Support;

/**
 * Income Tax Act 2058 limits and rates, by the BS year in which the fiscal year starts.
 *
 * The Finance Act 2083 changed several of them from FY 2083/84 (1 Shrawan 2083), so a return
 * for an earlier year must keep using the earlier value.
 */
final class IncomeTaxRules
{
    private const FINANCE_ACT_2083_START_YEAR = 2083;

    /**
     * Upper limit of the retirement fund deduction; one third of income applies when lower.
     */
    public const RETIREMENT_DEDUCTION_CAP_NPR = '500000.00';

    public const LIFE_INSURANCE_DEDUCTION_CAP_NPR = '40000.00';

    /**
     * Sec 12(2): fixed donation limit; 5% of adjusted taxable income applies when lower.
     */
    public static function donationCap(int $fiscalStartBsYear): string
    {
        return $fiscalStartBsYear >= self::FINANCE_ACT_2083_START_YEAR ? '300000.00' : '100000.00';
    }

    /**
     * Sec 21(2): largest single cash payment that stays deductible.
     */
    public static function cashPaymentLimit(int $fiscalStartBsYear): string
    {
        return $fiscalStartBsYear >= self::FINANCE_ACT_2083_START_YEAR ? '25000.00' : '50000.00';
    }

    public static function cashPaymentLimitOn(string $adDate): string
    {
        $bs = BikramSambatCalendar::adToBs($adDate);

        return self::cashPaymentLimit(BikramSambatCalendar::fiscalStartYearFromBs($bs['year'], $bs['month']));
    }

    /**
     * Sec 11: share of IT service export income that is exempt. It was 75% for FY 2082/83 only.
     * Other exports do not get it, so a company has to claim it in its D-03.
     */
    public static function itExportConcessionPercent(int $fiscalStartBsYear): string
    {
        return $fiscalStartBsYear === 2082 ? '75.0000' : '50.0000';
    }
}

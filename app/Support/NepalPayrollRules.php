<?php

namespace App\Support;

/**
 * Salary tax slabs and statutory payroll rates by the BS year in which the fiscal year starts. Each
 * budget can change them, so a year that is not listed has none: payroll then stops instead of
 * using the rates of another year.
 */
final class NepalPayrollRules
{
    private const SLABS = [
        2082 => [
            [
                'slab_order' => 1,
                'slab_name' => 'Slab 1 — Social Security Tax (Up to NPR 5,00,000)',
                'min_amount' => '0.0000',
                'max_amount' => '500000.0000',
                'rate_percent' => '1.0000',
                'is_sst_slab' => true,
            ],
            [
                'slab_order' => 2,
                'slab_name' => 'Slab 2 — Next NPR 2,00,000 (5,00,001 – 7,00,000)',
                'min_amount' => '500000.0000',
                'max_amount' => '700000.0000',
                'rate_percent' => '10.0000',
                'is_sst_slab' => false,
            ],
            [
                'slab_order' => 3,
                'slab_name' => 'Slab 3 — Next NPR 3,00,000 (7,00,001 – 10,00,000)',
                'min_amount' => '700000.0000',
                'max_amount' => '1000000.0000',
                'rate_percent' => '20.0000',
                'is_sst_slab' => false,
            ],
            [
                'slab_order' => 4,
                'slab_name' => 'Slab 4 — Next NPR 10,00,000 (10,00,001 – 20,00,000)',
                'min_amount' => '1000000.0000',
                'max_amount' => '2000000.0000',
                'rate_percent' => '30.0000',
                'is_sst_slab' => false,
            ],
            [
                'slab_order' => 5,
                'slab_name' => 'Slab 5 — Next NPR 30,00,000 (20,00,001 – 50,00,000)',
                'min_amount' => '2000000.0000',
                'max_amount' => '5000000.0000',
                'rate_percent' => '36.0000',
                'is_sst_slab' => false,
            ],
            [
                'slab_order' => 6,
                'slab_name' => 'Slab 6 — Above NPR 50,00,000',
                'min_amount' => '5000000.0000',
                'max_amount' => null,
                'rate_percent' => '39.0000',
                'is_sst_slab' => false,
            ],
        ],
        2083 => [
            [
                'slab_order' => 1,
                'slab_name' => 'Slab 1 — Social Security Tax (Up to NPR 10,00,000)',
                'min_amount' => '0.0000',
                'max_amount' => '1000000.0000',
                'rate_percent' => '1.0000',
                'is_sst_slab' => true,
            ],
            [
                'slab_order' => 2,
                'slab_name' => 'Slab 2 — Next NPR 5,00,000 (10,00,001 – 15,00,000)',
                'min_amount' => '1000000.0000',
                'max_amount' => '1500000.0000',
                'rate_percent' => '10.0000',
                'is_sst_slab' => false,
            ],
            [
                'slab_order' => 3,
                'slab_name' => 'Slab 3 — Next NPR 10,00,000 (15,00,001 – 25,00,000)',
                'min_amount' => '1500000.0000',
                'max_amount' => '2500000.0000',
                'rate_percent' => '20.0000',
                'is_sst_slab' => false,
            ],
            [
                'slab_order' => 4,
                'slab_name' => 'Slab 4 — Next NPR 15,00,000 (25,00,001 – 40,00,000)',
                'min_amount' => '2500000.0000',
                'max_amount' => '4000000.0000',
                'rate_percent' => '27.0000',
                'is_sst_slab' => false,
            ],
            [
                'slab_order' => 5,
                'slab_name' => 'Slab 5 — Above NPR 40,00,000',
                'min_amount' => '4000000.0000',
                'max_amount' => null,
                'rate_percent' => '29.0000',
                'is_sst_slab' => false,
            ],
        ],
    ];

    private const STATUTORY_RATES = [
        'ssf_employee_rate' => '11.0000',
        'ssf_employer_rate' => '20.0000',
        'pf_employee_rate' => '10.0000',
        'pf_employer_rate' => '10.0000',
        'gratuity_rate' => '8.3300',
        'festival_allowance_months' => '1.0000',
        'overtime_multiplier' => '1.5000',
        'female_tax_rebate_percent' => '10.0000',
        'part_time_hours_threshold_weekly' => '35.00',
        'min_monthly_basic_npr' => '12170.0000',
        'min_monthly_allowance_npr' => '7380.0000',
        'min_hourly_part_time_npr' => '107.0000',
    ];

    private const STATUTORY = [
        2082 => self::STATUTORY_RATES,
        2083 => self::STATUTORY_RATES,
    ];

    /**
     * @return list<array{slab_order: int, slab_name: string, min_amount: string, max_amount: ?string, rate_percent: string, is_sst_slab: bool}>
     */
    public static function slabs(int $startBsYear): array
    {
        return self::SLABS[$startBsYear] ?? [];
    }

    /**
     * @return array<string, string>|null
     */
    public static function statutoryRates(int $startBsYear): ?array
    {
        return self::STATUTORY[$startBsYear] ?? null;
    }
}

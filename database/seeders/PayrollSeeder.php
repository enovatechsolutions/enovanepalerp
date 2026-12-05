<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollTaxSlab;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class PayrollSeeder extends Seeder
{
    public function run(): void
    {
        $assetHeader = Account::where('code', '1000')->first();
        $liabHeader = Account::where('code', '2000')->first();
        $expHeader = Account::where('code', '5000')->first();

        $accounts = [
            [
                'code' => '1250',
                'name' => 'Advance Income Tax Receivable (Sec 94 Installments)',
                'type' => 'asset',
                'sub_type' => 'tax_receivable',
                'normal_balance' => 'debit',
                'parent_id' => $assetHeader?->id,
                'is_system' => true,
                'is_control_account' => false,
            ],
            [
                'code' => '2310',
                'name' => 'Employee Tax Deduction Payable (Salary TDS / SST)',
                'type' => 'liability',
                'sub_type' => 'tax_payable',
                'normal_balance' => 'credit',
                'parent_id' => $liabHeader?->id,
                'is_system' => true,
                'is_control_account' => true,
            ],
            [
                'code' => '2320',
                'name' => 'SSF Payable (Employee & Employer Contributions)',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'parent_id' => $liabHeader?->id,
                'is_system' => true,
                'is_control_account' => true,
            ],
            [
                'code' => '2330',
                'name' => 'Festival Allowance & Gratuity Payable',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'parent_id' => $liabHeader?->id,
                'is_system' => true,
                'is_control_account' => true,
            ],
            [
                'code' => '5105',
                'name' => 'Employer SSF, Gratuity & Statutory Benefits Expense',
                'type' => 'expense',
                'sub_type' => 'operating_expense',
                'normal_balance' => 'debit',
                'parent_id' => $expHeader?->id,
                'is_system' => true,
                'is_control_account' => false,
            ],
        ];

        foreach ($accounts as $acc) {
            Account::updateOrCreate(['code' => $acc['code']], $acc);
        }

        $permissions = [
            ['slug' => 'employees.view', 'name' => 'View Employees & Contracts', 'module' => 'payroll'],
            ['slug' => 'employees.manage', 'name' => 'Manage Employees & Contracts', 'module' => 'payroll'],
            ['slug' => 'attendance.view', 'name' => 'View Attendance & Timesheets', 'module' => 'payroll'],
            ['slug' => 'attendance.manage', 'name' => 'Log & Approve Attendance', 'module' => 'payroll'],
            ['slug' => 'payroll.view', 'name' => 'View Payroll Runs & Settlements', 'module' => 'payroll'],
            ['slug' => 'payroll.manage', 'name' => 'Generate Draft Payroll & Settlements', 'module' => 'payroll'],
            ['slug' => 'payroll.approve', 'name' => 'Approve Payroll & Post Accounting', 'module' => 'payroll'],
            ['slug' => 'payroll.pay', 'name' => 'Disburse Salary & Statutory Deposits', 'module' => 'payroll'],
        ];

        foreach ($permissions as $perm) {
            Permission::updateOrCreate(['slug' => $perm['slug']], $perm);
        }

        $permIds = Permission::whereIn('slug', array_column($permissions, 'slug'))->pluck('id', 'slug');

        if ($admin = Role::where('slug', 'admin')->first()) {
            $admin->permissions()->syncWithoutDetaching($permIds->values()->all());
        }
        if ($accountant = Role::where('slug', 'accountant')->first()) {
            $accountant->permissions()->syncWithoutDetaching($permIds->values()->all());
        }
        if ($salesOps = Role::where('slug', 'sales_ops')->first()) {
            $salesOps->permissions()->syncWithoutDetaching(
                $permIds->only(['employees.view', 'attendance.view', 'attendance.manage'])->values()->all()
            );
        }
        if ($viewer = Role::where('slug', 'viewer')->first()) {
            $viewer->permissions()->syncWithoutDetaching(
                $permIds->only(['employees.view', 'attendance.view', 'payroll.view'])->values()->all()
            );
        }

        $fiscalYears = FiscalYear::whereIn('code', ['2082/83', '2083/84'])->get();
        foreach ($fiscalYears as $fy) {
            $slabs = $fy->code === '2082/83'
                ? [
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
                ]
                : [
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
                ];

            foreach ($slabs as $slab) {
                PayrollTaxSlab::updateOrCreate(
                    ['fiscal_year_id' => $fy->id, 'slab_order' => $slab['slab_order']],
                    [
                        ...$slab,
                        'effective_from' => $fy->start_date->toDateString(),
                        'effective_to' => $fy->end_date->toDateString(),
                        'is_active' => true,
                    ]
                );
            }

            PayrollStatutoryConfig::updateOrCreate(
                ['fiscal_year_id' => $fy->id, 'code' => "NEPAL-{$fy->code}"],
                [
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
                    'effective_from' => $fy->start_date->toDateString(),
                    'effective_to' => $fy->end_date->toDateString(),
                    'is_active' => true,
                ]
            );
        }
    }
}

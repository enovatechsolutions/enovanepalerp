<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class TaxAndAssetComplianceSeeder extends Seeder
{
    public function run(): void
    {
        $assetHeader = Account::where('code', '1000')->first();
        $liabHeader = Account::where('code', '2000')->first();
        $expHeader = Account::where('code', '5000')->first();

        $accounts = [
            [
                'code' => '1520',
                'name' => 'Buildings & Permanent Structures (Pool A)',
                'type' => 'asset',
                'sub_type' => 'fixed_asset',
                'normal_balance' => 'debit',
                'parent_id' => $assetHeader?->id,
                'is_system' => false,
                'is_control_account' => false,
            ],
            [
                'code' => '1530',
                'name' => 'Office Furniture, Fixtures & Equipment (Pool B)',
                'type' => 'asset',
                'sub_type' => 'fixed_asset',
                'normal_balance' => 'debit',
                'parent_id' => $assetHeader?->id,
                'is_system' => false,
                'is_control_account' => false,
            ],
            [
                'code' => '1540',
                'name' => 'Plant, Machinery & General Equipment (Pool D)',
                'type' => 'asset',
                'sub_type' => 'fixed_asset',
                'normal_balance' => 'debit',
                'parent_id' => $assetHeader?->id,
                'is_system' => false,
                'is_control_account' => false,
            ],
            [
                'code' => '1550',
                'name' => 'Intangible Assets & Software Licenses (Pool E)',
                'type' => 'asset',
                'sub_type' => 'fixed_asset',
                'normal_balance' => 'debit',
                'parent_id' => $assetHeader?->id,
                'is_system' => false,
                'is_control_account' => false,
            ],
            [
                'code' => '1590',
                'name' => 'Accumulated Depreciation — Fixed Assets',
                'type' => 'asset',
                'sub_type' => 'accumulated_depreciation',
                'normal_balance' => 'credit',
                'parent_id' => $assetHeader?->id,
                'is_system' => true,
                'is_control_account' => true,
            ],
            [
                'code' => '2410',
                'name' => 'Provision for Income Tax Payable (D-03)',
                'type' => 'liability',
                'sub_type' => 'tax_payable',
                'normal_balance' => 'credit',
                'parent_id' => $liabHeader?->id,
                'is_system' => true,
                'is_control_account' => true,
            ],
            [
                'code' => '5200',
                'name' => 'Depreciation & Amortization Expense (Accounting)',
                'type' => 'expense',
                'sub_type' => 'operating_expense',
                'normal_balance' => 'debit',
                'parent_id' => $expHeader?->id,
                'is_system' => true,
                'is_control_account' => false,
            ],
            [
                'code' => '5210',
                'name' => 'Repairs & Maintenance — Depreciable Assets (Sec 16)',
                'type' => 'expense',
                'sub_type' => 'operating_expense',
                'normal_balance' => 'debit',
                'parent_id' => $expHeader?->id,
                'is_system' => false,
                'is_control_account' => false,
            ],
            [
                'code' => '5220',
                'name' => 'Gain / Loss on Disposal of Fixed Assets',
                'type' => 'expense',
                'sub_type' => 'operating_expense',
                'normal_balance' => 'debit',
                'parent_id' => $expHeader?->id,
                'is_system' => true,
                'is_control_account' => false,
            ],
            [
                'code' => '5230',
                'name' => 'Donations & CSR Contributions (Sec 12)',
                'type' => 'expense',
                'sub_type' => 'operating_expense',
                'normal_balance' => 'debit',
                'parent_id' => $expHeader?->id,
                'is_system' => false,
                'is_control_account' => false,
            ],
            [
                'code' => '5240',
                'name' => 'Pollution Control & R&D Expense (Sec 17/18)',
                'type' => 'expense',
                'sub_type' => 'operating_expense',
                'normal_balance' => 'debit',
                'parent_id' => $expHeader?->id,
                'is_system' => false,
                'is_control_account' => false,
            ],
            [
                'code' => '5250',
                'name' => 'Bank Charges & Transfer Fees',
                'type' => 'expense',
                'sub_type' => 'operating_expense',
                'normal_balance' => 'debit',
                'parent_id' => $expHeader?->id,
                'is_system' => false,
                'is_control_account' => false,
            ],
            [
                'code' => '5300',
                'name' => 'Income Tax Expense (Current Tax Provision)',
                'type' => 'expense',
                'sub_type' => 'tax_expense',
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
            ['slug' => 'reconciliation.view', 'name' => 'View Bank Statements & Reconciliations', 'module' => 'treasury'],
            ['slug' => 'reconciliation.manage', 'name' => 'Import & Reconcile Bank Statements', 'module' => 'treasury'],
            ['slug' => 'assets.view', 'name' => 'View Fixed Assets & Depreciation Schedules', 'module' => 'assets'],
            ['slug' => 'assets.manage', 'name' => 'Manage Fixed Assets & Post Depreciation', 'module' => 'assets'],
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
                $permIds->only(['reconciliation.view', 'assets.view'])->values()->all()
            );
        }
        if ($viewer = Role::where('slug', 'viewer')->first()) {
            $viewer->permissions()->syncWithoutDetaching(
                $permIds->only(['reconciliation.view', 'assets.view'])->values()->all()
            );
        }
    }
}

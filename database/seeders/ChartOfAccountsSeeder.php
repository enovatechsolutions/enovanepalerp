<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CompanySetting;
use App\Models\Item;
use App\Models\TaxRate;
use Illuminate\Database\Seeder;

class ChartOfAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            // ASSETS (1xxx)
            ['code' => '1000', 'name' => 'Assets', 'type' => 'asset', 'sub_type' => 'header', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1010', 'name' => 'Petty Cash (NPR)', 'type' => 'asset', 'sub_type' => 'cash', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true],
            ['code' => '1020', 'name' => 'Nabil Bank — NPR Current', 'type' => 'asset', 'sub_type' => 'bank', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true],
            ['code' => '1025', 'name' => 'Nabil Bank — USD Export Account', 'type' => 'asset', 'sub_type' => 'bank', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true],
            ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'asset', 'sub_type' => 'accounts_receivable', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true, 'is_control_account' => true],
            ['code' => '1200', 'name' => 'Input VAT Receivable (Claimable)', 'type' => 'asset', 'sub_type' => 'tax_receivable', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true, 'is_control_account' => true],
            ['code' => '1210', 'name' => 'TDS Receivable (Advance Income Tax)', 'type' => 'asset', 'sub_type' => 'tax_receivable', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true, 'is_control_account' => true],
            ['code' => '1500', 'name' => 'Computer & IT Equipment', 'type' => 'asset', 'sub_type' => 'fixed_asset', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => false],
            ['code' => '1510', 'name' => 'Office Vehicles', 'type' => 'asset', 'sub_type' => 'fixed_asset', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => false],

            // LIABILITIES (2xxx)
            ['code' => '2000', 'name' => 'Liabilities', 'type' => 'liability', 'sub_type' => 'header', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '2100', 'name' => 'Accounts Payable', 'type' => 'liability', 'sub_type' => 'accounts_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
            ['code' => '2200', 'name' => 'Output VAT Payable', 'type' => 'liability', 'sub_type' => 'tax_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
            ['code' => '2210', 'name' => 'Reverse Charge VAT Payable', 'type' => 'liability', 'sub_type' => 'tax_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
            ['code' => '2220', 'name' => 'TDS Payable (Withholding Tax)', 'type' => 'liability', 'sub_type' => 'tax_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
            ['code' => '2300', 'name' => 'Accrued Salaries & Benefits', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => false],

            // EQUITY (3xxx)
            ['code' => '3000', 'name' => 'Equity', 'type' => 'equity', 'sub_type' => 'header', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '3010', 'name' => 'Share Capital', 'type' => 'equity', 'sub_type' => 'equity', 'normal_balance' => 'credit', 'parent_code' => '3000', 'is_system' => true],
            ['code' => '3100', 'name' => 'Retained Earnings', 'type' => 'equity', 'sub_type' => 'equity', 'normal_balance' => 'credit', 'parent_code' => '3000', 'is_system' => true, 'is_control_account' => true],

            // REVENUE (4xxx)
            ['code' => '4000', 'name' => 'Revenue', 'type' => 'revenue', 'sub_type' => 'header', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '4010', 'name' => 'Software Development & SaaS Revenue (Domestic)', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'normal_balance' => 'credit', 'parent_code' => '4000', 'is_system' => true],
            ['code' => '4020', 'name' => 'IT & Software Export Revenue (Zero-Rated)', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'normal_balance' => 'credit', 'parent_code' => '4000', 'is_system' => true],
            ['code' => '4030', 'name' => 'IT Consulting & Support Revenue', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'normal_balance' => 'credit', 'parent_code' => '4000', 'is_system' => false],
            ['code' => '4040', 'name' => 'Hardware & License Resale Revenue', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'normal_balance' => 'credit', 'parent_code' => '4000', 'is_system' => false],

            // EXPENSES (5xxx)
            ['code' => '5000', 'name' => 'Expenses', 'type' => 'expense', 'sub_type' => 'header', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '5010', 'name' => 'Cloud & Hosting Infrastructure (AWS/GCP/SaaS)', 'type' => 'expense', 'sub_type' => 'cost_of_sales', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => true],
            ['code' => '5020', 'name' => 'Subcontractor & Freelancer Technical Services', 'type' => 'expense', 'sub_type' => 'cost_of_sales', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
            ['code' => '5100', 'name' => 'Salaries & Engineering Payroll', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
            ['code' => '5110', 'name' => 'Office Rent & Utilities', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
            ['code' => '5120', 'name' => 'Software Subscriptions & Licenses', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
            ['code' => '5130', 'name' => 'Professional & Audit Fees', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
            ['code' => '5140', 'name' => 'Entertainment & Staff Hospitality (Non-Claimable VAT)', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
            ['code' => '5150', 'name' => 'Fuel & Vehicle Running Expenses', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
            ['code' => '5900', 'name' => 'Foreign Exchange Gain / Loss', 'type' => 'expense', 'sub_type' => 'fx_gain_loss', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => true, 'is_control_account' => true],
        ];

        $codeToId = [];
        foreach ($accounts as $data) {
            $parentCode = $data['parent_code'] ?? null;
            unset($data['parent_code']);
            $data['parent_id'] = $parentCode ? ($codeToId[$parentCode] ?? null) : null;
            $account = Account::updateOrCreate(['code' => $data['code']], $data);
            $codeToId[$account->code] = $account->id;
        }

        if ($settings = CompanySetting::current()) {
            $settings->update([
                'ar_account_id' => $codeToId['1100'],
                'ap_account_id' => $codeToId['2100'],
                'output_vat_account_id' => $codeToId['2200'],
                'input_vat_account_id' => $codeToId['1200'],
                'reverse_charge_vat_account_id' => $codeToId['2210'],
                'tds_payable_account_id' => $codeToId['2220'],
                'tds_receivable_account_id' => $codeToId['1210'],
                'fx_gain_loss_account_id' => $codeToId['5900'],
                'retained_earnings_account_id' => $codeToId['3100'],
            ]);
        }

        BankAccount::firstOrCreate(
            ['account_name' => 'Petty Cash (Office)'],
            [
                'bank_name' => 'Cash in Hand',
                'currency_code' => 'NPR',
                'coa_account_id' => $codeToId['1010'],
                'is_cash' => true,
                'opening_balance' => '0.0000',
                'is_active' => true,
            ]
        );

        BankAccount::firstOrCreate(
            ['account_name' => 'Nabil Bank — NPR Operating'],
            [
                'bank_name' => 'Nabil Bank Ltd.',
                'account_number' => '00101017500123',
                'branch' => 'Kupondole, Lalitpur',
                'swift_code' => 'NARBNPKA',
                'currency_code' => 'NPR',
                'coa_account_id' => $codeToId['1020'],
                'is_cash' => false,
                'opening_balance' => '0.0000',
                'is_active' => true,
            ]
        );

        BankAccount::firstOrCreate(
            ['account_name' => 'Nabil Bank — USD Export'],
            [
                'bank_name' => 'Nabil Bank Ltd.',
                'account_number' => '00101017500999',
                'branch' => 'Kupondole, Lalitpur',
                'swift_code' => 'NARBNPKA',
                'currency_code' => 'USD',
                'coa_account_id' => $codeToId['1025'],
                'is_cash' => false,
                'opening_balance' => '0.0000',
                'is_active' => true,
            ]
        );

        $vat13 = TaxRate::where('code', 'VAT-13')->first();
        $vatZero = TaxRate::where('code', 'VAT-0-EXPORT')->first();

        $items = [
            [
                'sku' => 'SVC-DEV-DOM',
                'name' => 'Custom Software Development (Domestic)',
                'item_type' => 'service',
                'unit' => 'Project',
                'default_sale_price' => '150000.0000',
                'default_purchase_price' => '0.0000',
                'default_sales_tax_rate_id' => $vat13?->id,
                'default_purchase_tax_rate_id' => $vat13?->id,
                'default_vat_claimability' => 'full',
                'default_claimable_ratio' => '1.0000',
                'revenue_account_id' => $codeToId['4010'],
                'expense_account_id' => $codeToId['5020'],
            ],
            [
                'sku' => 'SVC-EXP-USD',
                'name' => 'Offshore Software Engineering (Zero-Rated Export)',
                'item_type' => 'service',
                'unit' => 'Month',
                'default_sale_price' => '3500.0000',
                'default_purchase_price' => '0.0000',
                'default_sales_tax_rate_id' => $vatZero?->id,
                'default_purchase_tax_rate_id' => $vat13?->id,
                'default_vat_claimability' => 'full',
                'default_claimable_ratio' => '1.0000',
                'revenue_account_id' => $codeToId['4020'],
                'expense_account_id' => $codeToId['5020'],
            ],
            [
                'sku' => 'EXP-CLOUD-SAAS',
                'name' => 'Cloud Infrastructure / SaaS Subscription',
                'item_type' => 'service',
                'unit' => 'Month',
                'default_sale_price' => '0.0000',
                'default_purchase_price' => '500.0000',
                'default_sales_tax_rate_id' => $vat13?->id,
                'default_purchase_tax_rate_id' => $vat13?->id,
                'default_vat_claimability' => 'full',
                'default_claimable_ratio' => '1.0000',
                'revenue_account_id' => $codeToId['4030'],
                'expense_account_id' => $codeToId['5010'],
            ],
            [
                'sku' => 'EXP-HOSP-NONCLAIM',
                'name' => 'Team Hospitality & Entertainment (Non-Claimable VAT)',
                'item_type' => 'service',
                'unit' => 'Event',
                'default_sale_price' => '0.0000',
                'default_purchase_price' => '10000.0000',
                'default_sales_tax_rate_id' => $vat13?->id,
                'default_purchase_tax_rate_id' => $vat13?->id,
                'default_vat_claimability' => 'none',
                'default_claimable_ratio' => '0.0000',
                'revenue_account_id' => $codeToId['4030'],
                'expense_account_id' => $codeToId['5140'],
            ],
        ];

        foreach ($items as $item) {
            Item::updateOrCreate(['sku' => $item['sku']], $item);
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CompanySetting;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\TaxRate;
use App\Models\TdsCategory;
use App\Services\FiscalYearService;
use Illuminate\Database\Seeder;

/**
 * Everything a new company needs before its first entry. It runs once, for the selected company,
 * and holds no details of any real company. The order matters: each step uses records of the steps
 * before it.
 */
class CompanyDefaultsSeeder extends Seeder
{
    private const DISCLAIMER = 'Internal VAT registers and Schedule 10 return summaries are generated for accounting review and manual/authorized filing on the IRD Taxpayer Portal. This application is not an IRD-certified CBMS/e-billing system and does not file returns automatically.';

    private const CURRENCIES = [
        ['code' => 'NPR', 'name' => 'Nepalese Rupee', 'symbol' => 'Rs.', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
        ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
        ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
        ['code' => 'GBP', 'name' => 'British Pound', 'symbol' => '£', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
        ['code' => 'AUD', 'name' => 'Australian Dollar', 'symbol' => 'A$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
        ['code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
    ];

    private const TAX_RATES = [
        [
            'code' => 'VAT-13',
            'name' => 'Nepal Standard VAT (13%)',
            'tax_type' => TaxRate::TYPE_VAT_STANDARD,
            'rate' => '13.0000',
            'is_default_sales' => true,
            'is_default_purchase' => true,
            'is_active' => true,
            'description' => 'Standard 13% VAT under Nepal Value Added Tax Act, 2052.',
        ],
        [
            'code' => 'VAT-0-EXPORT',
            'name' => 'Zero-Rated Export (0%)',
            'tax_type' => TaxRate::TYPE_VAT_ZERO,
            'rate' => '0.0000',
            'is_default_sales' => false,
            'is_default_purchase' => false,
            'is_active' => true,
            'description' => 'Zero-rated (0%) export of goods or services outside Nepal.',
        ],
        [
            'code' => 'VAT-EXEMPT',
            'name' => 'VAT Exempt (Schedule 1)',
            'tax_type' => TaxRate::TYPE_VAT_EXEMPT,
            'rate' => '0.0000',
            'is_default_sales' => false,
            'is_default_purchase' => false,
            'is_active' => true,
            'description' => 'VAT-exempt supply under Schedule 1 of the VAT Act.',
        ],
    ];

    private const TDS_CATEGORIES = [
        [
            'code' => 'TDS-SVC-VAT-1.5',
            'name' => 'Service / Consultancy Fee (VAT Registered)',
            'section_ref' => 'Sec 88(1)',
            'rate' => '1.5000',
            'threshold_amount' => '0.0000',
            'applies_to' => 'both',
            'is_active' => true,
            'description' => 'Service fee paid to or withheld by VAT-registered entity on VAT invoice.',
        ],
        [
            'code' => 'TDS-SVC-NONVAT-15',
            'name' => 'Service / Consultancy Fee (Non-VAT / PAN Only)',
            'section_ref' => 'Sec 88(1)',
            'rate' => '15.0000',
            'threshold_amount' => '0.0000',
            'applies_to' => 'vendor',
            'is_active' => true,
            'description' => 'Service or consultancy fee to a non-VAT vendor.',
        ],
        [
            'code' => 'TDS-CONTRACT-1.5',
            'name' => 'Contract / Supply Agreement (> NPR 50,000)',
            'section_ref' => 'Sec 89(1)',
            'rate' => '1.5000',
            'threshold_amount' => '50000.0000',
            'applies_to' => 'both',
            'is_active' => true,
            'description' => 'Contract payments exceeding NPR 50,000.',
        ],
        [
            'code' => 'TDS-RENT-10',
            'name' => 'Office / Property Rent',
            'section_ref' => 'Sec 88(1)',
            'rate' => '10.0000',
            'threshold_amount' => '0.0000',
            'applies_to' => 'vendor',
            'is_active' => true,
            'description' => 'Business premises rent TDS.',
        ],
        [
            'code' => 'TDS-FOREIGN-SAAS-15',
            'name' => 'Non-Resident Cloud / SaaS / Technical Service',
            'section_ref' => 'Sec 88A',
            'rate' => '15.0000',
            'threshold_amount' => '0.0000',
            'applies_to' => 'vendor',
            'is_active' => true,
            'description' => 'Payments to non-resident vendors for AWS, GCP, SaaS licenses, or foreign consulting.',
        ],
        [
            'code' => 'TDS-VEHICLE-VAT-1.5',
            'name' => 'Vehicle Hire (VAT Registered)',
            'section_ref' => 'Sec 88(1)',
            'rate' => '1.5000',
            'threshold_amount' => '0.0000',
            'applies_to' => 'vendor',
            'is_active' => true,
            'description' => 'Vehicle rental with VAT invoice.',
        ],
        [
            'code' => 'TDS-FREIGHT-2.5',
            'name' => 'Transport / Freight Service (Non-VAT)',
            'section_ref' => 'Sec 88(1)',
            'rate' => '2.5000',
            'threshold_amount' => '0.0000',
            'applies_to' => 'vendor',
            'is_active' => true,
            'description' => 'Carriage/freight without VAT invoice.',
        ],
    ];

    private const ACCOUNTS = [
        ['code' => '1000', 'name' => 'Assets', 'type' => 'asset', 'sub_type' => 'header', 'normal_balance' => 'debit', 'is_system' => true],
        ['code' => '1010', 'name' => 'Petty Cash (NPR)', 'type' => 'asset', 'sub_type' => 'cash', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true],
        ['code' => '1020', 'name' => 'Bank — NPR Current Account', 'type' => 'asset', 'sub_type' => 'bank', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true],
        ['code' => '1025', 'name' => 'Bank — Foreign Currency Account', 'type' => 'asset', 'sub_type' => 'bank', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true],
        ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'asset', 'sub_type' => 'accounts_receivable', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '1200', 'name' => 'Input VAT Receivable (Claimable)', 'type' => 'asset', 'sub_type' => 'tax_receivable', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '1210', 'name' => 'TDS Receivable (Advance Income Tax)', 'type' => 'asset', 'sub_type' => 'tax_receivable', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '1250', 'name' => 'Advance Income Tax Receivable (Sec 94 Installments)', 'type' => 'asset', 'sub_type' => 'tax_receivable', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => true],
        ['code' => '1500', 'name' => 'Computer & IT Equipment', 'type' => 'asset', 'sub_type' => 'fixed_asset', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => false],
        ['code' => '1510', 'name' => 'Office Vehicles', 'type' => 'asset', 'sub_type' => 'fixed_asset', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => false],
        ['code' => '1520', 'name' => 'Buildings & Permanent Structures (Pool A)', 'type' => 'asset', 'sub_type' => 'fixed_asset', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => false],
        ['code' => '1530', 'name' => 'Office Furniture, Fixtures & Equipment (Pool B)', 'type' => 'asset', 'sub_type' => 'fixed_asset', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => false],
        ['code' => '1540', 'name' => 'Plant, Machinery & General Equipment (Pool D)', 'type' => 'asset', 'sub_type' => 'fixed_asset', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => false],
        ['code' => '1550', 'name' => 'Intangible Assets & Software Licenses (Pool E)', 'type' => 'asset', 'sub_type' => 'fixed_asset', 'normal_balance' => 'debit', 'parent_code' => '1000', 'is_system' => false],
        ['code' => '1590', 'name' => 'Accumulated Depreciation — Fixed Assets', 'type' => 'asset', 'sub_type' => 'accumulated_depreciation', 'normal_balance' => 'credit', 'parent_code' => '1000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2000', 'name' => 'Liabilities', 'type' => 'liability', 'sub_type' => 'header', 'normal_balance' => 'credit', 'is_system' => true],
        ['code' => '2100', 'name' => 'Accounts Payable', 'type' => 'liability', 'sub_type' => 'accounts_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2200', 'name' => 'Output VAT Payable', 'type' => 'liability', 'sub_type' => 'tax_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2210', 'name' => 'Reverse Charge VAT Payable', 'type' => 'liability', 'sub_type' => 'tax_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2220', 'name' => 'TDS Payable (Withholding Tax)', 'type' => 'liability', 'sub_type' => 'tax_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2300', 'name' => 'Accrued Salaries & Benefits', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => false],
        ['code' => '2310', 'name' => 'Employee Tax Deduction Payable (Salary TDS / SST)', 'type' => 'liability', 'sub_type' => 'tax_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2320', 'name' => 'SSF Payable (Employee & Employer Contributions)', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2330', 'name' => 'Festival Allowance & Gratuity Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2340', 'name' => 'Employee Expense Reimbursements Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2350', 'name' => 'Due to Director / Officer (Personal Payments)', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '2410', 'name' => 'Provision for Income Tax Payable (D-03)', 'type' => 'liability', 'sub_type' => 'tax_payable', 'normal_balance' => 'credit', 'parent_code' => '2000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '3000', 'name' => 'Equity', 'type' => 'equity', 'sub_type' => 'header', 'normal_balance' => 'credit', 'is_system' => true],
        ['code' => '3010', 'name' => 'Share Capital', 'type' => 'equity', 'sub_type' => 'equity', 'normal_balance' => 'credit', 'parent_code' => '3000', 'is_system' => true],
        ['code' => '3100', 'name' => 'Retained Earnings', 'type' => 'equity', 'sub_type' => 'equity', 'normal_balance' => 'credit', 'parent_code' => '3000', 'is_system' => true, 'is_control_account' => true],
        ['code' => '4000', 'name' => 'Revenue', 'type' => 'revenue', 'sub_type' => 'header', 'normal_balance' => 'credit', 'is_system' => true],
        ['code' => '4010', 'name' => 'Sales & Service Revenue (Domestic)', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'normal_balance' => 'credit', 'parent_code' => '4000', 'is_system' => true],
        ['code' => '4020', 'name' => 'Export Revenue (Zero-Rated)', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'normal_balance' => 'credit', 'parent_code' => '4000', 'is_system' => true],
        ['code' => '4030', 'name' => 'Consulting & Support Revenue', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'normal_balance' => 'credit', 'parent_code' => '4000', 'is_system' => false],
        ['code' => '4040', 'name' => 'Goods & License Resale Revenue', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'normal_balance' => 'credit', 'parent_code' => '4000', 'is_system' => false],
        ['code' => '5000', 'name' => 'Expenses', 'type' => 'expense', 'sub_type' => 'header', 'normal_balance' => 'debit', 'is_system' => true],
        ['code' => '5010', 'name' => 'Direct Costs (Hosting, Materials & Services)', 'type' => 'expense', 'sub_type' => 'cost_of_sales', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => true],
        ['code' => '5020', 'name' => 'Subcontractor & Freelancer Services', 'type' => 'expense', 'sub_type' => 'cost_of_sales', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5100', 'name' => 'Salaries & Wages', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5105', 'name' => 'Employer SSF, Gratuity & Statutory Benefits Expense', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => true],
        ['code' => '5110', 'name' => 'Office Rent & Utilities', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5120', 'name' => 'Software Subscriptions & Licenses', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5130', 'name' => 'Professional & Audit Fees', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5140', 'name' => 'Entertainment & Staff Hospitality (Non-Claimable VAT)', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5150', 'name' => 'Fuel & Vehicle Running Expenses', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5200', 'name' => 'Depreciation & Amortization Expense (Accounting)', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => true],
        ['code' => '5210', 'name' => 'Repairs & Maintenance — Depreciable Assets (Sec 16)', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5220', 'name' => 'Gain / Loss on Disposal of Fixed Assets', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => true],
        ['code' => '5230', 'name' => 'Donations & CSR Contributions (Sec 12)', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5240', 'name' => 'Pollution Control & R&D Expense (Sec 17/18)', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5250', 'name' => 'Bank Charges & Transfer Fees', 'type' => 'expense', 'sub_type' => 'operating_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => false],
        ['code' => '5300', 'name' => 'Income Tax Expense (Current Tax Provision)', 'type' => 'expense', 'sub_type' => 'tax_expense', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => true],
        ['code' => '5900', 'name' => 'Foreign Exchange Gain / Loss', 'type' => 'expense', 'sub_type' => 'fx_gain_loss', 'normal_balance' => 'debit', 'parent_code' => '5000', 'is_system' => true, 'is_control_account' => true],
    ];

    private const CONTROL_ACCOUNTS = [
        'ar_account_id' => '1100',
        'ap_account_id' => '2100',
        'output_vat_account_id' => '2200',
        'input_vat_account_id' => '1200',
        'reverse_charge_vat_account_id' => '2210',
        'tds_payable_account_id' => '2220',
        'tds_receivable_account_id' => '1210',
        'fx_gain_loss_account_id' => '5900',
        'retained_earnings_account_id' => '3100',
    ];

    public function __construct(
        private readonly RolesAndPermissionsSeeder $rolesAndPermissions,
        private readonly FiscalYearService $fiscalYearService,
    ) {}

    /**
     * @param  array<string, mixed>  $settings  columns of company_settings; company_name and legal_name are required
     * @param  non-empty-list<int>  $fiscalStartYears  BS years in which the fiscal years start, oldest first; the last one becomes active
     */
    public function run(array $settings, array $fiscalStartYears): void
    {
        $this->rolesAndPermissions->run();

        CompanySetting::create(['ird_compliance_disclaimer' => self::DISCLAIMER, ...$settings]);

        foreach ($fiscalStartYears as $startYear) {
            $this->fiscalYearService->createFiscalYear($startYear, activate: $startYear === end($fiscalStartYears));
        }

        $this->createCurrenciesAndTaxes();
        $this->createAccounts();
    }

    private function createCurrenciesAndTaxes(): void
    {
        $validFrom = FiscalYear::query()->orderBy('start_bs_year')->firstOrFail()->start_date->toDateString();
        $validity = ['effective_from' => $validFrom, 'fiscal_year_id' => CompanySetting::query()->sole()->active_fiscal_year_id];

        foreach (self::CURRENCIES as $currency) {
            Currency::create($currency);
        }

        ExchangeRate::create(['from_currency' => 'INR', 'to_currency' => 'NPR', 'rate' => '1.60000000', 'effective_date' => $validFrom, 'source' => 'NRB Peg']);

        foreach (self::TAX_RATES as $taxRate) {
            TaxRate::create([...$taxRate, ...$validity]);
        }

        foreach (self::TDS_CATEGORIES as $category) {
            TdsCategory::create([...$category, ...$validity]);
        }
    }

    private function createAccounts(): void
    {
        $ids = [];

        foreach (self::ACCOUNTS as $account) {
            $ids[$account['code']] = Account::create([
                ...array_diff_key($account, ['parent_code' => true]),
                'parent_id' => isset($account['parent_code']) ? $ids[$account['parent_code']] : null,
            ])->id;
        }

        CompanySetting::query()->sole()->update(array_map(fn (string $code): int => $ids[$code], self::CONTROL_ACCOUNTS));

        BankAccount::create([
            'account_name' => 'Petty Cash (Office)',
            'bank_name' => 'Cash in Hand',
            'currency_code' => 'NPR',
            'coa_account_id' => $ids['1010'],
            'is_cash' => true,
            'opening_balance' => '0.0000',
            'is_active' => true,
        ]);
    }
}

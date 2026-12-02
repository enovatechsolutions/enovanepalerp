<?php

namespace Database\Seeders;

use App\Models\CompanySetting;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\TdsCategory;
use App\Models\User;
use App\Services\FiscalYearService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SystemSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['slug' => 'users.view', 'name' => 'View Users & Roles', 'module' => 'auth'],
            ['slug' => 'users.manage', 'name' => 'Manage Users & Roles', 'module' => 'auth'],
            ['slug' => 'settings.view', 'name' => 'View Company Settings', 'module' => 'settings'],
            ['slug' => 'settings.manage', 'name' => 'Manage Company Settings', 'module' => 'settings'],
            ['slug' => 'fiscal_years.view', 'name' => 'View Fiscal Years', 'module' => 'settings'],
            ['slug' => 'fiscal_years.manage', 'name' => 'Manage Fiscal Years', 'module' => 'settings'],
            ['slug' => 'taxes.view', 'name' => 'View Tax & TDS Config', 'module' => 'tax'],
            ['slug' => 'taxes.manage', 'name' => 'Manage Tax & TDS Config', 'module' => 'tax'],
            ['slug' => 'clients.view', 'name' => 'View Clients', 'module' => 'contacts'],
            ['slug' => 'clients.manage', 'name' => 'Manage Clients', 'module' => 'contacts'],
            ['slug' => 'vendors.view', 'name' => 'View Vendors', 'module' => 'contacts'],
            ['slug' => 'vendors.manage', 'name' => 'Manage Vendors', 'module' => 'contacts'],
            ['slug' => 'items.view', 'name' => 'View Products & Services', 'module' => 'catalog'],
            ['slug' => 'items.manage', 'name' => 'Manage Products & Services', 'module' => 'catalog'],
            ['slug' => 'accounts.view', 'name' => 'View Chart of Accounts & Banks', 'module' => 'accounting'],
            ['slug' => 'accounts.manage', 'name' => 'Manage Chart of Accounts & Banks', 'module' => 'accounting'],
            ['slug' => 'journals.view', 'name' => 'View Journal Entries & Ledger', 'module' => 'accounting'],
            ['slug' => 'journals.create', 'name' => 'Create Draft Journal Entries', 'module' => 'accounting'],
            ['slug' => 'journals.post', 'name' => 'Post Journal Entries', 'module' => 'accounting'],
            ['slug' => 'journals.reverse', 'name' => 'Reverse Posted Journal Entries', 'module' => 'accounting'],
            ['slug' => 'sales.view', 'name' => 'View Quotations & Sales Invoices', 'module' => 'sales'],
            ['slug' => 'sales.create', 'name' => 'Create Quotations, Invoices & Credit Notes', 'module' => 'sales'],
            ['slug' => 'sales.post', 'name' => 'Post Sales Invoices & Credit Notes', 'module' => 'sales'],
            ['slug' => 'sales.reverse', 'name' => 'Reverse Posted Sales Invoices', 'module' => 'sales'],
            ['slug' => 'purchases.view', 'name' => 'View Purchase Bills & Expenses', 'module' => 'purchases'],
            ['slug' => 'purchases.create', 'name' => 'Create Purchase Bills, Expenses & Debit Notes', 'module' => 'purchases'],
            ['slug' => 'purchases.post', 'name' => 'Post Purchase Bills & Debit Notes', 'module' => 'purchases'],
            ['slug' => 'purchases.reverse', 'name' => 'Reverse Posted Purchase Bills', 'module' => 'purchases'],
            ['slug' => 'payments.view', 'name' => 'View Payments & Receipts', 'module' => 'treasury'],
            ['slug' => 'payments.create', 'name' => 'Create Payments & Receipts', 'module' => 'treasury'],
            ['slug' => 'payments.post', 'name' => 'Post Payments & Receipts', 'module' => 'treasury'],
            ['slug' => 'payments.reverse', 'name' => 'Reverse Posted Payments', 'module' => 'treasury'],
            ['slug' => 'tds.view', 'name' => 'View TDS Registers', 'module' => 'tax'],
            ['slug' => 'tds.manage', 'name' => 'Settle & Verify TDS Entries', 'module' => 'tax'],
            ['slug' => 'vat_reports.view', 'name' => 'View VAT Schedules 7/8/9/10', 'module' => 'tax'],
            ['slug' => 'vat_reports.finalize', 'name' => 'Finalize Schedule 10 VAT Return', 'module' => 'tax'],
            ['slug' => 'reports.view', 'name' => 'View Financial Statements', 'module' => 'reports'],
            ['slug' => 'audit_logs.view', 'name' => 'View Audit Logs', 'module' => 'audit'],
        ];

        foreach ($permissions as $perm) {
            Permission::updateOrCreate(['slug' => $perm['slug']], $perm);
        }

        $allPermissionIds = Permission::pluck('id')->all();

        $adminRole = Role::updateOrCreate(
            ['slug' => 'admin'],
            ['name' => 'Administrator', 'description' => 'Full system access', 'is_system' => true]
        );
        $adminRole->permissions()->sync($allPermissionIds);

        $accountantRole = Role::updateOrCreate(
            ['slug' => 'accountant'],
            ['name' => 'Accountant', 'description' => 'Full accounting, tax, sales, purchase and reporting access', 'is_system' => true]
        );
        $accountantRole->permissions()->sync(
            Permission::whereNotIn('slug', ['users.manage'])->pluck('id')->all()
        );

        $salesOpsRole = Role::updateOrCreate(
            ['slug' => 'sales_ops'],
            ['name' => 'Sales & Operations', 'description' => 'Manage clients, vendors, items and draft sales/purchases', 'is_system' => true]
        );
        $salesOpsRole->permissions()->sync(
            Permission::whereIn('slug', [
                'settings.view', 'fiscal_years.view', 'taxes.view',
                'clients.view', 'clients.manage', 'vendors.view', 'vendors.manage',
                'items.view', 'items.manage', 'sales.view', 'sales.create',
                'purchases.view', 'purchases.create', 'payments.view',
            ])->pluck('id')->all()
        );

        $viewerRole = Role::updateOrCreate(
            ['slug' => 'viewer'],
            ['name' => 'Auditor / Viewer', 'description' => 'Read-only access across ledgers, VAT registers and statements', 'is_system' => true]
        );
        $viewerRole->permissions()->sync(
            Permission::where('slug', 'like', '%.view')->pluck('id')->all()
        );

        $adminPassword = env('SEED_ADMIN_PASSWORD') ?: Str::password(16);
        $admin = User::firstOrCreate(
            ['email' => 'admin@enovatech.com.np'],
            [
                'name' => 'Enova Administrator',
                'phone' => '+977-1-5550100',
                'designation' => 'Managing Director',
                'is_active' => true,
                'password' => Hash::make($adminPassword),
            ]
        );
        if ($admin->wasRecentlyCreated && ! env('SEED_ADMIN_PASSWORD')) {
            $this->command?->warn("Generated initial password for {$admin->email}: {$adminPassword}");
        }
        $admin->roles()->syncWithoutDetaching([$adminRole->id]);

        $accountsPassword = env('SEED_ACCOUNTS_PASSWORD') ?: Str::password(16);
        $accountant = User::firstOrCreate(
            ['email' => 'accounts@enovatech.com.np'],
            [
                'name' => 'Enova Finance Lead',
                'phone' => '+977-1-5550101',
                'designation' => 'Senior Accountant',
                'is_active' => true,
                'password' => Hash::make($accountsPassword),
            ]
        );
        if ($accountant->wasRecentlyCreated && ! env('SEED_ACCOUNTS_PASSWORD')) {
            $this->command?->warn("Generated initial password for {$accountant->email}: {$accountsPassword}");
        }
        $accountant->roles()->syncWithoutDetaching([$accountantRole->id]);

        CompanySetting::firstOrCreate(
            ['company_name' => 'Enova Tech Solution'],
            [
                'legal_name' => 'Enova Tech Solution Pvt. Ltd.',
                'pan_number' => '609999999',
                'vat_number' => '609999999',
                'registration_number' => '245678/078/079',
                'ird_office_name' => 'Inland Revenue Office, Lalitpur',
                'address_line_1' => 'Kupondole, Lalitpur-1',
                'city' => 'Lalitpur',
                'province' => 'Bagmati',
                'country' => 'Nepal',
                'phone' => '+977-1-5550100',
                'email' => 'accounts@enovatech.com.np',
                'website' => 'https://enovatech.com.np',
                'base_currency_code' => 'NPR',
                'vat_filing_frequency' => 'monthly',
                'default_vat_rate' => '13.0000',
                'ird_compliance_disclaimer' => 'Internal VAT registers and Schedule 10 return summaries are generated for accounting review and manual/authorized filing on the IRD Taxpayer Portal. This application is not an IRD-certified CBMS/e-billing system and does not file returns automatically.',
            ]
        );

        $fyService = app(FiscalYearService::class);
        if (! FiscalYear::where('code', '2082/83')->exists()) {
            $fyService->createFiscalYear(2082, false);
        }
        $fy2083 = FiscalYear::where('code', '2083/84')->first();
        if (! $fy2083) {
            $fy2083 = $fyService->createFiscalYear(2083, true);
        }

        $currencies = [
            ['code' => 'NPR', 'name' => 'Nepalese Rupee', 'symbol' => 'Rs.', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
            ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
            ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
            ['code' => 'GBP', 'name' => 'British Pound', 'symbol' => '£', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
            ['code' => 'AUD', 'name' => 'Australian Dollar', 'symbol' => 'A$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
            ['code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
        ];
        foreach ($currencies as $currency) {
            Currency::updateOrCreate(['code' => $currency['code']], $currency);
        }

        $rates = [
            ['from_currency' => 'USD', 'to_currency' => 'NPR', 'rate' => '135.50000000', 'effective_date' => '2026-07-17', 'source' => 'NRB'],
            ['from_currency' => 'EUR', 'to_currency' => 'NPR', 'rate' => '146.25000000', 'effective_date' => '2026-07-17', 'source' => 'NRB'],
            ['from_currency' => 'GBP', 'to_currency' => 'NPR', 'rate' => '172.00000000', 'effective_date' => '2026-07-17', 'source' => 'NRB'],
            ['from_currency' => 'AUD', 'to_currency' => 'NPR', 'rate' => '88.40000000', 'effective_date' => '2026-07-17', 'source' => 'NRB'],
            ['from_currency' => 'INR', 'to_currency' => 'NPR', 'rate' => '1.60000000', 'effective_date' => '2026-07-17', 'source' => 'NRB Peg'],
        ];
        foreach ($rates as $rate) {
            ExchangeRate::updateOrCreate(
                [
                    'from_currency' => $rate['from_currency'],
                    'to_currency' => $rate['to_currency'],
                    'effective_date' => $rate['effective_date'],
                ],
                $rate
            );
        }

        $taxRates = [
            [
                'code' => 'VAT-13',
                'name' => 'Nepal Standard VAT (13%)',
                'tax_type' => TaxRate::TYPE_VAT_STANDARD,
                'rate' => '13.0000',
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
                'is_default_sales' => true,
                'is_default_purchase' => true,
                'is_active' => true,
                'description' => 'Standard 13% VAT under Nepal Value Added Tax Act, 2052.',
            ],
            [
                'code' => 'VAT-0-EXPORT',
                'name' => 'Zero-Rated IT/Software Export (0%)',
                'tax_type' => TaxRate::TYPE_VAT_ZERO,
                'rate' => '0.0000',
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
                'is_default_sales' => false,
                'is_default_purchase' => false,
                'is_active' => true,
                'description' => 'Zero-rated (0%) export of software/IT services outside Nepal in convertible foreign currency.',
            ],
            [
                'code' => 'VAT-EXEMPT',
                'name' => 'VAT Exempt (Schedule 1)',
                'tax_type' => TaxRate::TYPE_VAT_EXEMPT,
                'rate' => '0.0000',
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
                'is_default_sales' => false,
                'is_default_purchase' => false,
                'is_active' => true,
                'description' => 'VAT-exempt supply under Schedule 1 of the VAT Act.',
            ],
        ];
        foreach ($taxRates as $taxRate) {
            TaxRate::updateOrCreate(['code' => $taxRate['code']], $taxRate);
        }

        $tdsCategories = [
            [
                'code' => 'TDS-SVC-VAT-1.5',
                'name' => 'Service / Consultancy Fee (VAT Registered)',
                'section_ref' => 'Sec 88(1)',
                'rate' => '1.5000',
                'threshold_amount' => '0.0000',
                'applies_to' => 'both',
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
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
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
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
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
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
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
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
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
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
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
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
                'effective_from' => '2025-07-17',
                'fiscal_year_id' => $fy2083->id,
                'is_active' => true,
                'description' => 'Carriage/freight without VAT invoice.',
            ],
        ];
        foreach ($tdsCategories as $tds) {
            TdsCategory::updateOrCreate(['code' => $tds['code']], $tds);
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CompanySetting;
use App\Models\ExchangeRate;
use App\Models\Item;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\TdsCategory;
use App\Services\MembershipService;
use App\Support\CompanyContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Turns the selected company, which has the defaults of a new one, into the demo company. Sample
 * names, prices and rates belong here and never in CompanyDefaultsSeeder.
 */
class DemoCompanySeeder extends Seeder
{
    public const PROFILE = [
        'company_name' => 'Enova Tech Solution',
        'legal_name' => 'Enova Tech Solution Pvt. Ltd.',
        'pan_number' => '609999999',
        'city' => 'Lalitpur',
        'province' => 'Bagmati',
    ];

    private const SETTINGS = [
        'vat_number' => '609999999',
        'registration_number' => '123456/080/081',
        'ird_office_name' => 'Inland Revenue Office, Lalitpur',
        'address_line_1' => 'Kupondole, Lalitpur-1',
        'phone' => '+977-1-5550100',
        'email' => 'accounts@example.test',
        'website' => 'https://example.test',
    ];

    private const ACCOUNT_NAMES = [
        '1020' => 'Nabil Bank — NPR Current',
        '1025' => 'Nabil Bank — USD Export Account',
        '4010' => 'Software Development & SaaS Revenue (Domestic)',
        '4020' => 'IT & Software Export Revenue (Zero-Rated)',
        '4030' => 'IT Consulting & Support Revenue',
        '4040' => 'Hardware & License Resale Revenue',
        '5010' => 'Cloud & Hosting Infrastructure (AWS/GCP/SaaS)',
        '5020' => 'Subcontractor & Freelancer Technical Services',
        '5100' => 'Salaries & Engineering Payroll',
    ];

    private const EXCHANGE_RATES = [
        'USD' => '135.50000000',
        'EUR' => '146.25000000',
        'GBP' => '172.00000000',
        'AUD' => '88.40000000',
    ];

    private const ITEMS = [
        [
            'sku' => 'SVC-DEV-DOM',
            'name' => 'Custom Software Development (Domestic)',
            'item_type' => 'service',
            'unit' => 'Project',
            'default_sale_price' => '150000.0000',
            'default_purchase_price' => '0.0000',
            'sales_tax' => 'VAT-13',
            'default_vat_claimability' => 'full',
            'default_claimable_ratio' => '1.0000',
            'revenue_account' => '4010',
            'expense_account' => '5020',
        ],
        [
            'sku' => 'SVC-EXP-USD',
            'name' => 'Offshore Software Engineering (Zero-Rated Export)',
            'item_type' => 'service',
            'unit' => 'Month',
            'default_sale_price' => '3500.0000',
            'default_purchase_price' => '0.0000',
            'sales_tax' => 'VAT-0-EXPORT',
            'default_vat_claimability' => 'full',
            'default_claimable_ratio' => '1.0000',
            'revenue_account' => '4020',
            'expense_account' => '5020',
        ],
        [
            'sku' => 'EXP-CLOUD-SAAS',
            'name' => 'Cloud Infrastructure / SaaS Subscription',
            'item_type' => 'service',
            'unit' => 'Month',
            'default_sale_price' => '0.0000',
            'default_purchase_price' => '500.0000',
            'sales_tax' => 'VAT-13',
            'default_vat_claimability' => 'full',
            'default_claimable_ratio' => '1.0000',
            'revenue_account' => '4030',
            'expense_account' => '5010',
        ],
        [
            'sku' => 'EXP-HOSP-NONCLAIM',
            'name' => 'Team Hospitality & Entertainment (Non-Claimable VAT)',
            'item_type' => 'service',
            'unit' => 'Event',
            'default_sale_price' => '0.0000',
            'default_purchase_price' => '10000.0000',
            'sales_tax' => 'VAT-13',
            'default_vat_claimability' => 'none',
            'default_claimable_ratio' => '0.0000',
            'revenue_account' => '4030',
            'expense_account' => '5140',
        ],
    ];

    public function __construct(
        private readonly CompanyContext $context,
        private readonly MembershipService $memberships,
    ) {}

    public function run(): void
    {
        CompanySetting::query()->sole()->update(self::SETTINGS);

        foreach (self::ACCOUNT_NAMES as $code => $name) {
            Account::where('code', $code)->update(['name' => $name]);
        }

        $this->adjustTaxes();
        $this->createBankAccounts();
        $this->createItems();

        $this->createPerson('admin', 'Enova Administrator', 'admin@example.test', env('SEED_ADMIN_PASSWORD'), 'Managing Director', '+977-1-5550100');
        $this->createPerson('accountant', 'Enova Finance Lead', 'accounts@example.test', env('SEED_ACCOUNTS_PASSWORD'), 'Senior Accountant', '+977-1-5550101');
    }

    private function adjustTaxes(): void
    {
        TaxRate::query()->update(['effective_from' => '2025-07-17']);
        TdsCategory::query()->update(['effective_from' => '2025-07-17']);
        TaxRate::where('code', 'VAT-0-EXPORT')->update([
            'name' => 'Zero-Rated IT/Software Export (0%)',
            'description' => 'Zero-rated (0%) export of software/IT services outside Nepal in convertible foreign currency.',
        ]);

        ExchangeRate::query()->update(['effective_date' => '2026-07-17']);

        foreach (self::EXCHANGE_RATES as $currency => $rate) {
            ExchangeRate::create(['from_currency' => $currency, 'to_currency' => 'NPR', 'rate' => $rate, 'effective_date' => '2026-07-17', 'source' => 'NRB']);
        }
    }

    private function createBankAccounts(): void
    {
        foreach ([
            ['account_name' => 'Nabil Bank — NPR Operating', 'account_number' => '00101017500123', 'currency_code' => 'NPR', 'account' => '1020'],
            ['account_name' => 'Nabil Bank — USD Export', 'account_number' => '00101017500999', 'currency_code' => 'USD', 'account' => '1025'],
        ] as $bank) {
            BankAccount::create([
                'account_name' => $bank['account_name'],
                'bank_name' => 'Nabil Bank Ltd.',
                'account_number' => $bank['account_number'],
                'branch' => 'Kupondole, Lalitpur',
                'swift_code' => 'NARBNPKA',
                'currency_code' => $bank['currency_code'],
                'coa_account_id' => Account::where('code', $bank['account'])->valueOrFail('id'),
                'is_cash' => false,
                'opening_balance' => '0.0000',
                'is_active' => true,
            ]);
        }
    }

    private function createItems(): void
    {
        $accounts = Account::pluck('id', 'code');
        $taxRates = TaxRate::pluck('id', 'code');

        foreach (self::ITEMS as $item) {
            Item::create([
                ...array_diff_key($item, ['sales_tax' => true, 'revenue_account' => true, 'expense_account' => true]),
                'default_sales_tax_rate_id' => $taxRates[$item['sales_tax']],
                'default_purchase_tax_rate_id' => $taxRates['VAT-13'],
                'revenue_account_id' => $accounts[$item['revenue_account']],
                'expense_account_id' => $accounts[$item['expense_account']],
            ]);
        }
    }

    private function createPerson(string $role, string $name, string $email, ?string $password, string $designation, string $phone): void
    {
        $generated = $password ? null : Str::password(20, symbols: false);

        $this->memberships->createLogin($this->context->currentOrFail(), [
            'name' => $name,
            'email' => $email,
            'password' => $password ?: $generated,
            'phone' => $phone,
            'designation' => $designation,
        ], [Role::where('slug', $role)->valueOrFail('id')]);

        if ($generated !== null) {
            $this->command?->warn("Generated initial password for {$email}: {$generated}");
        }
    }
}

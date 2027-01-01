<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollTaxSlab;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\TdsCategory;
use App\Models\User;
use App\Services\CompanyProvisioner;
use App\Support\CompanyContext;
use App\Support\Database\CentralTables;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CompanyProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private const PROFILE = [
        'company_name' => 'Himal Traders',
        'legal_name' => 'Himal Traders Pvt. Ltd.',
        'pan_number' => '301234567',
        'city' => 'Pokhara',
        'province' => 'Gandaki',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Asia/Kathmandu'));
    }

    public function test_a_new_company_can_post_an_invoice_a_bill_payments_and_a_vat_return(): void
    {
        $company = $this->create();
        $admin = $this->createMember($company);
        $this->actingAs($admin, 'sanctum')->forCompany($company);

        $clientId = $this->postJson('/api/v1/clients', ['name' => 'Fewa Hotel', 'client_type' => 'domestic_b2b', 'country' => 'Nepal', 'currency_code' => 'NPR'])
            ->assertCreated()->json('data.id');
        $vendorId = $this->postJson('/api/v1/vendors', ['name' => 'Begnas Suppliers', 'vendor_type' => 'local_vat', 'is_vat_registered' => true, 'country' => 'Nepal', 'currency_code' => 'NPR'])
            ->assertCreated()->json('data.id');
        $cashId = $this->inCompany($company, fn () => BankAccount::where('is_cash', true)->value('id'));

        $invoiceId = $this->postJson('/api/v1/sales-invoices', [
            'client_id' => $clientId,
            'invoice_date' => '2026-12-01',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Goods', 'quantity' => 1, 'unit_price' => 100000]],
        ])->assertCreated()->assertJsonPath('data.status', 'posted')->assertJsonPath('data.vat_amount', '13000.0000')->json('data.id');

        $billId = $this->postJson('/api/v1/purchase-invoices', [
            'vendor_id' => $vendorId,
            'vendor_invoice_number' => 'BS-1',
            'bill_date' => '2026-12-01',
            'purchase_type' => 'expense',
            'post_immediately' => true,
            'items' => [[
                'description' => 'Materials',
                'quantity' => 1,
                'unit_price' => 40000,
                'vat_claimability' => 'full',
                'expense_account_id' => $this->inCompany($company, fn () => Account::where('code', '5010')->value('id')),
            ]],
        ])->assertCreated()->assertJsonPath('data.status', 'posted')->json('data.id');

        $this->postJson('/api/v1/payments/receipts', [
            'client_id' => $clientId,
            'bank_account_id' => $cashId,
            'payment_date' => '2026-12-02',
            'allocations' => [['sales_invoice_id' => $invoiceId, 'cash_amount' => 113000, 'tds_amount' => 0]],
        ])->assertCreated();
        $this->postJson('/api/v1/payments/disbursements', [
            'vendor_id' => $vendorId,
            'bank_account_id' => $cashId,
            'payment_date' => '2026-12-02',
            'allocations' => [['purchase_invoice_id' => $billId, 'cash_amount' => 45200]],
        ])->assertCreated();

        $this->getJson('/api/v1/vat-reports/schedule-7-10?vat_period=2083-08')->assertOk();
        $this->postJson('/api/v1/vat-reports/finalize', ['vat_period' => '2083-08'])
            ->assertCreated()
            ->assertJsonPath('data.net_vat_npr', '7800.0000');
        $this->getJson('/api/v1/dashboard')->assertOk();
    }

    public function test_a_new_company_has_the_details_it_was_given_and_neutral_defaults(): void
    {
        $company = $this->create();

        $this->assertSame('Himal Traders', $company->name);
        $this->assertTrue($company->is_active);

        $this->inCompany($company, function (): void {
            $settings = CompanySetting::sole();
            $this->assertSame(self::PROFILE, $settings->only(array_keys(self::PROFILE)));
            $this->assertNull($settings->vat_number);

            $controlAccounts = collect($settings->getAttributes())->filter(fn ($value, string $column): bool => str_ends_with($column, '_account_id'));
            $this->assertCount(9, $controlAccounts);
            $this->assertSame(9, Account::whereKey($controlAccounts->all())->count());

            $this->assertSame(['admin' => 56, 'accountant' => 55, 'sales_ops' => 21, 'viewer' => 22], Role::withCount('permissions')->orderBy('id')->pluck('permissions_count', 'slug')->all());
            $this->assertSame([53, 6, 3, 7], [Account::count(), Currency::count(), TaxRate::count(), TdsCategory::count()]);
            $this->assertSame(['Petty Cash (Office)'], BankAccount::pluck('account_name')->all());
            $this->assertSame(['INR'], DB::table('exchange_rates')->pluck('from_currency')->all());
        });

        $shortest = $this->app->make(CompanyProvisioner::class)->create(['company_name' => 'Koshi Store']);
        $this->assertSame('Koshi Store', $this->inCompany($shortest, fn () => CompanySetting::sole()->legal_name));
    }

    public function test_a_new_company_contains_nothing_of_the_demo_company(): void
    {
        $this->seed(DatabaseSeeder::class);
        $company = $this->create();
        $rows = [$company->getAttributes()];

        $this->inCompany($company, function () use (&$rows): void {
            foreach ($this->companyTables() as $table) {
                array_push($rows, ...DB::table($table)->get()->all());
            }
        });

        $text = mb_strtolower(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->assertStringContainsString('himal traders', $text);

        foreach (['enova', 'nabil', 'narbnpka', '609999999', '00101017500', '5550100', 'kupondole', 'lalitpur', '245678', 'software development', 'engineering'] as $demoText) {
            $this->assertStringNotContainsString($demoText, $text);
        }

        $this->inCompany($company, fn () => $this->assertSame([0, 0], [DB::table('items')->count(), DB::table('role_user')->count()]));
        $this->assertSame(0, $company->memberships()->count());
    }

    public function test_companies_created_one_after_the_other_are_independent(): void
    {
        $first = $this->create();
        $permissions = Permission::count();
        $second = $this->create(['company_name' => 'Koshi Store']);

        $this->assertNotSame($first->ulid, $second->ulid);
        $this->assertSame($permissions, Permission::count());

        foreach (['roles', 'accounts', 'fiscal_years', 'fiscal_periods', 'tax_rates', 'payroll_tax_slabs'] as $table) {
            $ofFirst = $this->inCompany($first, fn () => DB::table($table)->pluck('id')->all());
            $ofSecond = $this->inCompany($second, fn () => DB::table($table)->pluck('id')->all());

            $this->assertNotEmpty($ofFirst, $table);
            $this->assertCount(count($ofFirst), $ofSecond, $table);
            $this->assertSame([], array_intersect($ofFirst, $ofSecond), $table);
        }

        $this->inCompany($first, function (): void {
            Account::where('code', '5010')->update(['name' => 'Renamed']);
            FiscalYear::query()->update(['is_closed' => true]);
            Role::where('slug', 'viewer')->sole()->permissions()->detach();
        });
        $this->inCompany($second, function (): void {
            $this->assertNotSame('Renamed', Account::where('code', '5010')->value('name'));
            $this->assertFalse(FiscalYear::sole()->is_closed);
            $this->assertSame(22, Role::where('slug', 'viewer')->sole()->permissions()->count());
        });
    }

    /**
     * Half a company would take the name and could be opened without accounts.
     */
    #[DataProvider('momentsOfFailure')]
    public function test_a_failure_leaves_no_row_in_any_table(string $insertInto): void
    {
        $before = $this->rowCounts();
        DB::connection()->beforeExecuting(function (string $sql) use ($insertInto): void {
            if (str_starts_with($sql, "insert into `{$insertInto}`")) {
                throw new RuntimeException('stopped');
            }
        });

        try {
            $this->app->make(CompanyProvisioner::class)->create(self::PROFILE, function (Company $company): void {
                $person = User::factory()->create();
                $person->roles()->attach(Role::where('slug', 'admin')->sole());
            });
            $this->fail('The creation should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('stopped', $exception->getMessage());
        }

        $this->assertSame($before, $this->rowCounts());
        $this->assertTrue($this->app->make(CompanyContext::class)->currentOrFail()->is($this->firstCompany));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function momentsOfFailure(): array
    {
        return [
            'at the permissions' => ['permission_role'],
            'at the settings' => ['company_settings'],
            'at the payroll rules' => ['payroll_statutory_configs'],
            'at the accounts' => ['accounts'],
            'at the last default' => ['bank_accounts'],
            'at the first administrator' => ['role_user'],
        ];
    }

    public function test_the_fiscal_years_follow_the_date_in_nepal(): void
    {
        $years = fn (Company $company): array => $this->inCompany($company, fn () => FiscalYear::orderBy('start_bs_year')->pluck('is_active', 'code')->all());

        $this->assertSame(['2083/84' => true], $years($this->create()));
        $this->assertSame(['2081/82' => false, '2082/83' => false, '2083/84' => true], $years($this->create(['from_year' => 2081])));

        // 1 Shrawan 2083 began in Nepal at 18:15 UTC on the day before.
        $this->travelTo(CarbonImmutable::parse('2026-07-16 18:00', 'UTC'));
        $this->assertSame(['2082/83' => true], $years($this->create()));
        $this->travelTo(CarbonImmutable::parse('2026-07-16 18:30', 'UTC'));
        $company = $this->create();
        $this->assertSame(['2083/84' => true], $years($company));

        $this->inCompany($company, function (): void {
            $year = FiscalYear::with('periods')->sole();
            $this->assertSame($year->id, CompanySetting::sole()->active_fiscal_year_id);
            $this->assertCount(12, $year->periods);
            $this->assertSame(['2026-07-17'], TaxRate::get()->map(fn (TaxRate $rate) => $rate->effective_from->toDateString())->unique()->all());
        });
    }

    #[DataProvider('impossibleFirstYears')]
    public function test_a_first_year_outside_the_calendar_is_refused(int $year): void
    {
        $companies = Company::count();

        try {
            $this->create(['from_year' => $year]);
            $this->fail('The year should have been refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The first fiscal year must start between 2075 and 2083 (BS).', $exception->getMessage());
        }

        $this->assertSame($companies, Company::count());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function impossibleFirstYears(): array
    {
        return ['before the calendar' => [2074], 'not started yet' => [2084]];
    }

    public function test_payroll_rules_are_created_only_for_years_whose_rules_are_known(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-08-01 10:00', 'Asia/Kathmandu'));
        $company = $this->create(['from_year' => 2081]);

        $this->inCompany($company, function (): void {
            $rules = fn (string $model): array => $model::with('fiscalYear')->get()->countBy('fiscalYear.code')->sortKeys()->all();

            $this->assertSame('2084/85', FiscalYear::where('is_active', true)->sole()->code);
            $this->assertSame(['2082/83' => 6, '2083/84' => 5], $rules(PayrollTaxSlab::class));
            $this->assertSame(['2082/83' => 1, '2083/84' => 1], $rules(PayrollStatutoryConfig::class));
        });
    }

    public function test_the_demo_company_is_created_only_in_an_empty_installation(): void
    {
        $this->app->make(CompanyContext::class)->forget();

        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('The demo data should have been refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('company:create', $exception->getMessage());
        }
        $this->assertSame([2, 0], [Company::count(), User::count()]);

        Company::query()->delete();
        $this->seed(DatabaseSeeder::class);

        $company = Company::sole();
        $this->assertSame('Enova Tech Solution', $company->name);
        $this->assertSame(['accounts@example.test', 'admin@example.test'], $company->members()->orderBy('email')->pluck('email')->all());
        $this->inCompany($company, function (): void {
            $this->assertSame('123456/080/081', CompanySetting::sole()->registration_number);
            $this->assertSame(['2082/83', '2083/84'], FiscalYear::orderBy('code')->pluck('code')->all());
            $this->assertSame(4, DB::table('items')->count());
        });
        $this->assertNull($this->app->make(CompanyContext::class)->current());
    }

    public function test_the_demo_company_gets_every_year_up_to_today(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-08-01 10:00', 'Asia/Kathmandu'));
        $this->app->make(CompanyContext::class)->forget();
        Company::query()->delete();

        $this->seed(DatabaseSeeder::class);

        $this->inCompany(Company::sole(), fn () => $this->assertSame('2084/85', CompanySetting::sole()->activeFiscalYear->code));
    }

    /**
     * An update can bring new permissions. Running the seeder delivers them to every company.
     */
    public function test_roles_and_permissions_can_be_seeded_again_for_all_companies(): void
    {
        $companies = [$this->create(), $this->create(['company_name' => 'Koshi Store'])];
        $own = Permission::create(['slug' => 'own.feature', 'name' => 'Added by hand', 'module' => 'own']);
        $roleSizes = fn (): array => Role::withCount('permissions')->orderBy('id')->pluck('permissions_count', 'slug')->all();

        foreach ($companies as $company) {
            $this->inCompany($company, fn () => Role::where('slug', 'viewer')->sole()->permissions()->attach($own));
        }
        Permission::where('slug', 'bills.share')->sole()->delete();
        $this->inCompany($companies[0], fn () => $this->assertSame(['admin' => 55, 'accountant' => 54, 'sales_ops' => 21, 'viewer' => 23], $roleSizes()));

        $this->app->make(CompanyContext::class)->forget();
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach ($companies as $company) {
            $this->inCompany($company, fn () => $this->assertSame(['admin' => 56, 'accountant' => 55, 'sales_ops' => 21, 'viewer' => 23], $roleSizes()));
        }
        $this->assertSame(57, Permission::count());
    }

    public function test_the_company_list_shows_the_name_from_the_company_settings(): void
    {
        $company = $this->create();
        $admin = $this->createMember($company);
        $settings = $this->inCompany($company, fn () => CompanySetting::sole()->toArray());

        $this->actingAs($admin, 'sanctum')->forCompany($company)
            ->putJson('/api/v1/company-settings', [...$settings, 'company_name' => 'Himal Trading House'])
            ->assertOk();

        $this->assertSame('Himal Trading House', $company->fresh()->name);
        $this->assertSame('First Test Company', $this->firstCompany->fresh()->name);
    }

    public function test_company_settings_accept_only_accounts_of_the_own_company(): void
    {
        $company = $this->create();
        $admin = $this->createMember($company);
        $settings = $this->inCompany($company, fn () => CompanySetting::sole()->toArray());
        $foreign = $this->inCompany($this->create(['company_name' => 'Koshi Store']), fn () => Account::where('code', '1100')->value('id'));

        $this->actingAs($admin, 'sanctum')->forCompany($company)
            ->putJson('/api/v1/company-settings', [...$settings, 'company_name' => 'Changed', 'ar_account_id' => $foreign])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ar_account_id');

        $this->assertSame('Himal Traders', $company->fresh()->name);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function create(array $changes = []): Company
    {
        return $this->app->make(CompanyProvisioner::class)->create([...self::PROFILE, ...$changes]);
    }

    /**
     * @return list<string>
     */
    private function companyTables(): array
    {
        return array_values(array_diff(array_column(Schema::getTables(DB::getDatabaseName()), 'name'), CentralTables::NAMES));
    }

    /**
     * Counts past the company filter, so that a row left in any company is found.
     *
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        $counts = [];

        foreach ([...$this->companyTables(), ...CentralTables::NAMES] as $table) {
            $counts[$table] = (int) DB::connection()->getPdo()->query("select count(*) from `{$table}`")->fetchColumn();
        }

        return $counts;
    }
}

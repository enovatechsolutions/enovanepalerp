<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\FinalSettlement;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollTaxSlab;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Services\CompanyProvisioner;
use App\Services\FiscalYearService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A new company has no exchange rates, and payroll rules only for the years known today. A missing
 * figure must stop the entry. Counting it as one or zero would put wrong amounts in the books.
 */
class MissingCompanyRatesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-02 06:00');

        $this->company = $this->app->make(CompanyProvisioner::class)->create(['company_name' => 'Himal Traders']);
        $this->actingAs($this->createMember($this->company), 'sanctum')->forCompany($this->company);
    }

    public function test_a_foreign_sale_or_purchase_without_any_rate_is_refused(): void
    {
        $clientId = $this->postJson('/api/v1/clients', ['name' => 'Harbour Ltd.', 'client_type' => 'foreign_export', 'country' => 'Australia', 'currency_code' => 'USD'])->assertCreated()->json('data.id');
        $vendorId = $this->postJson('/api/v1/vendors', ['name' => 'Cloud Inc.', 'vendor_type' => 'non_resident', 'is_non_resident' => true, 'country' => 'Ireland', 'currency_code' => 'USD'])->assertCreated()->json('data.id');
        $sale = ['client_id' => $clientId, 'supply_type' => 'export_zero_rated', 'currency_code' => 'USD', 'items' => [['description' => 'Tea', 'quantity' => 1, 'unit_price' => 1000]]];
        $invoice = [...$sale, 'invoice_date' => '2026-12-01'];

        // A rate that starts later and one of another company do not count.
        $this->inCompany($this->company, fn () => $this->storeRate('2026-12-02'));
        $this->storeRate('2026-11-01');

        foreach ([
            'quotations' => [...$sale, 'quotation_date' => '2026-12-01'],
            'sales-invoices' => $invoice,
            'purchase-invoices' => [
                'vendor_id' => $vendorId,
                'vendor_invoice_number' => 'C-1',
                'bill_date' => '2026-12-01',
                'purchase_type' => 'expense',
                'currency_code' => 'USD',
                'items' => [['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100]],
            ],
        ] as $path => $data) {
            $this->postJson("/api/v1/{$path}", $data)
                ->assertUnprocessable()
                ->assertExactJson(['message' => 'No exchange rate for USD on 2026-12-01. Add one or enter the rate.']);
        }

        $this->inCompany($this->company, fn () => $this->assertSame([0, 0], [Quotation::count(), SalesInvoice::count()]));

        $this->postJson('/api/v1/sales-invoices', [...$invoice, 'exchange_rate' => 140])->assertCreated()->assertJsonPath('data.base_grand_total', '140000.0000');
        $this->postJson('/api/v1/sales-invoices', [...$invoice, 'invoice_date' => '2026-12-02'])->assertCreated()->assertJsonPath('data.base_grand_total', '135500.0000');
    }

    public function test_rupees_need_no_rate(): void
    {
        $this->assertSame('1.00000000', $this->inCompany($this->company, fn () => ExchangeRate::resolveRate('NPR', '2026-12-01')));
    }

    /**
     * @param  array<string, bool>  $benefits
     */
    #[DataProvider('contractsThatNeedRates')]
    public function test_payroll_stops_when_the_statutory_rates_of_the_year_are_missing(array $benefits, string $gender, string $message): void
    {
        $contractId = $this->addContract($benefits, $gender);
        $this->inCompany($this->company, fn () => PayrollStatutoryConfig::query()->update(['is_active' => false]));

        $this->runPayroll('2083-08')->assertUnprocessable()->assertExactJson(['message' => $message]);
        $this->inCompany($this->company, fn () => $this->assertSame(0, PayrollRun::count()));

        $this->inCompany($this->company, fn () => PayrollStatutoryConfig::query()->update(['is_active' => true]));
        $this->runPayroll('2083-08')->assertCreated();
        $this->assertNotNull($contractId);
    }

    /**
     * @return array<string, array{array<string, bool>, string, string}>
     */
    public static function contractsThatNeedRates(): array
    {
        $message = 'No active SSF, provident fund and gratuity rates are set up for FY 2083/84, so the payroll of Maya Rai cannot be calculated.';

        return [
            'social security fund' => [['apply_ssf' => true], 'male', $message],
            'provident fund and gratuity' => [['apply_pf_gratuity' => true], 'male', $message],
            'tax rebate for women' => [[], 'female', 'No active tax rebate rate is set up for FY 2083/84, so the salary tax of Maya Rai cannot be calculated.'],
        ];
    }

    public function test_payroll_without_statutory_benefits_works_without_their_rates(): void
    {
        $this->addContract([], 'male');
        $this->inCompany($this->company, fn () => PayrollStatutoryConfig::query()->update(['is_active' => false]));

        $this->runPayroll('2083-08')->assertCreated()->assertJsonPath('data.items.0.employee_ssf_npr', '0.0000');
    }

    public function test_a_final_settlement_stops_when_the_statutory_rates_are_missing(): void
    {
        $contractId = $this->addContract(['apply_ssf' => true], 'male', '2026-11-17');
        $run = $this->runPayroll('2083-08')->assertCreated();
        $this->postJson("/api/v1/payroll-runs/{$run->json('data.id')}/approve")->assertOk();
        $this->inCompany($this->company, fn () => PayrollStatutoryConfig::query()->update(['is_active' => false]));

        $this->postJson('/api/v1/final-settlements', ['employment_contract_id' => $contractId, 'settlement_date' => '2026-12-15', 'leave_encashment_npr' => 5000])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'No active SSF, provident fund and gratuity rates are set up for FY 2083/84, so the payroll of Maya Rai cannot be calculated.');

        $this->inCompany($this->company, fn () => $this->assertSame(0, FinalSettlement::count()));
    }

    public function test_payroll_stops_in_a_year_whose_tax_slabs_are_not_known(): void
    {
        $this->addContract([], 'male');
        $this->inCompany($this->company, function (): void {
            $year = $this->app->make(FiscalYearService::class)->createFiscalYear(2084);
            $this->assertSame(0, PayrollTaxSlab::where('fiscal_year_id', $year->id)->count());
            $this->assertSame(1, FiscalYear::where('is_active', true)->count());
        });

        $this->runPayroll('2084-04')
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'No active payroll tax slabs are set up for FY 2084/85. Add the slabs of that year before you run payroll.']);
    }

    private function storeRate(string $date): void
    {
        ExchangeRate::create(['from_currency' => 'USD', 'to_currency' => 'NPR', 'rate' => '135.50000000', 'effective_date' => $date]);
    }

    /**
     * @param  array<string, bool>  $benefits
     */
    private function addContract(array $benefits, string $gender, string $start = '2026-07-17'): int
    {
        $employeeId = $this->inCompany($this->company, fn () => Employee::create(['employee_code' => 'EMP-0001', 'full_name' => 'Maya Rai', 'gender' => $gender, 'marital_status' => 'single'])->id);

        return $this->postJson('/api/v1/employment-contracts', [
            'employee_id' => $employeeId,
            'employment_type' => 'full_time',
            'employment_basis' => 'monthly_salary',
            'job_title' => 'Clerk',
            'start_date' => $start,
            'working_hours_per_week' => 48,
            'working_days_per_week' => 6,
            'payment_frequency' => 'monthly',
            'monthly_gross_salary' => 150000,
            ...$benefits,
        ])->assertCreated()->json('data.id');
    }

    private function runPayroll(string $periodCode): TestResponse
    {
        $period = $this->inCompany($this->company, fn () => FiscalPeriod::where('period_code', $periodCode)->sole());

        return $this->postJson('/api/v1/payroll-runs', ['fiscal_period_id' => $period->id, 'run_date' => $period->end_date->toDateString()]);
    }
}

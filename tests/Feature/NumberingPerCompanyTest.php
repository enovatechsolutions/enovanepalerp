<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Vendor;
use App\Services\CompanyProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Ids are shared by all companies. A number made from an id would skip the records of the others
 * and show how many they have.
 */
class NumberingPerCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_company_numbers_its_records_from_one_without_gaps(): void
    {
        $companies = [$this->create('Himal Traders'), $this->create('Koshi Store')];
        $numbers = [[], []];

        foreach ([1, 2] as $round) {
            foreach ($companies as $index => $company) {
                $numbers[$index][] = $this->addOneOfEach($company);
            }
        }

        $this->assertSame([
            ['CL-0001', 'VN-0001', 'EMP-0001', 'EMPCON-2083-0001', 'INV-2083-00001', 'BILL-2083-00001'],
            ['CL-0002', 'VN-0002', 'EMP-0002', 'EMPCON-2083-0002', 'INV-2083-00002', 'BILL-2083-00002'],
        ], $numbers[0]);
        $this->assertSame($numbers[0], $numbers[1]);
    }

    public function test_codes_typed_by_hand_do_not_disturb_the_numbers(): void
    {
        $company = $this->create('Himal Traders');

        foreach (['VN-9999' => 'VN-10000', 'VN-ZZZ' => 'VN-10001', 'VN-2083-77' => 'VN-10002', 'vn-10009' => 'VN-10010'] as $typed => $next) {
            $this->inCompany($company, fn () => Vendor::create(['code' => $typed, 'name' => $typed, 'vendor_type' => 'local_pan', 'country' => 'Nepal', 'currency_code' => 'NPR']));
            $this->addVendor($company)->assertCreated()->assertJsonPath('data.code', $next);
        }
    }

    public function test_a_client_code_typed_by_hand_does_not_stop_the_numbers(): void
    {
        $company = $this->create('Himal Traders');
        $add = fn (?string $code) => $this->actingIn($company)->postJson('/api/v1/clients', ['code' => $code, 'name' => 'Client', 'client_type' => 'domestic_b2b', 'country' => 'Nepal', 'currency_code' => 'NPR']);

        foreach ([[null, 'CL-0001'], ['CL-VIP', 'CL-VIP'], [null, 'CL-0002'], ['CL-9999', 'CL-9999'], [null, 'CL-10000'], [null, 'CL-10001']] as [$typed, $code]) {
            $add($typed)->assertCreated()->assertJsonPath('data.code', $code);
        }
    }

    public function test_contracts_are_numbered_within_the_year_they_start(): void
    {
        $company = $this->create('Himal Traders');
        $employeeId = $this->inCompany($company, fn () => Employee::create(['employee_code' => 'X', 'full_name' => 'Maya Rai'])->id);

        foreach ([['2026-11-01', 'EMPCON-2083-0001'], ['2026-02-01', 'EMPCON-2082-0001'], ['2026-11-15', 'EMPCON-2083-0002'], ['2027-05-01', 'EMPCON-2084-0001']] as [$start, $number]) {
            $this->addContract($company, $employeeId, $start)->assertCreated()->assertJsonPath('data.contract_number', $number);
        }
    }

    /**
     * @return list<string>
     */
    private function addOneOfEach(Company $company): array
    {
        $client = $this->actingIn($company)->postJson('/api/v1/clients', ['name' => 'Client', 'client_type' => 'domestic_b2b', 'country' => 'Nepal', 'currency_code' => 'NPR'])->assertCreated();
        $vendor = $this->addVendor($company)->assertCreated();
        $employee = $this->actingIn($company)->postJson('/api/v1/employees', ['full_name' => 'Maya Rai', 'gender' => 'female', 'marital_status' => 'single', 'ssf_registration_status' => 'not_registered'])->assertCreated();
        $contract = $this->addContract($company, $employee->json('data.id'), '2026-11-01')->assertCreated();
        $invoice = $this->actingIn($company)->postJson('/api/v1/sales-invoices', [
            'client_id' => $client->json('data.id'),
            'invoice_date' => '2026-12-01',
            'supply_type' => 'domestic_taxable',
            'items' => [['description' => 'Goods', 'quantity' => 1, 'unit_price' => 100]],
        ])->assertCreated();
        $bill = $this->actingIn($company)->postJson('/api/v1/purchase-invoices', [
            'vendor_id' => $vendor->json('data.id'),
            'vendor_invoice_number' => 'B-'.$vendor->json('data.id'),
            'bill_date' => '2026-12-01',
            'purchase_type' => 'expense',
            'items' => [['description' => 'Goods', 'quantity' => 1, 'unit_price' => 100]],
        ])->assertCreated();

        return [
            $client->json('data.code'),
            $vendor->json('data.code'),
            $employee->json('data.employee_code'),
            $contract->json('data.contract_number'),
            $invoice->json('data.invoice_number'),
            $bill->json('data.bill_number'),
        ];
    }

    private function addVendor(Company $company): TestResponse
    {
        return $this->actingIn($company)->postJson('/api/v1/vendors', ['name' => 'Vendor', 'vendor_type' => 'local_pan', 'country' => 'Nepal', 'currency_code' => 'NPR']);
    }

    private function addContract(Company $company, int $employeeId, string $start): TestResponse
    {
        return $this->actingIn($company)->postJson('/api/v1/employment-contracts', [
            'employee_id' => $employeeId,
            'employment_type' => 'full_time',
            'employment_basis' => 'monthly_salary',
            'job_title' => 'Clerk',
            'start_date' => $start,
            'working_hours_per_week' => 48,
            'working_days_per_week' => 6,
            'payment_frequency' => 'monthly',
            'monthly_gross_salary' => 30000,
        ]);
    }

    private function actingIn(Company $company): static
    {
        return $this->actingAs($company->members()->firstOr(fn () => $this->createMember($company)), 'sanctum')->forCompany($company);
    }

    private function create(string $name): Company
    {
        $this->travelTo('2026-12-02 06:00');

        return $this->app->make(CompanyProvisioner::class)->create(['company_name' => $name]);
    }
}

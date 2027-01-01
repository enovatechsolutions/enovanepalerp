<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollTaxSlab;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase8PayrollModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_three_month_part_time_employee_payroll_attendance_etds_and_final_settlement(): void
    {
        Storage::fake('local');
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $salaryExpenseAcc = Account::where('code', '5100')->firstOrFail();

        $p1 = FiscalPeriod::where('period_code', '2083-04')->firstOrFail();
        $p2 = FiscalPeriod::where('period_code', '2083-05')->firstOrFail();
        $p3 = FiscalPeriod::where('period_code', '2083-06')->firstOrFail();

        // 1. Create part-time employee (PAN registered, VAT false, SSF not registered)
        $empRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/employees', [
            'full_name' => 'Aarav Shrestha',
            'gender' => 'male',
            'marital_status' => 'single',
            'email' => 'aarav@example.com',
            'phone' => '9800001122',
            'permanent_address' => 'Lalitpur-3, Nepal',
            'temporary_address' => 'Kathmandu-10, Nepal',
            'pan_number' => '123456789',
            'is_pan_registered' => true,
            'is_vat_registered' => false,
            'ssf_registration_status' => 'not_registered',
            'ssf_enrolled_other_employer' => false,
            'bank_name' => 'Nabil Bank Ltd',
            'bank_account_number' => '0101001750001',
            'emergency_contact_name' => 'Sita Shrestha',
            'emergency_contact_relation' => 'Mother',
            'emergency_contact_phone' => '9800009988',
        ])->assertStatus(201);

        $empId = $empRes->json('data.id');

        // 2. Create 3-month part-time time-based employment contract (10 hrs/wk, 3 days/wk, 20,000/mo, 60,000 total)
        $conRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/employment-contracts', [
            'employee_id' => $empId,
            'employment_type' => 'part_time',
            'employment_basis' => 'time_based',
            'job_title' => 'Junior Software Support Associate',
            'department' => 'Engineering',
            'responsibilities' => 'Work under Enova Tech Solution supervision on assigned schedules.',
            'start_date' => '2026-07-17', // Shrawan 1, 2083
            'end_date' => '2026-10-16',   // Ashwin 30, 2083
            'working_hours_per_week' => 10,
            'working_days_per_week' => 3,
            'payment_frequency' => 'monthly',
            'monthly_gross_salary' => 20000,
            'basic_salary' => 20000,
            'allowance_amount' => 0,
            'total_contract_value' => 60000,
            'apply_ssf' => false,
            'apply_pf_gratuity' => false,
            'festival_allowance_eligible' => true,
            'salary_expense_account_id' => $salaryExpenseAcc->id,
        ])->assertStatus(201);

        $contractId = $conRes->json('data.id');

        // Printable contract document & attachment upload
        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/employment-contracts/{$contractId}/document")
            ->assertOk()
            ->assertJsonPath('data.contract.employment_type', 'part_time')
            ->assertJsonPath('data.contract.working_hours_per_week', '10.00');

        $this->actingAs($accountant, 'sanctum')->post('/api/v1/attachments', [
            'type' => 'employment_contract',
            'id' => $contractId,
            'file' => UploadedFile::fake()->create('signed_contract.pdf', 120, 'application/pdf'),
        ])->assertStatus(201);

        // 3. Log 3-day 10-hour week in 2083-04 & approve by manager
        $attRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/attendance', [
            'entries' => [
                [
                    'employee_id' => $empId,
                    'employment_contract_id' => $contractId,
                    'work_date' => $p1->start_date->toDateString(),
                    'hours_worked' => 4,
                    'overtime_hours' => 0,
                    'status' => 'present',
                    'task_notes' => 'Ticket triage',
                ],
                [
                    'employee_id' => $empId,
                    'employment_contract_id' => $contractId,
                    'work_date' => $p1->start_date->addDays(1)->toDateString(),
                    'hours_worked' => 3,
                    'status' => 'present',
                ],
                [
                    'employee_id' => $empId,
                    'employment_contract_id' => $contractId,
                    'work_date' => $p1->start_date->addDays(2)->toDateString(),
                    'hours_worked' => 3,
                    'status' => 'present',
                ],
            ],
        ])->assertStatus(201);

        $attIds = collect($attRes->json('data'))->pluck('id')->all();
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/attendance/approve', [
            'attendance_log_ids' => $attIds,
            'decision' => 'approved',
        ])->assertOk();

        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/attendance?employee_id={$empId}&bs_period=2083-04")
            ->assertOk()
            ->assertJsonPath('data.monthly_totals.0.regular_hours', '10.00')
            ->assertJsonPath('data.monthly_totals.0.days_present', 3);

        // 4. Generate & approve 3 monthly payroll runs (2083-04, 2083-05, 2083-06)
        $itemIds = [];
        foreach ([$p1, $p2, $p3] as $period) {
            $run = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/payroll-runs', [
                'fiscal_period_id' => $period->id,
                'run_date' => $period->end_date->toDateString(),
                'employee_ids' => [$empId],
            ])->assertStatus(201);

            $runId = $run->json('data.id');
            $item = $run->json('data.items.0');
            $itemIds[] = $item['id'];

            // 20,000 * 12 = 240,000 -> 1% SST = 200/mo, Net = 19,800/mo
            $this->assertEquals('20000.0000', $item['gross_salary_npr']);
            $this->assertEquals('200.0000', $item['income_tax_tds_npr']);
            $this->assertEquals('19800.0000', $item['net_salary_payable_npr']);

            $approved = $this->actingAs($accountant, 'sanctum')
                ->postJson("/api/v1/payroll-runs/{$runId}/approve")
                ->assertOk();

            $this->assertEquals('approved', $approved->json('data.status'));
            $this->assertNotNull($approved->json('data.journal_entry_id'));

            $this->actingAs($accountant, 'sanctum')
                ->getJson("/api/v1/payroll-runs/{$runId}")
                ->assertOk()
                ->assertJsonPath('data.fiscal_period.period_code', $period->period_code);
        }

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/payroll-runs')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        // Pay Month 1 & Month 2 net salary (leave Month 3 for final settlement)
        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-items/{$itemIds[0]}/pay", [
            'bank_account_id' => $bankNpr->id,
            'payment_date' => $p1->end_date->toDateString(),
            'amount_npr' => 19800,
            'payment_method' => 'bank_transfer',
            'reference_no' => 'NABIL-SAL-01',
        ])->assertStatus(201);

        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-items/{$itemIds[1]}/pay", [
            'bank_account_id' => $bankNpr->id,
            'payment_date' => $p2->end_date->toDateString(),
            'amount_npr' => 19800,
            'payment_method' => 'bank_transfer',
            'reference_no' => 'NABIL-SAL-02',
        ])->assertStatus(201);

        // Deposit total 600.00 e-TDS to IRD
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/payroll-deposits', [
            'bs_period' => '2083-06',
            'deposit_type' => 'income_tax_tds',
            'amount_npr' => 600,
            'deposit_date' => $p3->end_date->toDateString(),
            'bank_account_id' => $bankNpr->id,
            'voucher_or_etds_ref' => 'IRD-ETDS-2083-001',
            'filing_reference' => 'ETDS-SUB-9981',
        ])->assertStatus(201);

        // 5. Generate & settle Final Settlement (unpaid month 3 = 19,800 + pro-rata festival allowance = 20,000 * 3 / 12 = 5,000, less 1% tax of 50)
        $settle = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/final-settlements', [
            'employment_contract_id' => $contractId,
            'settlement_date' => '2026-10-16',
            'bank_account_id' => $bankNpr->id,
            'final_payment_date' => '2026-10-16',
            'mark_contract_completed' => true,
        ])->assertStatus(201);

        $this->assertEquals('60000.0000', $settle->json('data.total_salary_earned_npr'));
        $this->assertEquals('39600.0000', $settle->json('data.total_salary_paid_npr'));
        $this->assertEquals('19800.0000', $settle->json('data.outstanding_salary_npr'));
        $this->assertEquals('650.0000', $settle->json('data.total_tax_deducted_npr'));
        $this->assertEquals('5000.0000', $settle->json('data.festival_allowance_due_npr'));
        $this->assertEquals('24750.0000', $settle->json('data.final_payable_amount_npr'));
        $this->assertEquals('paid', $settle->json('data.status'));

        $this->actingAs($accountant, 'sanctum')->getJson('/api/v1/payroll-deposits')->assertOk()
            ->assertJsonPath('data.0.voucher_or_etds_ref', 'IRD-ETDS-2083-001')
            ->assertJsonPath('data.0.attachments', []);
        $this->actingAs($accountant, 'sanctum')->getJson('/api/v1/final-settlements')->assertOk()
            ->assertJsonPath('data.0.bank_account.id', $bankNpr->id);

        $this->assertDatabaseHas('employment_contracts', ['id' => $contractId, 'status' => 'completed']);
        $this->assertDatabaseHas('employees', ['id' => $empId, 'employment_status' => 'completed']);

        // 6. Verify all 8 report endpoints & audit trail
        foreach ([
            'employee-history',
            'monthly-expenses',
            'attendance-hours',
            'tax-deposits',
            'ssf-contributions',
            'festival-benefits',
            'outstanding-salaries',
            'contract-expiry',
        ] as $reportType) {
            $this->actingAs($accountant, 'sanctum')
                ->getJson("/api/v1/payroll-reports/{$reportType}")
                ->assertOk();
        }

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/payroll-reports/tax-deposits')
            ->assertJsonPath('data.summary.total_tax_deducted_npr', '650.00')
            ->assertJsonPath('data.summary.total_tax_deposited_npr', '600.00')
            ->assertJsonPath('data.summary.pending_etds_remittance_npr', '50.00');

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/payroll-reports/outstanding-salaries')
            ->assertJsonPath('data.total_outstanding_npr', '0.00');

        $this->assertTrue(AuditLog::where('event', 'payroll_run.approved')->exists());
        $this->assertTrue(AuditLog::where('event', 'final_settlement.created')->exists());
    }

    public function test_multi_employer_declaration_and_ssf_sst_waiver_and_configurable_slabs(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $salaryExpenseAcc = Account::where('code', '5100')->firstOrFail();
        $fy = FiscalYear::where('code', '2083/84')->firstOrFail();
        $period = FiscalPeriod::where('period_code', '2083-04')->firstOrFail();

        // Employee B with other-employer 1,500,000 income -> incremental 240,000 sits in 20% slab (4,000/mo TDS)
        $empB = Employee::create([
            'employee_code' => 'EMP-MULTI-01',
            'full_name' => 'Prakash Adhikari',
            'gender' => 'male',
            'marital_status' => 'single',
            'pan_number' => '987654321',
            'is_pan_registered' => true,
            'ssf_registration_status' => 'not_registered',
        ]);

        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/employees/{$empB->id}/tax-declarations", [
            'fiscal_year_id' => $fy->id,
            'other_employer_annual_income_npr' => 1500000,
            'other_employer_tax_deducted_npr' => 60000,
            'declaration_date' => '2026-07-17',
        ])->assertStatus(201);

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/employment-contracts', [
            'employee_id' => $empB->id,
            'employment_type' => 'part_time',
            'employment_basis' => 'monthly_salary',
            'job_title' => 'Part-time QA Reviewer',
            'start_date' => '2026-07-17',
            'working_hours_per_week' => 12,
            'working_days_per_week' => 3,
            'payment_frequency' => 'monthly',
            'monthly_gross_salary' => 20000,
            'basic_salary' => 20000,
            'salary_expense_account_id' => $salaryExpenseAcc->id,
        ])->assertStatus(201);

        // Employee C enrolled in SSF (30,000 basic + 20,000 allowance = 50,000 gross/mo -> 11% = 3,300 emp SSF, 20% = 6,000 employer SSF; 1% SST waived)
        $empC = Employee::create([
            'employee_code' => 'EMP-SSF-01',
            'full_name' => 'Ramesh Gurung',
            'gender' => 'male',
            'marital_status' => 'married',
            'pan_number' => '555666777',
            'is_pan_registered' => true,
            'ssf_number' => 'SSF-2083-77',
            'ssf_registration_status' => 'enrolled_enova',
        ]);

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/employment-contracts', [
            'employee_id' => $empC->id,
            'employment_type' => 'full_time',
            'employment_basis' => 'monthly_salary',
            'job_title' => 'Senior Backend Engineer',
            'start_date' => '2026-07-17',
            'working_hours_per_week' => 40,
            'working_days_per_week' => 5,
            'payment_frequency' => 'monthly',
            'monthly_gross_salary' => 50000,
            'basic_salary' => 30000,
            'allowance_amount' => 20000,
            'apply_ssf' => true,
            'salary_expense_account_id' => $salaryExpenseAcc->id,
        ])->assertStatus(201);

        $runRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/payroll-runs', [
            'fiscal_period_id' => $period->id,
            'run_date' => $period->end_date->toDateString(),
            'employee_ids' => [$empB->id, $empC->id],
        ])->assertStatus(201);

        $items = collect($runRes->json('data.items'))->keyBy('employee_id');

        // Multi-employer 20% slab instead of 1%
        $this->assertEquals('4000.0000', $items[$empB->id]['income_tax_tds_npr']);
        $this->assertEquals('16000.0000', $items[$empB->id]['net_salary_payable_npr']);

        // SSF enrolled: 11% of 30,000 = 3,300; 20% = 6,000; 1% SST waived -> tax = 0
        $this->assertEquals('3300.0000', $items[$empC->id]['employee_ssf_npr']);
        $this->assertEquals('6000.0000', $items[$empC->id]['employer_ssf_npr']);
        $this->assertEquals('0.0000', $items[$empC->id]['income_tax_tds_npr']);
        $this->assertEquals('46700.0000', $items[$empC->id]['net_salary_payable_npr']);

        // Verify updating FY slab / statutory config dynamically changes calculation (zero hardcoded rates)
        $slab3 = PayrollTaxSlab::where('fiscal_year_id', $fy->id)->where('slab_order', 3)->firstOrFail();
        $this->actingAs($accountant, 'sanctum')->putJson("/api/v1/payroll-tax-slabs/{$slab3->id}", [
            'rate_percent' => 25,
        ])->assertOk();

        $config = PayrollStatutoryConfig::where('fiscal_year_id', $fy->id)->firstOrFail();
        $this->actingAs($accountant, 'sanctum')->putJson("/api/v1/payroll-statutory-configs/{$config->id}", [
            'ssf_employee_rate' => 12,
        ])->assertOk();

        $run2 = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/payroll-runs', [
            'fiscal_period_id' => $period->id,
            'run_date' => $period->end_date->toDateString(),
            'employee_ids' => [$empB->id, $empC->id],
        ])->assertStatus(201);

        $items2 = collect($run2->json('data.items'))->keyBy('employee_id');
        $this->assertEquals('5000.0000', $items2[$empB->id]['income_tax_tds_npr']); // 25% of 20,000
        $this->assertEquals('3600.0000', $items2[$empC->id]['employee_ssf_npr']); // 12% of 30,000

        // Approve then reverse run2
        $run2Id = $run2->json('data.id');
        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-runs/{$run2Id}/approve")->assertOk();
        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-runs/{$run2Id}/reverse", [
            'reversal_date' => $period->end_date->toDateString(),
            'reason' => 'Test reversal check',
        ])->assertOk()->assertJsonPath('data.status', 'reversed');
    }

    public function test_rbac_blocks_viewer_from_modifying_employees_or_payroll(): void
    {
        $viewerRole = Role::where('slug', 'viewer')->firstOrFail();
        $viewer = User::create([
            'name' => 'Audit Viewer',
            'email' => 'viewer@example.test',
            'is_active' => true,
            'password' => bcrypt('Viewer@12345'),
        ]);
        $viewer->roles()->attach($viewerRole->id);
        $this->joinCompany($viewer);

        $this->actingAs($viewer, 'sanctum')->getJson('/api/v1/employees')->assertOk();
        $this->actingAs($viewer, 'sanctum')->getJson('/api/v1/payroll-runs')->assertOk();

        $this->actingAs($viewer, 'sanctum')->postJson('/api/v1/employees', [
            'full_name' => 'Unauthorized',
            'gender' => 'male',
            'marital_status' => 'single',
            'ssf_registration_status' => 'not_registered',
        ])->assertStatus(403);

        $this->actingAs($viewer, 'sanctum')->postJson('/api/v1/payroll-runs', [
            'fiscal_period_id' => 1,
            'run_date' => '2026-08-16',
        ])->assertStatus(403);
    }

    public function test_update_and_delete_unused_employment_contract(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $salaryExpenseAcc = Account::where('code', '5100')->firstOrFail();

        $emp = Employee::create([
            'employee_code' => 'EMP-EDIT-01',
            'full_name' => 'Kiran Thapa',
            'gender' => 'male',
            'marital_status' => 'single',
            'ssf_registration_status' => 'not_registered',
        ]);

        $con = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/employment-contracts', [
            'employee_id' => $emp->id,
            'employment_type' => 'part_time',
            'employment_basis' => 'time_based',
            'job_title' => 'Support Consultant',
            'start_date' => '2026-12-01',
            'end_date' => '2027-01-29',
            'working_hours_per_week' => 10,
            'working_days_per_week' => 3,
            'payment_frequency' => 'monthly',
            'monthly_gross_salary' => 20000,
            'salary_expense_account_id' => $salaryExpenseAcc->id,
        ])->assertStatus(201);

        $contractId = $con->json('data.id');

        $this->actingAs($accountant, 'sanctum')->putJson("/api/v1/employment-contracts/{$contractId}", [
            'end_date' => '2027-02-28',
            'responsibilities' => 'Hosting setup and monitoring under Enova supervision.',
        ])->assertOk()
            ->assertJsonPath('data.end_date', '2027-02-28')
            ->assertJsonPath('data.end_bs_date', '2083-11-16');

        $this->actingAs($accountant, 'sanctum')
            ->deleteJson("/api/v1/employment-contracts/{$contractId}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('employment_contracts', ['id' => $contractId]);
    }

    public function test_employer_bears_tax_gross_up_and_payment_reversal(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $salaryExpenseAcc = Account::where('code', '5100')->firstOrFail();
        $p1 = FiscalPeriod::where('period_code', '2083-08')->firstOrFail();
        $p2 = FiscalPeriod::where('period_code', '2083-09')->firstOrFail();

        $emp = Employee::create([
            'employee_code' => 'EMP-GROSSUP-01',
            'full_name' => 'Net Guaranteed Staff',
            'gender' => 'male',
            'marital_status' => 'married',
            'pan_number' => '122225925',
            'is_pan_registered' => true,
            'ssf_registration_status' => 'not_registered',
        ]);

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/employment-contracts', [
            'employee_id' => $emp->id,
            'employment_type' => 'part_time',
            'employment_basis' => 'time_based',
            'job_title' => 'Hosting Consultation',
            'start_date' => '2026-12-01',
            'end_date' => '2027-02-28',
            'working_hours_per_week' => 10,
            'working_days_per_week' => 3,
            'payment_frequency' => 'monthly',
            'monthly_gross_salary' => 20000,
            'employer_bears_tax' => true,
            'salary_expense_account_id' => $salaryExpenseAcc->id,
        ])->assertStatus(201);

        // Month 1: 20,000 Target Net -> 20,202.02 Gross, 202.02 Tax, 20,000.00 Net
        $r1 = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/payroll-runs', [
            'fiscal_period_id' => $p1->id,
            'run_date' => '2026-12-15',
            'employee_ids' => [$emp->id],
            'custom_amounts' => [['employee_id' => $emp->id, 'amount_npr' => 20000, 'employer_bears_tax' => true]],
        ])->assertStatus(201);

        $item1 = $r1->json('data.items.0');
        $this->assertEquals('20202.0200', $item1['gross_salary_npr']);
        $this->assertEquals('202.0200', $item1['income_tax_tds_npr']);
        $this->assertEquals('20000.0000', $item1['net_salary_payable_npr']);
        $this->assertTrue($item1['employer_bears_tax']);

        // Approve & pay Month 1, then reverse payment & run cleanly
        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-runs/{$r1->json('data.id')}/approve")->assertOk();
        $pay = $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-items/{$item1['id']}/pay", [
            'bank_account_id' => $bankNpr->id,
            'payment_date' => '2026-12-01',
            'amount_npr' => 20000,
            'payment_method' => 'bank_transfer',
        ])->assertStatus(201);

        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-payments/{$pay->json('data.id')}/reverse", [
            'reversal_date' => '2026-12-01',
            'reason' => 'Reversal test',
        ])->assertOk()->assertJsonPath('data.status', 'reversed');

        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-runs/{$r1->json('data.id')}/reverse", [
            'reversal_date' => '2026-12-15',
            'reason' => 'Run reversal after payment reversal',
        ])->assertOk()->assertJsonPath('data.status', 'reversed');

        // Month 2: 19,500 Target Net -> 19,696.97 Gross, 196.97 Tax, 19,500.00 Net
        $r2 = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/payroll-runs', [
            'fiscal_period_id' => $p2->id,
            'run_date' => '2027-01-13',
            'employee_ids' => [$emp->id],
            'custom_amounts' => [['employee_id' => $emp->id, 'amount_npr' => 19500, 'employer_bears_tax' => true]],
        ])->assertStatus(201);

        $this->assertEquals('19696.9700', $r2->json('data.items.0.gross_salary_npr'));
        $this->assertEquals('196.9700', $r2->json('data.items.0.income_tax_tds_npr'));
        $this->assertEquals('19500.0000', $r2->json('data.items.0.net_salary_payable_npr'));

        // Verify unified IRD Portal Filing Sheet returns 11211 e-TDS & Schedule-10 boxes cleanly
        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/payroll-runs/{$r2->json('data.id')}/approve")->assertOk();
        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/vat-reports/ird-portal-summary?vat_period=2083-09')
            ->assertOk()
            ->assertJsonPath('data.etds_rows.0.withholdee_pan', '122225925')
            ->assertJsonPath('data.etds_rows.0.revenue_code', '11211')
            ->assertJsonPath('data.etds_rows.0.payment_amount_npr', '19696.97')
            ->assertJsonPath('data.etds_rows.0.tds_amount_npr', '196.97');
    }
}

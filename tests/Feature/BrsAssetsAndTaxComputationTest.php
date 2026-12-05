<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AdvanceTaxInstallment;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Employee;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\TaxRate;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrsAssetsAndTaxComputationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_bank_reconciliation_auto_matches_flags_unexplained_credits_and_balances_brs(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();
        $bank = BankAccount::where('is_cash', false)->where('currency_code', 'NPR')->firstOrFail();
        $equityAcc = Account::where('code', '3010')->firstOrFail();
        $rentAcc = Account::where('code', '5110')->firstOrFail();
        $bankChargeAcc = Account::where('code', '5250')->firstOrFail();
        $consultRevAcc = Account::where('code', '4030')->firstOrFail();

        $fy = FiscalYear::where('code', '2083/84')->firstOrFail();
        $shrawan = FiscalPeriod::where('fiscal_year_id', $fy->id)->where('bs_month', 4)->firstOrFail();
        $d1 = $shrawan->start_date->toDateString();
        $d2 = $shrawan->start_date->addDays(4)->toDateString();
        $d3 = $shrawan->start_date->addDays(8)->toDateString();

        // 1. GL Deposit 100,000 (matched on statement) + GL Cheque 15,000 (unpresented in bank)
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/journal-entries', [
            'entry_date' => $d1,
            'description' => 'Initial Capital Deposit',
            'post_immediately' => true,
            'lines' => [
                ['account_id' => $bank->coa_account_id, 'debit_npr' => 100000, 'credit_npr' => 0],
                ['account_id' => $equityAcc->id, 'debit_npr' => 0, 'credit_npr' => 100000],
            ],
        ])->assertCreated();

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/journal-entries', [
            'entry_date' => $d2,
            'description' => 'Cheque #101 Issued for Office Rent',
            'post_immediately' => true,
            'lines' => [
                ['account_id' => $rentAcc->id, 'debit_npr' => 15000, 'credit_npr' => 0],
                ['account_id' => $bank->coa_account_id, 'debit_npr' => 0, 'credit_npr' => 15000],
            ],
        ])->assertCreated();

        // Bank statement shows: +100,000 deposit, -500 bank fee (unrecorded), +2,500 bank interest (unexplained credit)
        // Closing bank balance = 102,000; GL book balance = 85,000; unpresented cheque = 15,000
        $stmtRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/bank-statements', [
            'bank_account_id' => $bank->id,
            'from_date' => $d1,
            'to_date' => $d3,
            'opening_balance' => 0,
            'closing_balance' => 102000,
            'auto_match' => true,
            'lines' => [
                ['transaction_date' => $d1, 'reference_no' => 'DEP-01', 'description' => 'Capital Deposit', 'debit_amount' => 0, 'credit_amount' => 100000],
                ['transaction_date' => $d2, 'reference_no' => 'CHG-01', 'description' => 'SMS & Statement Fee', 'debit_amount' => 500, 'credit_amount' => 0],
                ['transaction_date' => $d3, 'reference_no' => 'INT-01', 'description' => 'Bank Interest Credit', 'debit_amount' => 0, 'credit_amount' => 2500],
            ],
        ]);

        $stmtRes->assertCreated()
            ->assertJsonPath('auto_matched_count', 1)
            ->assertJsonPath('data.brs.unpresented_cheques_npr', '15000.00')
            ->assertJsonPath('data.brs.ird_unexplained_credit_alert', true)
            ->assertJsonPath('data.brs.unmatched_statement_credits_npr', '2500.00')
            ->assertJsonPath('data.brs.is_balanced', false);

        $stmtId = (int) $stmtRes->json('data.statement.id');
        $feeLineId = (int) $stmtRes->json('data.statement.lines.1.id');
        $creditLineId = (int) $stmtRes->json('data.statement.lines.2.id');

        // Finalize MUST fail while unexplained bank credits / unmatched lines exist
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/bank-statements/{$stmtId}/finalize")
            ->assertStatus(422);

        // Adjust both unmatched bank lines
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/bank-statement-lines/{$feeLineId}/adjust", [
                'counter_account_id' => $bankChargeAcc->id,
                'explanation' => 'Monthly bank service fee',
            ])
            ->assertCreated();

        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/bank-statement-lines/{$creditLineId}/adjust", [
                'counter_account_id' => $consultRevAcc->id,
                'explanation' => 'Quarterly bank credit interest / documented inflow',
            ])
            ->assertCreated();

        // Finalize BRS now succeeds and difference is 0.00
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/bank-statements/{$stmtId}/finalize")
            ->assertOk()
            ->assertJsonPath('data.statement.status', 'reconciled')
            ->assertJsonPath('data.brs.is_balanced', true)
            ->assertJsonPath('data.brs.difference_npr', '0.00')
            ->assertJsonPath('data.brs.adjusted_bank_balance_npr', '87000.00')
            ->assertJsonPath('data.brs.adjusted_book_balance_npr', '87000.00');
    }

    public function test_fixed_assets_ita_schedule2_absorption_7_percent_repair_and_d03_tax_computation(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();
        $fy = FiscalYear::where('code', '2083/84')->firstOrFail();
        $shrawan = FiscalPeriod::where('fiscal_year_id', $fy->id)->where('bs_month', 4)->firstOrFail();
        $magh = FiscalPeriod::where('fiscal_year_id', $fy->id)->where('bs_month', 10)->firstOrFail();
        $ashadh = FiscalPeriod::where('fiscal_year_id', $fy->id)->where('bs_month', 3)->firstOrFail();

        $poolBAcc = Account::where('code', '1500')->firstOrFail();
        $bank = BankAccount::where('is_cash', false)->where('currency_code', 'NPR')->firstOrFail();
        $equityAcc = Account::where('code', '3010')->firstOrFail();
        $expAcc = Account::where('code', '5110')->firstOrFail();
        $vat0 = TaxRate::where('code', 'VAT-0-EXPORT')->firstOrFail();
        $vat13 = TaxRate::where('code', 'VAT-13')->firstOrFail();

        // Seed initial bank balance so asset acquisition JE doesn't overdraw conceptually
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/journal-entries', [
            'entry_date' => $shrawan->start_date->toDateString(),
            'description' => 'Capital Funding',
            'post_immediately' => true,
            'lines' => [
                ['account_id' => $bank->coa_account_id, 'debit_npr' => 2000000, 'credit_npr' => 0],
                ['account_id' => $equityAcc->id, 'debit_npr' => 0, 'credit_npr' => 2000000],
            ],
        ])->assertCreated();

        // 1. Register Pool B asset in Shrawan (3/3 absorbed = 600,000)
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/fixed-assets', [
            'name' => 'Dell Precision Servers',
            'tax_pool' => 'B',
            'asset_account_id' => $poolBAcc->id,
            'acquisition_date' => $shrawan->start_date->toDateString(),
            'cost_npr' => 600000,
            'salvage_value_npr' => 0,
            'useful_life_years' => 5,
            'post_acquisition_je' => true,
            'bank_account_id' => $bank->id,
        ])->assertCreated()->assertJsonPath('data.absorption_thirds', 3);

        // 2. Register Pool B asset in Magh (2/3 absorbed = 200,000; 1/3 unabsorbed = 100,000 c/f)
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/fixed-assets', [
            'name' => 'Developer Workstations',
            'tax_pool' => 'B',
            'asset_account_id' => $poolBAcc->id,
            'acquisition_date' => $magh->start_date->toDateString(),
            'cost_npr' => 300000,
            'salvage_value_npr' => 0,
            'useful_life_years' => 5,
            'post_acquisition_je' => true,
            'bank_account_id' => $bank->id,
        ])->assertCreated()->assertJsonPath('data.absorption_thirds', 2);

        // Pool B Depreciation Base = 600,000 + 200,000 = 800,000
        // Pool B Tax Dep (25%) = 200,000; Closing WDV = 600,000
        // Sec 16 7% Repair Limit = 7% of 800,000 = 56,000. Record 70,000 repair -> 56,000 allowed, 14,000 capitalized
        // Next Year Opening Base = 600,000 + 100,000 (unabsorbed) + 14,000 (excess repair) = 714,000
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/fixed-assets/pool-balance', [
            'fiscal_year_id' => $fy->id,
            'tax_pool' => 'B',
            'opening_wdv_npr' => 0,
            'unabsorbed_prior_additions_npr' => 0,
            'repair_expense_npr' => 70000,
        ])->assertOk();

        // Post Accounting Depreciation (Full year: 600k/5 + 300k/5 = 180,000)
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/fixed-assets/depreciate', [
            'fiscal_year_id' => $fy->id,
            'entry_date' => $ashadh->end_date->toDateString(),
            'fraction_of_year' => 1,
        ])->assertCreated()->assertJsonPath('data.total_accounting_dep_npr', '180000.0000');

        $sched2 = $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/fixed-assets/schedule-2?fiscal_year_id={$fy->id}")
            ->assertOk();

        $poolB = collect($sched2->json('data.pools'))->firstWhere('pool', 'B');
        $this->assertSame('800000.00', $poolB['depreciation_base_npr']);
        $this->assertSame('200000.00', $poolB['tax_depreciation_npr']);
        $this->assertSame('100000.00', $poolB['unabsorbed_additions_npr']);
        $this->assertSame('56000.00', $poolB['allowable_repair_npr']);
        $this->assertSame('14000.00', $poolB['excess_repair_capitalized_npr']);
        $this->assertSame('714000.00', $poolB['next_year_opening_base_npr']);

        // 3. Create 1 Domestic Sale (500,000) + 1 IT Export Sale (500,000) => 50% export share
        $domClient = Client::create([
            'code' => 'CL-DOM-T',
            'name' => 'Domestic Client',
            'client_type' => 'domestic',
            'pan_number' => '601111222',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);
        $expClient = Client::create([
            'code' => 'CL-EXP-T',
            'name' => 'US Tech Client',
            'client_type' => 'foreign_export',
            'country' => 'USA',
            'currency_code' => 'USD',
        ]);

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $domClient->id,
            'invoice_date' => $shrawan->start_date->toDateString(),
            'supply_type' => 'domestic_taxable',
            'currency_code' => 'NPR',
            'post_immediately' => true,
            'items' => [['description' => 'Domestic SaaS', 'quantity' => 1, 'unit_price' => 500000, 'tax_rate_id' => $vat13->id]],
        ])->assertCreated();

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $expClient->id,
            'invoice_date' => $shrawan->start_date->toDateString(),
            'supply_type' => 'export_zero_rated',
            'currency_code' => 'NPR',
            'post_immediately' => true,
            'items' => [['description' => 'Export Software Engineering', 'quantity' => 1, 'unit_price' => 500000, 'tax_rate_id' => $vat0->id]],
        ])->assertCreated();

        // Book a Sec 21 disallowed cash reimbursement (30,000 cash without PAN)
        $emp = Employee::create(['employee_code' => 'EMP-T1', 'full_name' => 'Test Staff']);
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/expense-claims', [
            'claim_type' => 'employee_reimbursement',
            'employee_id' => $emp->id,
            'claim_date' => $shrawan->start_date->toDateString(),
            'title' => 'Cash Site Work',
            'approve_immediately' => true,
            'items' => [[
                'expense_account_id' => $expAcc->id,
                'vendor_name' => 'Cash Vendor',
                'invoice_type' => 'no_bill',
                'payment_method_by_claimant' => 'cash',
                'description' => 'Unbilled Cash Work',
                'subtotal_npr' => 30000,
            ]],
        ])->assertCreated();

        // Record Sec 94 Advance Tax Payment of 20,000
        $this->actingAs($accountant, 'sanctum')->getJson("/api/v1/advance-tax-installments?fiscal_year_id={$fy->id}")->assertOk();
        $inst1 = AdvanceTaxInstallment::where('fiscal_year_id', $fy->id)->where('installment_number', 1)->firstOrFail();
        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/advance-tax-installments/{$inst1->id}/pay", [
            'bank_account_id' => $bank->id,
            'payment_date' => $magh->start_date->toDateString(),
            'amount_npr' => 20000,
            'voucher_no' => 'ADV-2083-1',
        ])->assertOk();

        // Compute & Finalize D-03 with 50% IT Export Concession + 120,000 donation (capped at 5% ATI)
        // Accounting Revenue = 1,000,000; Expenses = 180,000 (5200) + 30,000 (5110) = 210,000 -> PBT = 790,000
        // + Add backs: 180,000 (5200) + 30,000 (Sec 21 cash/no-PAN) = 210,000
        // - Less: 200,000 (Schedule 2 Tax Dep) + 56,000 (Sec 16 allowable repair) = 256,000
        // ATI = 790,000 + 210,000 - 256,000 = 744,000
        // Sec 12 Donation Cap = min(120,000, 100,000, 5% of 744,000 = 37,200) = 37,200
        // Net Taxable Income = 744,000 - 37,200 = 706,800
        // 50% Domestic (353,400 @ 25% = 88,350) + 50% IT Export (353,400 @ 12.5% = 44,175) = 132,525 Tax Liability
        // Less Advance Tax 20,000 -> Net Tax Payable = 112,525
        $d03Res = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/tax-computation', [
            'fiscal_year_id' => $fy->id,
            'corporate_tax_rate_percent' => 25,
            'it_export_concession_percent' => 50,
            'donation_amount_npr' => 120000,
            'finalize' => true,
            'post_provision_je' => true,
            'provision_date' => $ashadh->end_date->toDateString(),
        ]);

        $d03Res->assertOk()
            ->assertJsonPath('data.accounting_summary.accounting_net_profit_before_tax_npr', '790000.00')
            ->assertJsonPath('data.add_backs.sec21_reimbursement_disallowed_npr', '30000.00')
            ->assertJsonPath('data.deductions.schedule2_tax_depreciation_npr', '200000.00')
            ->assertJsonPath('data.deductions.sec16_allowable_repairs_npr', '56000.00')
            ->assertJsonPath('data.deductions.adjusted_taxable_income_npr', '744000.00')
            ->assertJsonPath('data.deductions.sec12_donation_allowable_npr', '37200.00')
            ->assertJsonPath('data.tax_calculation.net_taxable_income_npr', '706800.00')
            ->assertJsonPath('data.tax_calculation.total_tax_liability_npr', '132525.00')
            ->assertJsonPath('data.tax_credits.sec94_advance_tax_paid_npr', '20000.00')
            ->assertJsonPath('data.tax_credits.net_tax_payable_npr', '112525.00')
            ->assertJsonPath('record.status', 'finalized');

        $this->assertNotNull($d03Res->json('record.provision_journal_entry_id'));
    }

    public function test_payroll_seeder_provides_statutory_slabs_for_fy_2082_83_and_2083_84(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();
        $fy82 = FiscalYear::where('code', '2082/83')->firstOrFail();
        $fy83 = FiscalYear::where('code', '2083/84')->firstOrFail();

        $res82 = $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/payroll-tax-slabs?fiscal_year_id={$fy82->id}")
            ->assertOk();
        $this->assertCount(6, $res82->json('data'));
        $this->assertSame('500000.0000', $res82->json('data.0.max_amount'));
        $this->assertSame('39.0000', $res82->json('data.5.rate_percent'));

        $res83 = $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/payroll-tax-slabs?fiscal_year_id={$fy83->id}")
            ->assertOk();
        $this->assertCount(5, $res83->json('data'));
        $this->assertSame('1000000.0000', $res83->json('data.0.max_amount'));
        $this->assertSame('29.0000', $res83->json('data.4.rate_percent'));
    }
}

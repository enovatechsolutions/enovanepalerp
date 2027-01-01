<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AttendanceLog;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Employee;
use App\Models\EmployeeTaxDeclaration;
use App\Models\FinalSettlement;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PayrollItem;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryDeposit;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CorporateTaxComputationService;
use App\Services\NepalVatReportService;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StatutoryTaxFiguresTest extends TestCase
{
    use RefreshDatabase;

    private const DATE_IN_FY_2082 = '2026-01-20';

    private const DATE_IN_FY_2083 = '2026-11-30';

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->accountant = User::where('email', 'accounts@example.test')->firstOrFail();
    }

    #[DataProvider('donationCapsByFiscalYear')]
    public function test_d03_donation_cap_follows_the_fiscal_year(int $startBsYear, string $saleDate, string $expectedCap): void
    {
        $this->postInvoice($this->createClient('CL-DON'), $saleDate, 'domestic_taxable', 10000000);

        $deductions = $this->computeD03($startBsYear, ['donation_amount_npr' => '350000'])['deductions'];

        $this->assertSame($expectedCap, $deductions['sec12_donation_cap_npr']);
        $this->assertSame($expectedCap, $deductions['sec12_donation_allowable_npr']);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function donationCapsByFiscalYear(): array
    {
        return [
            'FY 2082/83 allows NPR 1 lakh' => [2082, self::DATE_IN_FY_2082, '100000.00'],
            'FY 2083/84 allows NPR 3 lakh' => [2083, self::DATE_IN_FY_2083, '300000.00'],
        ];
    }

    #[DataProvider('itExportConcessionsByFiscalYear')]
    public function test_d03_gives_the_it_export_concession_only_to_a_company_that_claims_it(int $startBsYear, string $saleDate, string $allowedPercent, string $taxWhenClaimed): void
    {
        $this->postInvoice($this->createClient('CL-EXP'), $saleDate, 'export_zero_rated', 1000000);

        $unclaimed = $this->computeD03($startBsYear)['tax_calculation'];
        $this->assertSame(['0.00', '250000.00'], [$unclaimed['it_export_concession_percent'], $unclaimed['total_tax_liability_npr']]);
        $this->assertSame($allowedPercent, $unclaimed['it_export_concession_allowed_percent']);

        $this->api('POST', '/tax-computation', [
            'fiscal_year_id' => FiscalYear::where('start_bs_year', $startBsYear)->firstOrFail()->id,
            'corporate_tax_rate_percent' => 25,
            'it_export_concession_percent' => $allowedPercent,
        ])->assertOk();
        $claimed = $this->computeD03($startBsYear)['tax_calculation'];
        $this->assertSame([$allowedPercent, $taxWhenClaimed], [$claimed['it_export_concession_percent'], $claimed['total_tax_liability_npr']]);
    }

    /**
     * @return array<string, array{int, string, string, string}>
     */
    public static function itExportConcessionsByFiscalYear(): array
    {
        return [
            'FY 2082/83' => [2082, self::DATE_IN_FY_2082, '75.00', '62500.00'],
            'FY 2083/84' => [2083, self::DATE_IN_FY_2083, '50.00', '125000.00'],
        ];
    }

    public function test_d03_export_income_is_net_of_export_credit_notes(): void
    {
        $this->postInvoice($this->createClient('CL-DOM'), self::DATE_IN_FY_2083, 'domestic_taxable', 10000000);
        $export = $this->postInvoice($this->createClient('CL-EXP'), self::DATE_IN_FY_2083, 'export_zero_rated', 1000000);
        $this->postCreditNote($export, 1000000);

        $computation = $this->computeD03(2083);

        $this->assertSame('0.00', $computation['accounting_summary']['export_revenue_npr']);
        $this->assertSame('2500000.00', $computation['tax_calculation']['total_tax_liability_npr']);
    }

    #[DataProvider('cashPaymentsByFiscalYear')]
    public function test_d03_adds_back_cash_payments_above_the_limit_of_the_fiscal_year(
        int $startBsYear,
        string $date,
        int $amount,
        string $expectedAddBack,
    ): void {
        $this->payVendorInCash($date, $amount);
        $this->claimCashExpense($date, $amount);

        $addBacks = $this->computeD03($startBsYear)['add_backs'];

        $this->assertSame($expectedAddBack, $addBacks['sec21_cash_vendor_payments_over_25k_npr']);
        $this->assertSame($expectedAddBack, $addBacks['sec21_reimbursement_disallowed_npr']);
    }

    /**
     * @return array<string, array{int, string, int, string}>
     */
    public static function cashPaymentsByFiscalYear(): array
    {
        return [
            'FY 2082/83 allows 30,000' => [2082, self::DATE_IN_FY_2082, 30000, '0.00'],
            'FY 2082/83 disallows 60,000' => [2082, self::DATE_IN_FY_2082, 60000, '60000.00'],
            'FY 2083/84 disallows 30,000' => [2083, self::DATE_IN_FY_2083, 30000, '30000.00'],
        ];
    }

    public function test_cash_payment_warning_uses_the_limit_of_the_payment_date(): void
    {
        $this->assertNull($this->payVendorInCash(self::DATE_IN_FY_2082, 30000)->json('compliance_warning'));
        $this->assertStringContainsString(
            'NPR 50,000',
            (string) $this->payVendorInCash(self::DATE_IN_FY_2082, 60000)->json('compliance_warning'),
        );
        $this->assertStringContainsString(
            'NPR 25,000',
            (string) $this->payVendorInCash(self::DATE_IN_FY_2083, 30000)->json('compliance_warning'),
        );
    }

    public function test_cash_salary_warning_uses_the_limit_of_the_payment_date(): void
    {
        $payrollRun = $this->generatePayroll($this->createEmployeeWithContract(), '2083-04');
        $this->approvePayroll($payrollRun);
        $payInCash = fn (string $date): ?string => $this->api('POST', "/payroll-items/{$payrollRun->json('data.items.0.id')}/pay", [
            'bank_account_id' => BankAccount::where('currency_code', 'NPR')->firstOrFail()->id,
            'payment_date' => $date,
            'amount_npr' => 30000,
            'payment_method' => 'cash',
        ])->assertCreated()->json('compliance_warning');

        $this->assertNull($payInCash(self::DATE_IN_FY_2082));
        $this->assertStringContainsString('NPR 25,000', (string) $payInCash(self::DATE_IN_FY_2083));
    }

    public function test_full_year_salary_tax_with_festival_allowance_equals_the_tax_due_for_the_year(): void
    {
        $employee = $this->createEmployeeWithContract();
        $periods = FiscalPeriod::whereRelation('fiscalYear', 'start_bs_year', 2083)->orderBy('sequence')->get();

        foreach ($periods as $period) {
            $this->approvePayroll($this->generatePayroll($employee, $period->period_code, includeFestival: $period->bs_month === 6));
        }

        $items = PayrollItem::where('employee_id', $employee->id)->orderBy('id')->get();

        // 1,300,000 for the year: 1% of 1,000,000 + 10% of 300,000
        $this->assertSame('1300000.00', Money::sum($items->pluck('gross_salary_npr')->all()));
        $this->assertSame('40000.00', Money::sum($items->pluck('income_tax_tds_npr')->all()));
        $this->assertSame(['2500.0000', '2500.0000', '3500.0000'], $items->take(3)->pluck('income_tax_tds_npr')->all());

        $heads = $periods->map(fn (FiscalPeriod $period) => $this->assessedByRevenueHead($period->period_code));
        $this->assertSame('10000.00', Money::sum($heads->pluck('11211')->all()));
        $this->assertSame('30000.00', Money::sum($heads->pluck('11112')->all()));
    }

    public function test_overtime_is_taxed_once_and_not_as_twelve_months_of_overtime(): void
    {
        $employee = $this->createEmployeeWithContract();
        $contractId = $employee->contracts()->value('id');
        $firstDay = FiscalPeriod::where('period_code', '2083-04')->firstOrFail()->start_date->toDateString();

        $this->api('POST', '/attendance', ['entries' => [[
            'employee_id' => $employee->id,
            'employment_contract_id' => $contractId,
            'work_date' => $firstDay,
            'hours_worked' => 8,
            'overtime_hours' => 4,
            'status' => 'present',
        ]]])->assertCreated();
        $this->api('POST', '/attendance/approve', [
            'attendance_log_ids' => AttendanceLog::where('employee_id', $employee->id)->pluck('id')->all(),
            'decision' => 'approved',
        ])->assertOk();

        $item = $this->generatePayroll($employee, '2083-04')->json('data.items.0');

        $this->assertTrue(Money::gt($item['overtime_pay_npr'], '0'));
        $this->assertSame(
            Money::add('1200000', $item['overtime_pay_npr'], 4),
            $item['annualized_taxable_income_npr'],
        );
    }

    public function test_employee_joining_mid_year_is_taxed_on_the_months_left_in_the_year(): void
    {
        $employee = $this->createEmployeeWithContract(['start_date' => '2027-01-14']);

        $item = $this->generatePayroll($employee, '2083-10')->json('data.items.0');

        // Magh to Ashadh is six months: 600,000 at 1% = 6,000 for the year
        $this->assertSame('600000.0000', $item['annualized_taxable_income_npr']);
        $this->assertSame('1000.0000', $item['income_tax_tds_npr']);
    }

    public function test_first_payroll_run_mid_year_counts_earlier_months_of_the_contract(): void
    {
        $employee = $this->createEmployeeWithContract();

        $item = $this->generatePayroll($employee, '2083-08')->json('data.items.0');

        $this->assertSame('1200000.0000', $item['annualized_taxable_income_npr']);
        $this->assertSame('2500.0000', $item['income_tax_tds_npr']);
    }

    public function test_employer_borne_tax_still_reaches_the_net_target_in_a_festival_month(): void
    {
        $employee = $this->createEmployeeWithContract(['employer_bears_tax' => true]);
        $this->approvePayroll($this->generatePayroll($employee, '2083-04'));

        $item = $this->generatePayroll($employee, '2083-06', includeFestival: true)->json('data.items.0');

        $this->assertSame('200000.0000', $item['net_salary_payable_npr']);
        $this->assertTrue(Money::lt($item['income_tax_tds_npr'], '5000'));
    }

    public function test_retirement_deduction_is_limited_to_five_lakh(): void
    {
        $employee = $this->createEmployeeWithContract([
            'monthly_gross_salary' => 500000,
            'basic_salary' => 500000,
            'apply_ssf' => true,
        ]);

        $item = $this->generatePayroll($employee, '2083-04')->json('data.items.0');

        // Employee SSF is 660,000 for the year, of which 500,000 is deductible
        $this->assertSame('5500000.0000', $item['annualized_taxable_income_npr']);
    }

    public function test_declared_deductions_are_limited_to_one_third_of_income_and_the_insurance_cap(): void
    {
        $employee = $this->createEmployeeWithContract();
        EmployeeTaxDeclaration::create([
            'employee_id' => $employee->id,
            'fiscal_year_id' => FiscalYear::where('start_bs_year', 2083)->firstOrFail()->id,
            'approved_retirement_deduction_npr' => '450000',
            'life_insurance_deduction_npr' => '100000',
            'declaration_date' => '2026-07-17',
        ]);

        $item = $this->generatePayroll($employee, '2083-04')->json('data.items.0');

        // 1,200,000 less one third (400,000) less life insurance (40,000)
        $this->assertSame('760000.0000', $item['annualized_taxable_income_npr']);
    }

    public function test_final_settlement_withholds_tax_on_festival_allowance_and_leave_encashment(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-10-16']);
        foreach (['2083-04', '2083-05', '2083-06'] as $periodCode) {
            $this->approvePayroll($this->generatePayroll($employee, $periodCode));
        }

        $settlement = $this->settle($employee, '2026-10-16', ['leave_encashment_npr' => 1000000]);

        // Year: 300,000 salary + 25,000 festival + 1,000,000 leave = 1,325,000, taxed 10,000 + 32,500; 3,000 already withheld
        $this->assertSame('25000.0000', $settlement->json('data.festival_allowance_due_npr'));
        $this->assertSame('39500.0000', $settlement->json('data.benefits_tax_npr'));
        $this->assertSame('42500.0000', $settlement->json('data.total_tax_deducted_npr'));
        $this->assertSame('1282500.0000', $settlement->json('data.final_payable_amount_npr'));
        $this->assertSame(
            ['5100' => '1025000.00', '2300' => '-985500.00', '2310' => '-39500.00'],
            $this->journalBalances($settlement->json('data.journal_entry_id')),
        );
    }

    public function test_final_settlement_tax_reaches_the_etds_sheet_and_the_deposit_report(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-10-16']);
        foreach (['2083-04', '2083-05', '2083-06'] as $periodCode) {
            $this->approvePayroll($this->generatePayroll($employee, $periodCode));
        }
        $this->settle($employee, '2026-10-16', ['leave_encashment_npr' => 1000000]);

        // Ashwin payroll withheld 1,000 of 1% tax; the settlement adds the other 7,000 of it and 32,500 above the first slab
        $assessed = $this->assessedByRevenueHead('2083-06');
        $this->assertSame('8000.00', $assessed['11211']);
        $this->assertSame('32500.00', $assessed['11112']);
        $this->assertSame(
            '42500.00',
            $this->api('GET', '/payroll-reports/tax-deposits')->json('data.summary.total_tax_deducted_npr'),
        );
    }

    public function test_final_settlement_withholds_nothing_when_earlier_months_already_cover_the_tax(): void
    {
        $employee = $this->createEmployeeWithContract();
        $this->approvePayroll($this->generatePayroll($employee, '2083-04'));
        $this->approvePayroll($this->generatePayroll($employee, '2083-05'));

        $settlement = $this->settle($employee, '2026-09-16');

        // 216,666.67 for the year at 1% is less than the 5,000 withheld while a full year was expected
        $this->assertSame('0.0000', $settlement->json('data.benefits_tax_npr'));
        $this->assertSame('211666.6700', $settlement->json('data.final_payable_amount_npr'));
    }

    #[DataProvider('settlementDatesForUnrecordedMonths')]
    public function test_final_settlement_counts_contract_months_without_payroll(string $settlementDate): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-10-16']);
        $this->approvePayroll($this->generatePayroll($employee, '2083-06'));

        $settlement = $this->settle($employee, $settlementDate, ['leave_encashment_npr' => 1000000]);

        // Same year as above: 42,500, less 1,000 withheld and 2,000 taken as withheld for the two months without payroll
        $this->assertSame('39500.0000', $settlement->json('data.benefits_tax_npr'));
    }

    public static function settlementDatesForUnrecordedMonths(): array
    {
        return [
            'on the last day of the contract' => ['2026-10-16'],
            'in the month after the contract' => ['2026-11-01'],
        ];
    }

    public function test_final_settlement_is_blocked_until_the_last_months_payroll_is_approved(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-10-16']);
        $this->approvePayroll($this->generatePayroll($employee, '2083-04'));
        $this->approvePayroll($this->generatePayroll($employee, '2083-05'));

        $withoutPayroll = $this->requestSettlement($employee, '2026-10-16', ['mark_contract_completed' => true])->assertUnprocessable();
        $this->assertStringContainsString('no approved payroll for 2083-06', $withoutPayroll->json('message'));

        $lastMonth = $this->generatePayroll($employee, '2083-06');
        $withDraft = $this->requestSettlement($employee, '2026-10-16', ['mark_contract_completed' => true])->assertUnprocessable();
        $this->assertStringContainsString($lastMonth->json('data.payroll_number'), $withDraft->json('message'));

        $this->assertDatabaseCount('final_settlements', 0);
        $this->assertDatabaseHas('employment_contracts', ['employee_id' => $employee->id, 'status' => 'active']);

        $this->approvePayroll($lastMonth);
        $this->assertSame('297000.0000', $this->settle($employee, '2026-10-16')->json('data.outstanding_salary_npr'));
    }

    #[DataProvider('settlementsMissingPayroll')]
    public function test_final_settlement_needs_payroll_up_to_the_end_of_employment(?string $contractEnd, string $settlementDate, string $missingMonths): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => $contractEnd]);
        $this->approvePayroll($this->generatePayroll($employee, '2083-04'));

        $response = $this->requestSettlement($employee, $settlementDate)->assertUnprocessable();

        $this->assertStringContainsString("no approved payroll for {$missingMonths}.", $response->json('message'));
    }

    public static function settlementsMissingPayroll(): array
    {
        return [
            'settled months after the contract ended' => ['2026-10-16', '2026-12-20', '2083-05, 2083-06'],
            'left before the contract ended' => ['2026-10-16', '2026-09-10', '2083-05'],
            'contract without an end date' => [null, '2026-09-10', '2083-05'],
        ];
    }

    public function test_final_settlement_is_blocked_by_an_earlier_month_without_approved_payroll(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-10-16']);
        $this->approvePayroll($this->generatePayroll($employee, '2083-04'));
        $this->approvePayroll($this->generatePayroll($employee, '2083-06'));

        $withoutPayroll = $this->requestSettlement($employee, '2026-10-16')->assertUnprocessable();
        $this->assertStringContainsString('no approved payroll for 2083-05.', $withoutPayroll->json('message'));

        $earlierMonth = $this->generatePayroll($employee, '2083-05');
        $withDraft = $this->requestSettlement($employee, '2026-10-16')->assertUnprocessable();
        $this->assertStringContainsString("2083-05 (draft {$earlierMonth->json('data.payroll_number')})", $withDraft->json('message'));

        $this->approvePayroll($earlierMonth);
        $this->assertSame('300000.0000', $this->settle($employee, '2026-10-16')->json('data.total_salary_earned_npr'));
    }

    public function test_final_settlement_is_blocked_by_a_first_month_missed_while_others_were_on_payroll(): void
    {
        $colleague = Employee::create(['employee_code' => 'EMP-OTHER', 'full_name' => 'Colleague', 'gender' => 'male', 'marital_status' => 'single']);
        $this->createContract($colleague);
        $this->approvePayroll($this->generatePayroll($colleague, '2083-04'));
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-09-16']);
        $this->approvePayroll($this->generatePayroll($employee, '2083-05'));

        $response = $this->requestSettlement($employee, '2026-09-16')->assertUnprocessable();

        $this->assertStringContainsString('no approved payroll for 2083-04.', $response->json('message'));
    }

    public function test_final_settlement_is_blocked_by_a_draft_older_than_the_first_approved_payroll(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-09-16']);
        $draft = $this->generatePayroll($employee, '2083-04');
        $this->approvePayroll($this->generatePayroll($employee, '2083-05'));

        $response = $this->requestSettlement($employee, '2026-09-16')->assertUnprocessable();

        $this->assertStringContainsString("2083-04 (draft {$draft->json('data.payroll_number')})", $response->json('message'));
    }

    #[DataProvider('whoBearsTheTax')]
    public function test_unpaid_month_is_approved_without_a_journal_and_allows_the_final_settlement(bool $employerBearsTax): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-09-16', 'employer_bears_tax' => $employerBearsTax]);
        $this->approvePayroll($this->generatePayroll($employee, '2083-04'));
        $unpaidMonth = $this->generatePayroll($employee, '2083-05', customAmount: 0);

        $this->approvePayroll($unpaidMonth);

        $this->assertDatabaseHas('payroll_runs', [
            'id' => $unpaidMonth->json('data.id'),
            'status' => 'approved',
            'total_gross_npr' => 0,
            'journal_entry_id' => null,
        ]);
        $this->settle($employee, '2026-09-16');
    }

    public static function whoBearsTheTax(): array
    {
        return ['employee' => [false], 'employer' => [true]];
    }

    public function test_unpaid_employee_does_not_stop_the_payroll_of_the_others(): void
    {
        $employee = $this->createEmployeeWithContract();
        $colleague = Employee::create(['employee_code' => 'EMP-OTHER', 'full_name' => 'Colleague', 'gender' => 'male', 'marital_status' => 'single']);
        $this->createContract($colleague);
        $period = FiscalPeriod::where('period_code', '2083-04')->firstOrFail();
        $payrollRun = $this->api('POST', '/payroll-runs', [
            'fiscal_period_id' => $period->id,
            'run_date' => $period->end_date->toDateString(),
            'custom_amounts' => [['employee_id' => $employee->id, 'amount_npr' => 0]],
        ])->assertCreated();

        $this->approvePayroll($payrollRun);

        $journalEntryId = PayrollRun::findOrFail($payrollRun->json('data.id'))->journal_entry_id;
        $this->assertSame(
            ['5100' => '100000.00', '2300' => '-97500.00', '2310' => '-2500.00'],
            $this->journalBalances($journalEntryId),
        );
    }

    #[DataProvider('settlementPaymentModes')]
    public function test_payroll_in_a_final_settlement_cannot_be_reversed(bool $paidAtOnce): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-09-16']);
        $earlierMonth = $this->generatePayroll($employee, '2083-04');
        $this->approvePayroll($earlierMonth);
        $this->approvePayroll($this->generatePayroll($employee, '2083-05'));
        $settlement = $this->settle($employee, '2026-09-16', $paidAtOnce
            ? ['bank_account_id' => BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail()->id]
            : []);

        $response = $this->reversePayroll($earlierMonth)->assertUnprocessable();

        $this->assertStringContainsString($settlement->json('data.settlement_number'), $response->json('message'));
        $this->assertDatabaseHas('payroll_runs', ['id' => $earlierMonth->json('data.id'), 'status' => 'approved']);
    }

    public static function settlementPaymentModes(): array
    {
        return ['accrued only' => [false], 'paid at once' => [true]];
    }

    public function test_payroll_journal_entries_cannot_be_reversed_from_the_journals_page(): void
    {
        $bankAccountId = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail()->id;
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-09-16']);
        $firstMonth = $this->generatePayroll($employee, '2083-04');
        $this->approvePayroll($firstMonth);
        $this->approvePayroll($this->generatePayroll($employee, '2083-05'));
        $this->api('POST', "/payroll-items/{$firstMonth->json('data.items.0.id')}/pay", [
            'bank_account_id' => $bankAccountId,
            'payment_date' => '2026-08-16',
            'amount_npr' => $firstMonth->json('data.items.0.net_salary_payable_npr'),
            'payment_method' => 'bank_transfer',
        ])->assertCreated();
        $this->api('POST', '/payroll-deposits', [
            'bs_period' => '2083-04',
            'deposit_type' => 'income_tax_tds',
            'amount_npr' => 1000,
            'deposit_date' => '2026-08-16',
            'bank_account_id' => $bankAccountId,
            'voucher_or_etds_ref' => 'ETDS-1',
        ])->assertCreated();
        $this->settle($employee, '2026-09-16', ['bank_account_id' => $bankAccountId]);

        $entries = JournalEntry::whereNotNull('source_type')->get();
        $this->assertEqualsCanonicalizing(
            [PayrollRun::class, PayrollRun::class, PayrollPayment::class, PayrollStatutoryDeposit::class, FinalSettlement::class, FinalSettlement::class],
            $entries->pluck('source_type')->all(),
        );
        foreach ($entries as $entry) {
            $this->assertPayrollEntryIsNotReversible($entry);
        }
    }

    public function test_reversal_of_a_payroll_cannot_be_undone_from_the_journals_page(): void
    {
        $payrollRun = $this->generatePayroll($this->createEmployeeWithContract(), '2083-04');
        $this->approvePayroll($payrollRun);
        $this->reversePayroll($payrollRun)->assertOk();

        $this->assertPayrollEntryIsNotReversible(JournalEntry::whereNotNull('reverses_entry_id')->sole());
    }

    public function test_journal_entries_outside_payroll_stay_reversible(): void
    {
        $entry = $this->api('POST', '/journal-entries', [
            'entry_date' => '2026-08-16',
            'description' => 'Bank charge',
            'post_immediately' => true,
            'lines' => [
                ['account_id' => Account::where('code', '5120')->firstOrFail()->id, 'debit_npr' => 100, 'credit_npr' => 0],
                ['account_id' => Account::where('code', '1020')->firstOrFail()->id, 'debit_npr' => 0, 'credit_npr' => 100],
            ],
        ])->assertCreated();

        $this->api('GET', "/journal-entries/{$entry->json('data.id')}")->assertJsonPath('data.corrected_elsewhere', null);
        $this->reverseJournalEntry($entry->json('data.id'))->assertCreated();
    }

    public function test_payroll_approved_after_the_final_settlement_can_be_reversed(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-08-16']);
        $this->approvePayroll($this->generatePayroll($employee, '2083-04'));
        $this->settle($employee, '2026-08-16');
        $this->travel(1)->minutes();
        $laterRun = $this->generatePayroll($employee, '2083-04');
        $this->approvePayroll($laterRun);

        $this->reversePayroll($laterRun)->assertOk();
    }

    public function test_final_settlement_does_not_accept_a_reversed_payroll_for_the_last_month(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-08-16']);
        $payrollRun = $this->generatePayroll($employee, '2083-04');
        $this->approvePayroll($payrollRun);
        $this->reversePayroll($payrollRun)->assertOk();

        $this->requestSettlement($employee, '2026-08-16')->assertUnprocessable();
    }

    public function test_final_settlement_tax_is_added_on_top_when_the_employer_bears_it(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-10-16', 'employer_bears_tax' => true]);
        foreach (['2083-04', '2083-05', '2083-06'] as $periodCode) {
            $this->approvePayroll($this->generatePayroll($employee, $periodCode));
        }

        $settlement = $this->settle($employee, '2026-10-16');

        // 25,000 is paid in full, so 25,252.53 is the income and 1% of it the tax
        $this->assertSame('325000.0000', $settlement->json('data.final_payable_amount_npr'));
        $this->assertSame(
            ['5100' => '25252.53', '2300' => '-25000.00', '2310' => '-252.53'],
            $this->journalBalances($settlement->json('data.journal_entry_id')),
        );
    }

    public function test_final_settlement_never_withholds_more_than_the_benefits(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-10-16']);
        foreach (['2083-04', '2083-05', '2083-06'] as $periodCode) {
            $this->approvePayroll($this->generatePayroll($employee, $periodCode));
        }
        EmployeeTaxDeclaration::create([
            'employee_id' => $employee->id,
            'fiscal_year_id' => FiscalYear::where('start_bs_year', 2083)->firstOrFail()->id,
            'other_employer_annual_income_npr' => '3000000',
            'declaration_date' => '2026-10-16',
        ]);

        $settlement = $this->settle($employee, '2026-10-16');

        $this->assertSame('25000.0000', $settlement->json('data.benefits_tax_npr'));
        $this->assertSame('297000.0000', $settlement->json('data.final_payable_amount_npr'));
    }

    public function test_payroll_after_a_final_settlement_counts_its_benefits_and_tax(): void
    {
        $employee = $this->createEmployeeWithContract(['end_date' => '2026-10-16']);
        foreach (['2083-04', '2083-05', '2083-06'] as $periodCode) {
            $this->approvePayroll($this->generatePayroll($employee, $periodCode));
        }
        $this->settle($employee, '2026-10-16');
        $this->createContract($employee, ['start_date' => '2026-10-17']);

        $item = $this->generatePayroll($employee, '2083-07')->json('data.items.0');

        // 300,000 + 25,000 settled + 9 x 100,000 = 1,225,000, taxed 32,500; 3,250 withheld so far, 9 months left
        $this->assertSame('1225000.0000', $item['annualized_taxable_income_npr']);
        $this->assertSame('3250.0000', $item['income_tax_tds_npr']);
    }

    public function test_d03_saved_again_from_its_own_figures_counts_research_expense_once(): void
    {
        $fiscalYearId = FiscalYear::where('start_bs_year', 2083)->firstOrFail()->id;
        $save = fn (string $pollution, string $research): TestResponse => $this->api('POST', '/tax-computation', [
            'fiscal_year_id' => $fiscalYearId,
            'corporate_tax_rate_percent' => 25,
            'it_export_concession_percent' => 50,
            'pollution_control_expense_npr' => $pollution,
            'rd_expense_npr' => $research,
        ])->assertSuccessful();
        $save('100000', '50000');

        $reloaded = $this->api('GET', "/tax-computation?fiscal_year_id={$fiscalYearId}")->assertOk()->json('data.deductions');

        $this->assertSame('100000.00', $reloaded['sec17_pollution_actual_npr']);
        $this->assertSame('50000.00', $reloaded['sec18_rd_actual_npr']);
        $this->assertSame(
            '150000.00',
            $save($reloaded['sec17_pollution_actual_npr'], $reloaded['sec18_rd_actual_npr'])->json('data.deductions.sec17_18_actual_npr'),
        );
    }

    public function test_etds_rows_split_salary_tax_between_social_security_and_remuneration_tax(): void
    {
        $employee = $this->createEmployeeWithContract();
        $this->approvePayroll($this->generatePayroll($employee, '2083-05'));

        $rows = collect($this->api('GET', '/vat-reports/ird-portal-summary?vat_period=2083-05')->assertOk()->json('data.etds_rows'))
            ->map(fn (array $row) => [$row['revenue_code'], $row['payment_amount_npr'], $row['tds_amount_npr']]);

        $this->assertSame([
            ['11211', '83333.33', '833.33'],
            ['11112', '16666.67', '1666.67'],
        ], $rows->all());
    }

    public function test_credit_notes_reduce_export_and_exempt_sales_in_the_register_and_annex_13(): void
    {
        $client = $this->createClient('CL-CN');
        foreach (['export_zero_rated', 'exempt'] as $supplyType) {
            $this->postCreditNote($this->postInvoice($client, self::DATE_IN_FY_2083, $supplyType, 100000), 40000);
        }

        $totals = app(NepalVatReportService::class)->schedule9SalesRegister('2083-08')['totals'];
        $this->assertSame('60000.00', $totals['zero_rated_export_npr']);
        $this->assertSame('60000.00', $totals['exempt_sales_npr']);
        $this->assertSame('120000.00', $totals['total_sales_npr']);

        $annexRow = $this->annex13()['customers'][0];
        $this->assertSame('120000.00', $annexRow['exempt_or_zero_npr']);
        $this->assertSame('120000.00', $annexRow['total_transaction_npr']);
    }

    public function test_debit_notes_reduce_exempt_purchases_in_the_register_and_annex_13(): void
    {
        $vendor = $this->createVendor();
        $exemptRateId = TaxRate::where('tax_type', TaxRate::TYPE_VAT_EXEMPT)->firstOrFail()->id;
        $billId = $this->postBill($vendor, self::DATE_IN_FY_2083, ['unit_price' => 50000, 'tax_rate_id' => $exemptRateId]);
        $this->postDebitNote($billId, ['unit_price' => 20000, 'tax_rate_id' => $exemptRateId]);

        $totals = app(NepalVatReportService::class)->schedule8PurchaseRegister('2083-08')['totals'];
        $this->assertSame('30000.00', $totals['exempt_purchase_npr']);
        $this->assertSame('30000.00', $totals['total_purchase_npr']);

        $annexRow = $this->annex13()['suppliers'][0];
        $this->assertSame('30000.00', $annexRow['exempt_or_zero_npr']);
        $this->assertSame('30000.00', $annexRow['total_transaction_npr']);
    }

    public function test_annex_13_removes_non_claimable_vat_of_debit_notes(): void
    {
        $nonClaimable = ['unit_price' => 10000, 'vat_claimability' => 'none'];
        $billId = $this->postBill($this->createVendor(), self::DATE_IN_FY_2083, $nonClaimable);
        $this->postDebitNote($billId, $nonClaimable);

        $this->assertSame([], $this->annex13()['suppliers']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->actingAs($this->accountant, 'sanctum')->json($method, "/api/v1{$path}", $data);
    }

    /**
     * @param  array<string, mixed>|null  $overrides
     * @return array<string, mixed>
     */
    private function computeD03(int $startBsYear, ?array $overrides = null): array
    {
        $fiscalYearId = FiscalYear::where('start_bs_year', $startBsYear)->firstOrFail()->id;

        return app(CorporateTaxComputationService::class)->compute($fiscalYearId, $overrides);
    }

    /**
     * @return array{customers: array<int, array<string, mixed>>, suppliers: array<int, array<string, mixed>>}
     */
    private function annex13(): array
    {
        $fiscalYearId = FiscalYear::where('start_bs_year', 2083)->firstOrFail()->id;

        return $this->api('GET', "/reports/annex-13?fiscal_year_id={$fiscalYearId}")->assertOk()->json('data');
    }

    /**
     * @return array<string, string>
     */
    private function assessedByRevenueHead(string $vatPeriod): array
    {
        return collect($this->api('GET', "/vat-reports/ird-portal-summary?vat_period={$vatPeriod}")->assertOk()->json('data.voucher_summary'))
            ->mapWithKeys(fn (array $row) => [strtok($row['revenue_head'], ' ') => $row['total_assessed_npr']])
            ->all();
    }

    private function createClient(string $code): Client
    {
        return Client::create([
            'code' => $code,
            'name' => "Client {$code}",
            'client_type' => 'domestic_b2b',
            'pan_number' => '600112233',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);
    }

    private function createVendor(): Vendor
    {
        return Vendor::firstOrCreate(['code' => 'VN-STAT'], [
            'name' => 'Statutory Test Vendor',
            'vendor_type' => 'local_vat',
            'is_vat_registered' => true,
            'pan_number' => '600223344',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);
    }

    private function postInvoice(Client $client, string $date, string $supplyType, int $amount): int
    {
        return $this->api('POST', '/sales-invoices', [
            'client_id' => $client->id,
            'invoice_date' => $date,
            'supply_type' => $supplyType,
            'post_immediately' => true,
            'items' => [['description' => 'Services', 'quantity' => 1, 'unit_price' => $amount]],
        ])->assertCreated()->json('data.id');
    }

    private function postCreditNote(int $invoiceId, int $amount): void
    {
        $this->api('POST', '/credit-notes', [
            'sales_invoice_id' => $invoiceId,
            'note_date' => self::DATE_IN_FY_2083,
            'reason' => 'Refund',
            'items' => [['description' => 'Refund', 'quantity' => 1, 'unit_price' => $amount]],
        ])->assertCreated();
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function postBill(Vendor $vendor, string $date, array $line): int
    {
        return $this->api('POST', '/purchase-invoices', [
            'vendor_id' => $vendor->id,
            'vendor_invoice_number' => 'BILL-'.fake()->unique()->numberBetween(1000, 999999),
            'bill_date' => $date,
            'purchase_type' => 'local',
            'post_immediately' => true,
            'items' => [$this->expenseLine($line)],
        ])->assertCreated()->json('data.id');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function postDebitNote(int $billId, array $line): void
    {
        $this->api('POST', '/debit-notes', [
            'purchase_invoice_id' => $billId,
            'note_date' => self::DATE_IN_FY_2083,
            'reason' => 'Returned',
            'items' => [$this->expenseLine($line)],
        ])->assertCreated();
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function expenseLine(array $line): array
    {
        return [
            'description' => 'Supplies',
            'quantity' => 1,
            'expense_account_id' => Account::where('code', '5120')->firstOrFail()->id,
            ...$line,
        ];
    }

    private function payVendorInCash(string $date, int $amount): TestResponse
    {
        $exemptRateId = TaxRate::where('tax_type', TaxRate::TYPE_VAT_EXEMPT)->firstOrFail()->id;
        $billId = $this->postBill($this->createVendor(), $date, ['unit_price' => $amount, 'tax_rate_id' => $exemptRateId]);

        return $this->api('POST', '/payments/disbursements', [
            'vendor_id' => $this->createVendor()->id,
            'bank_account_id' => BankAccount::where('currency_code', 'NPR')->firstOrFail()->id,
            'payment_date' => $date,
            'payment_method' => 'cash',
            'allocations' => [['purchase_invoice_id' => $billId, 'cash_amount' => $amount]],
        ])->assertCreated();
    }

    private function claimCashExpense(string $date, int $amount): void
    {
        $this->api('POST', '/expense-claims', [
            'claim_type' => 'employee_reimbursement',
            'employee_id' => Employee::create(['employee_code' => 'EMP-CASH', 'full_name' => 'Cash Claimant'])->id,
            'claim_date' => $date,
            'title' => 'Cash purchase',
            'approve_immediately' => true,
            'items' => [[
                'expense_account_id' => Account::where('code', '5110')->firstOrFail()->id,
                'vendor_name' => 'Cash Vendor',
                'vendor_pan' => '600998877',
                'expense_date' => $date,
                'invoice_type' => 'pan_bill',
                'payment_method_by_claimant' => 'cash',
                'description' => 'Site materials',
                'subtotal_npr' => $amount,
            ]],
        ])->assertCreated();
    }

    /**
     * @param  array<string, mixed>  $contract
     */
    private function createEmployeeWithContract(array $contract = []): Employee
    {
        $employee = Employee::create([
            'employee_code' => 'EMP-STAT',
            'full_name' => 'Salaried Employee',
            'gender' => 'male',
            'marital_status' => 'single',
            'pan_number' => '123456789',
            'is_pan_registered' => true,
            'ssf_registration_status' => 'not_registered',
        ]);

        $this->createContract($employee, $contract);

        return $employee;
    }

    private function createContract(Employee $employee, array $contract = []): void
    {
        $this->api('POST', '/employment-contracts', [
            'employee_id' => $employee->id,
            'employment_type' => 'full_time',
            'employment_basis' => 'monthly_salary',
            'job_title' => 'Engineer',
            'start_date' => '2026-07-17',
            'working_hours_per_week' => 40,
            'working_days_per_week' => 5,
            'payment_frequency' => 'monthly',
            'monthly_gross_salary' => 100000,
            'basic_salary' => 100000,
            'allowance_amount' => 0,
            'festival_allowance_eligible' => true,
            'salary_expense_account_id' => Account::where('code', '5100')->firstOrFail()->id,
            ...$contract,
        ])->assertCreated();
    }

    private function settle(Employee $employee, string $date, array $data = []): TestResponse
    {
        return $this->requestSettlement($employee, $date, $data)->assertCreated();
    }

    private function requestSettlement(Employee $employee, string $date, array $data = []): TestResponse
    {
        return $this->api('POST', '/final-settlements', [
            'employment_contract_id' => $employee->contracts()->value('id'),
            'settlement_date' => $date,
            ...$data,
        ]);
    }

    /**
     * @return array<string, string> debit less credit by account code
     */
    private function journalBalances(int $journalEntryId): array
    {
        return JournalEntry::with('lines.account')->findOrFail($journalEntryId)->lines
            ->mapWithKeys(fn ($line) => [$line->account->code => Money::sub($line->debit_npr, $line->credit_npr, 2)])
            ->all();
    }

    private function generatePayroll(Employee $employee, string $periodCode, bool $includeFestival = false, ?int $customAmount = null): TestResponse
    {
        $period = FiscalPeriod::where('period_code', $periodCode)->firstOrFail();

        return $this->api('POST', '/payroll-runs', [
            'fiscal_period_id' => $period->id,
            'run_date' => $period->end_date->toDateString(),
            'employee_ids' => [$employee->id],
            'include_festival_allowance' => $includeFestival,
            'custom_amounts' => $customAmount === null ? null : [['employee_id' => $employee->id, 'amount_npr' => $customAmount]],
        ])->assertCreated();
    }

    private function approvePayroll(TestResponse $payrollRun): void
    {
        $this->api('POST', "/payroll-runs/{$payrollRun->json('data.id')}/approve")->assertOk();
    }

    private function reverseJournalEntry(int $journalEntryId): TestResponse
    {
        return $this->api('POST', "/journal-entries/{$journalEntryId}/reverse", [
            'reversal_date' => '2026-09-16',
            'reason' => 'Mistake',
        ]);
    }

    private function assertPayrollEntryIsNotReversible(JournalEntry $entry): void
    {
        $response = $this->reverseJournalEntry($entry->id)->assertUnprocessable();

        $this->assertStringContainsString($entry->entry_number, $response->json('message'));
        $this->assertSame(JournalEntry::STATUS_POSTED, $entry->fresh()->status);
        $this->assertNotNull($this->api('GET', "/journal-entries/{$entry->id}")->json('data.corrected_elsewhere'));
        $this->assertNotNull(
            collect($this->api('GET', '/journal-entries')->json('data'))->firstWhere('id', $entry->id)['corrected_elsewhere']
        );
    }

    private function reversePayroll(TestResponse $payrollRun): TestResponse
    {
        return $this->api('POST', "/payroll-runs/{$payrollRun->json('data.id')}/reverse", [
            'reversal_date' => $payrollRun->json('data.run_date'),
            'reason' => 'Wrong amount',
        ]);
    }
}

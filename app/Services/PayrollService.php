<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AttendanceLog;
use App\Models\BankAccount;
use App\Models\EmployeeTaxDeclaration;
use App\Models\EmploymentContract;
use App\Models\FinalSettlement;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\PayrollItem;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollStatutoryDeposit;
use App\Support\BikramSambatCalendar;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class PayrollService
{
    public function __construct(
        private readonly PayrollTaxCalculatorService $taxCalculator,
        private readonly JournalPostingService $journalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<int, array{employee_id?: int, amount_npr?: string|int|float|null, employer_bears_tax?: bool|null}>|null  $customAmounts
     */
    public function generateMonthlyPayrollRun(
        int $fiscalPeriodId,
        string $runDate,
        ?array $employeeIds = null,
        bool $includeFestivalAllowance = false,
        ?string $notes = null,
        ?array $customAmounts = null,
    ): PayrollRun {
        return DB::transaction(function () use ($fiscalPeriodId, $runDate, $employeeIds, $includeFestivalAllowance, $notes, $customAmounts) {
            $period = FiscalPeriod::with('fiscalYear')->findOrFail($fiscalPeriodId);
            $bs = BikramSambatCalendar::adToBs($runDate);

            $config = PayrollStatutoryConfig::where('fiscal_year_id', $period->fiscal_year_id)
                ->where('is_active', true)
                ->first();

            $contractsQuery = EmploymentContract::with('employee')
                ->where('status', 'active')
                ->where('start_date', '<=', $period->end_date->toDateString())
                ->where(function ($q) use ($period) {
                    $q->whereNull('end_date')->orWhere('end_date', '>=', $period->start_date->toDateString());
                });

            if (! empty($employeeIds)) {
                $contractsQuery->whereIn('employee_id', $employeeIds);
            }

            $contracts = $contractsQuery->get();
            if ($contracts->isEmpty()) {
                throw new InvalidArgumentException('No active employment contracts found for the selected fiscal period.');
            }

            $run = PayrollRun::create([
                'payroll_number' => $this->nextNumber('PAYRUN', $bs['year'], PayrollRun::class, 'payroll_number'),
                'fiscal_year_id' => $period->fiscal_year_id,
                'fiscal_period_id' => $period->id,
                'bs_period' => $period->period_code,
                'run_date' => $runDate,
                'bs_date' => $bs['formatted'],
                'status' => PayrollRun::STATUS_DRAFT,
                'created_by' => Auth::id(),
                'notes' => $notes,
            ]);

            $totalGross = '0.00';
            $totalEmpDed = '0.00';
            $totalTax = '0.00';
            $totalEmpSsf = '0.00';
            $totalEmpPfGrat = '0.00';
            $totalNet = '0.00';

            $customByEmployee = collect($customAmounts ?? [])
                ->filter(fn (array $row) => ! empty($row['employee_id']))
                ->keyBy('employee_id');

            foreach ($contracts as $contract) {
                $emp = $contract->employee;
                $override = $customByEmployee->get($emp->id);

                $approvedLogs = AttendanceLog::where('employee_id', $emp->id)
                    ->where('employment_contract_id', $contract->id)
                    ->where('bs_period', $period->period_code)
                    ->where('approval_status', 'approved')
                    ->get();

                $daysWorked = $approvedLogs->where('status', 'present')->count();
                $regularHours = Money::sum($approvedLogs->pluck('hours_worked')->all(), 2);
                $overtimeHours = Money::sum($approvedLogs->pluck('overtime_hours')->all(), 2);

                if (isset($override['amount_npr']) && $override['amount_npr'] !== null && $override['amount_npr'] !== '') {
                    $basicSalary = Money::round((string) $override['amount_npr'], 2);
                    $allowance = '0.00';
                } elseif ($contract->employment_basis === 'hourly' && Money::gt((string) $contract->hourly_rate, '0')) {
                    $basicSalary = Money::round(Money::mul($regularHours, $contract->hourly_rate, 4), 2);
                    $allowance = '0.00';
                } else {
                    $basicSalary = Money::round($contract->basic_salary, 2);
                    $allowance = Money::round($contract->allowance_amount, 2);
                }

                // Overtime = 1.5x hourly basic rate (Labour Act Sec 30)
                $overtimePay = '0.00';
                if (Money::gt($overtimeHours, '0') && Money::gt($basicSalary, '0')) {
                    $monthlyScheduledHours = Money::mul((string) $contract->working_hours_per_week, '4.3333', 4);
                    $hourlyBasic = Money::gt($monthlyScheduledHours, '0')
                        ? Money::div($basicSalary, $monthlyScheduledHours, 4)
                        : '0.0000';
                    $otMultiplier = $config ? (string) $config->overtime_multiplier : '1.5000';
                    $overtimePay = Money::round(Money::mul(Money::mul($hourlyBasic, $otMultiplier, 4), $overtimeHours, 4), 2);
                }

                $festivalAllowance = ($includeFestivalAllowance && $contract->festival_allowance_eligible)
                    ? $basicSalary
                    : '0.00';

                $regularSalary = Money::add($basicSalary, $allowance, 2);
                $grossSalary = Money::sum([$regularSalary, $overtimePay, $festivalAllowance], 2);

                [
                    'employee_ssf_npr' => $employeeSsf,
                    'employer_ssf_npr' => $employerSsf,
                    'employee_pf_npr' => $employeePf,
                    'employer_pf_gratuity_npr' => $employerPfGratuity,
                ] = $this->retirementContributions($contract, $basicSalary, $period->fiscalYear, $config);

                $declaration = EmployeeTaxDeclaration::where('employee_id', $emp->id)
                    ->where('fiscal_year_id', $period->fiscal_year_id)
                    ->first();

                $employerBearsTax = array_key_exists('employer_bears_tax', $override ?? []) && $override['employer_bears_tax'] !== null
                    ? (bool) $override['employer_bears_tax']
                    : (bool) $contract->employer_bears_tax;

                $targetNet = null;
                if ($employerBearsTax) {
                    $targetNet = $grossSalary;
                    $taxCalc = $this->taxCalculator->grossUpForTargetNet(
                        employee: $emp,
                        contract: $contract,
                        period: $period,
                        targetNetNpr: $targetNet,
                        regularTargetNetNpr: $regularSalary,
                        monthlyEmployeeSsfOrPfNpr: Money::add($employeeSsf, $employeePf, 2),
                        declaration: $declaration,
                    );
                    $grossSalary = $taxCalc['gross_salary_npr'];
                    $adjustedBasic = Money::sub($grossSalary, Money::sum([$allowance, $overtimePay, $festivalAllowance], 2), 2);
                    if (Money::gte($adjustedBasic, '0')) {
                        $basicSalary = $adjustedBasic;
                    }
                } else {
                    $taxCalc = $this->taxCalculator->calculateMonthlyTax(
                        employee: $emp,
                        contract: $contract,
                        period: $period,
                        monthlyGrossNpr: $grossSalary,
                        regularMonthlyGrossNpr: $regularSalary,
                        monthlyEmployeeSsfOrPfNpr: Money::add($employeeSsf, $employeePf, 2),
                        declaration: $declaration,
                    );
                }

                $incomeTax = $taxCalc['monthly_tax_npr'];
                $totalLineDeductions = Money::sum([$employeeSsf, $employeePf, $incomeTax], 2);
                $netPayable = Money::sub($grossSalary, $totalLineDeductions, 2);

                PayrollItem::create([
                    'payroll_run_id' => $run->id,
                    'employee_id' => $emp->id,
                    'employment_contract_id' => $contract->id,
                    'days_worked' => $daysWorked,
                    'regular_hours_worked' => $regularHours,
                    'overtime_hours_worked' => $overtimeHours,
                    'basic_salary_npr' => Money::normalize($basicSalary, 4),
                    'allowance_npr' => Money::normalize($allowance, 4),
                    'overtime_pay_npr' => Money::normalize($overtimePay, 4),
                    'festival_allowance_npr' => Money::normalize($festivalAllowance, 4),
                    'gross_salary_npr' => Money::normalize($grossSalary, 4),
                    'employee_ssf_npr' => Money::normalize($employeeSsf, 4),
                    'employer_ssf_npr' => Money::normalize($employerSsf, 4),
                    'employee_pf_npr' => Money::normalize($employeePf, 4),
                    'employer_pf_gratuity_npr' => Money::normalize($employerPfGratuity, 4),
                    'other_deductions_npr' => '0.0000',
                    'employer_bears_tax' => $employerBearsTax,
                    'target_net_npr' => $targetNet !== null ? Money::normalize($targetNet, 4) : null,
                    'annualized_taxable_income_npr' => Money::normalize($taxCalc['annualized_taxable_income_npr'], 4),
                    'other_employer_income_snapshot_npr' => Money::normalize($taxCalc['other_employer_income_npr'], 4),
                    'tax_calculation_snapshot' => $taxCalc['snapshot'],
                    'income_tax_tds_npr' => Money::normalize($incomeTax, 4),
                    'net_salary_payable_npr' => Money::normalize($netPayable, 4),
                    'paid_amount_npr' => '0.0000',
                    'outstanding_amount_npr' => Money::normalize($netPayable, 4),
                    'payment_status' => 'unpaid',
                ]);

                $totalGross = Money::add($totalGross, $grossSalary, 2);
                $totalEmpDed = Money::add($totalEmpDed, $totalLineDeductions, 2);
                $totalTax = Money::add($totalTax, $incomeTax, 2);
                $totalEmpSsf = Money::add($totalEmpSsf, $employerSsf, 2);
                $totalEmpPfGrat = Money::add($totalEmpPfGrat, $employerPfGratuity, 2);
                $totalNet = Money::add($totalNet, $netPayable, 2);
            }

            $run->update([
                'total_gross_npr' => Money::normalize($totalGross, 4),
                'total_employee_deductions_npr' => Money::normalize($totalEmpDed, 4),
                'total_tax_deducted_npr' => Money::normalize($totalTax, 4),
                'total_employer_ssf_npr' => Money::normalize($totalEmpSsf, 4),
                'total_employer_pf_gratuity_npr' => Money::normalize($totalEmpPfGrat, 4),
                'total_net_payable_npr' => Money::normalize($totalNet, 4),
            ]);

            $this->auditLogger->log('payroll_run.generated', $run, null, ['payroll_number' => $run->payroll_number]);

            return $run->fresh(['items.employee', 'items.contract', 'fiscalPeriod']);
        });
    }

    public function approvePayrollRun(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $locked = PayrollRun::with(['items.employee', 'items.contract'])->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== PayrollRun::STATUS_DRAFT) {
                throw new LogicException("Payroll run {$locked->payroll_number} is already {$locked->status}.");
            }

            $salaryPayableAccId = Account::where('code', '2300')->value('id')
                ?? throw new LogicException('Account 2300 (Accrued Salaries & Benefits) is missing.');
            $empTaxPayableAccId = Account::where('code', '2310')->value('id')
                ?? throw new LogicException('Account 2310 (Employee Tax Deduction Payable) is missing.');
            $ssfPayableAccId = Account::where('code', '2320')->value('id')
                ?? throw new LogicException('Account 2320 (SSF Payable) is missing.');
            $gratPayableAccId = Account::where('code', '2330')->value('id')
                ?? throw new LogicException('Account 2330 (Festival Allowance & Gratuity Payable) is missing.');
            $employerBenefitsExpAccId = Account::where('code', '5105')->value('id')
                ?? throw new LogicException('Account 5105 (Employer SSF & Benefits Expense) is missing.');

            $jeLines = [];
            $totalSsfPayable = '0.00';
            $totalPfGratPayable = '0.00';

            foreach ($locked->items as $item) {
                if (Money::gt($item->gross_salary_npr, '0')) {
                    $jeLines[] = [
                        'account_id' => $item->contract->salary_expense_account_id,
                        'description' => "Salary Expense ({$locked->bs_period}) — {$item->employee->full_name}",
                        'debit_npr' => $item->gross_salary_npr,
                        'credit_npr' => '0',
                    ];
                }

                $empEmployerBenefit = Money::add($item->employer_ssf_npr, $item->employer_pf_gratuity_npr, 2);
                if (Money::gt($empEmployerBenefit, '0')) {
                    $jeLines[] = [
                        'account_id' => $employerBenefitsExpAccId,
                        'description' => "Employer SSF/PF/Gratuity — {$item->employee->full_name}",
                        'debit_npr' => $empEmployerBenefit,
                        'credit_npr' => '0',
                    ];
                }

                $totalSsfPayable = Money::add($totalSsfPayable, Money::add($item->employee_ssf_npr, $item->employer_ssf_npr, 2), 2);
                $totalPfGratPayable = Money::add($totalPfGratPayable, Money::add($item->employee_pf_npr, $item->employer_pf_gratuity_npr, 2), 2);
            }

            if (Money::gt($locked->total_net_payable_npr, '0')) {
                $jeLines[] = [
                    'account_id' => $salaryPayableAccId,
                    'description' => "Net Salary Payable — {$locked->payroll_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $locked->total_net_payable_npr,
                ];
            }

            if (Money::gt($locked->total_tax_deducted_npr, '0')) {
                $jeLines[] = [
                    'account_id' => $empTaxPayableAccId,
                    'description' => "Employee Salary Tax / SST Payable — {$locked->payroll_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $locked->total_tax_deducted_npr,
                ];
            }

            if (Money::gt($totalSsfPayable, '0')) {
                $jeLines[] = [
                    'account_id' => $ssfPayableAccId,
                    'description' => "SSF Payable (Employee + Employer) — {$locked->payroll_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $totalSsfPayable,
                ];
            }

            if (Money::gt($totalPfGratPayable, '0')) {
                $jeLines[] = [
                    'account_id' => $gratPayableAccId,
                    'description' => "PF & Gratuity Payable — {$locked->payroll_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $totalPfGratPayable,
                ];
            }

            // An unpaid month is approved as a record of its own, with nothing to post
            $je = $jeLines === [] ? null : $this->journalService->createAndPost(
                entryDate: $locked->run_date->toDateString(),
                description: "Payroll Run {$locked->payroll_number} ({$locked->bs_period})",
                lines: $jeLines,
                sourceType: PayrollRun::class,
                sourceId: $locked->id,
            );

            $locked->update([
                'status' => PayrollRun::STATUS_APPROVED,
                'journal_entry_id' => $je?->id,
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            $this->auditLogger->log('payroll_run.approved', $locked, null, [
                'payroll_number' => $locked->payroll_number,
                'journal_entry_id' => $je?->id,
            ]);

            return $locked->fresh(['items.employee', 'items.contract', 'journalEntry']);
        });
    }

    public function reversePayrollRun(PayrollRun $run, string $reversalDate, string $reason): PayrollRun
    {
        return DB::transaction(function () use ($run, $reversalDate, $reason) {
            $locked = PayrollRun::with('journalEntry')->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== PayrollRun::STATUS_APPROVED) {
                throw new LogicException('Only approved unpaid payroll runs can be reversed.');
            }
            if (Money::gt($locked->total_paid_npr, '0')) {
                throw new LogicException('Cannot reverse a payroll run that already has salary payments recorded.');
            }
            $this->assertNotInFinalSettlement($locked);

            if ($locked->journalEntry) {
                $this->journalService->reverseEntry($locked->journalEntry, $reversalDate, $reason);
            }

            $locked->update(['status' => PayrollRun::STATUS_REVERSED]);
            $this->auditLogger->log('payroll_run.reversed', $locked, null, ['reason' => $reason]);

            return $locked->fresh(['items.employee', 'journalEntry']);
        });
    }

    /**
     * A final settlement pays out the salary approved before it, so that salary can no longer be taken back.
     */
    private function assertNotInFinalSettlement(PayrollRun $run): void
    {
        $contractIds = $run->items()->pluck('employment_contract_id');
        EmploymentContract::whereKey($contractIds)->orderBy('id')->lockForUpdate()->get();

        $settlementNumber = FinalSettlement::whereIn('employment_contract_id', $contractIds)
            ->where('created_at', '>=', $run->approved_at)
            ->value('settlement_number');

        if ($settlementNumber !== null) {
            throw new LogicException("Payroll run {$run->payroll_number} is part of final settlement {$settlementNumber} and can no longer be reversed.");
        }
    }

    public function payPayrollItem(
        PayrollItem $item,
        int $bankAccountId,
        string $paymentDate,
        string $amountNpr,
        string $method = 'bank_transfer',
        ?string $referenceNo = null,
    ): PayrollPayment {
        return DB::transaction(function () use ($item, $bankAccountId, $paymentDate, $amountNpr, $method, $referenceNo) {
            $lockedItem = PayrollItem::with(['payrollRun', 'employee'])->lockForUpdate()->findOrFail($item->id);
            $run = PayrollRun::lockForUpdate()->findOrFail($lockedItem->payroll_run_id);

            if (! in_array($run->status, [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PARTIALLY_PAID], true)) {
                throw new LogicException('Salary payments can only be recorded against approved payroll runs.');
            }

            $payAmount = Money::round($amountNpr, 2);
            if (Money::lte($payAmount, '0')) {
                throw new InvalidArgumentException('Payment amount must be greater than zero.');
            }
            if (Money::gt($payAmount, $lockedItem->outstanding_amount_npr)) {
                throw new InvalidArgumentException("Payment ({$payAmount}) exceeds outstanding salary ({$lockedItem->outstanding_amount_npr}).");
            }

            $bank = BankAccount::findOrFail($bankAccountId);
            $salaryPayableAccId = Account::where('code', '2300')->value('id');
            $bs = BikramSambatCalendar::adToBs($paymentDate);

            $payment = PayrollPayment::create([
                'payment_number' => $this->nextNumber('SALPAY', $bs['year'], PayrollPayment::class, 'payment_number'),
                'payroll_item_id' => $lockedItem->id,
                'employee_id' => $lockedItem->employee_id,
                'bank_account_id' => $bank->id,
                'payment_date' => $paymentDate,
                'bs_date' => $bs['formatted'],
                'amount_npr' => Money::normalize($payAmount, 4),
                'payment_method' => $method,
                'reference_no' => $referenceNo,
                'paid_by' => Auth::id(),
            ]);

            $je = $this->journalService->createAndPost(
                entryDate: $paymentDate,
                description: "Salary Payment {$payment->payment_number} — {$lockedItem->employee->full_name} ({$run->bs_period})",
                lines: [
                    [
                        'account_id' => $salaryPayableAccId,
                        'description' => "Salary Payable settlement for {$lockedItem->employee->full_name}",
                        'debit_npr' => $payAmount,
                        'credit_npr' => '0',
                    ],
                    [
                        'account_id' => $bank->coa_account_id,
                        'description' => "Paid via {$bank->account_name}",
                        'debit_npr' => '0',
                        'credit_npr' => $payAmount,
                    ],
                ],
                sourceType: PayrollPayment::class,
                sourceId: $payment->id,
            );

            $payment->update(['journal_entry_id' => $je->id]);

            $newPaid = Money::add($lockedItem->paid_amount_npr, $payAmount, 2);
            $newOutstanding = Money::sub($lockedItem->net_salary_payable_npr, $newPaid, 2);
            $lockedItem->update([
                'paid_amount_npr' => Money::normalize($newPaid, 4),
                'outstanding_amount_npr' => Money::normalize($newOutstanding, 4),
                'payment_status' => Money::isZero($newOutstanding) ? 'paid' : 'partially_paid',
            ]);

            $runTotalPaid = Money::sum($run->items()->pluck('paid_amount_npr')->all(), 2);
            $run->update([
                'total_paid_npr' => Money::normalize($runTotalPaid, 4),
                'status' => Money::gte($runTotalPaid, $run->total_net_payable_npr)
                    ? PayrollRun::STATUS_PAID
                    : PayrollRun::STATUS_PARTIALLY_PAID,
            ]);

            $this->auditLogger->log('payroll_payment.posted', $payment, null, [
                'employee' => $lockedItem->employee->full_name,
                'amount_npr' => $payAmount,
            ]);

            return $payment->fresh(['employee', 'bankAccount', 'journalEntry']);
        });
    }

    public function reversePayrollPayment(PayrollPayment $payment, string $reversalDate, string $reason): PayrollPayment
    {
        return DB::transaction(function () use ($payment, $reversalDate, $reason) {
            $lockedPayment = PayrollPayment::with('journalEntry')->lockForUpdate()->findOrFail($payment->id);
            if ($lockedPayment->status === 'reversed') {
                throw new LogicException("Payment {$lockedPayment->payment_number} is already reversed.");
            }

            $item = PayrollItem::lockForUpdate()->findOrFail($lockedPayment->payroll_item_id);
            $run = PayrollRun::lockForUpdate()->findOrFail($item->payroll_run_id);

            $revJe = $lockedPayment->journalEntry
                ? $this->journalService->reverseEntry($lockedPayment->journalEntry, $reversalDate, $reason)
                : null;

            $lockedPayment->update([
                'status' => 'reversed',
                'reversal_journal_entry_id' => $revJe?->id,
            ]);

            $newPaid = Money::sub($item->paid_amount_npr, $lockedPayment->amount_npr, 2);
            if (Money::lt($newPaid, '0')) {
                $newPaid = '0.00';
            }
            $newOutstanding = Money::sub($item->net_salary_payable_npr, $newPaid, 2);

            $item->update([
                'paid_amount_npr' => Money::normalize($newPaid, 4),
                'outstanding_amount_npr' => Money::normalize($newOutstanding, 4),
                'payment_status' => Money::isZero($newPaid) ? 'unpaid' : 'partially_paid',
            ]);

            $runTotalPaid = Money::sum($run->items()->pluck('paid_amount_npr')->all(), 2);
            $run->update([
                'total_paid_npr' => Money::normalize($runTotalPaid, 4),
                'status' => Money::isZero($runTotalPaid)
                    ? PayrollRun::STATUS_APPROVED
                    : PayrollRun::STATUS_PARTIALLY_PAID,
            ]);

            $this->auditLogger->log('payroll_payment.reversed', $lockedPayment, null, ['reason' => $reason]);

            return $lockedPayment->fresh(['employee', 'bankAccount', 'journalEntry']);
        });
    }

    public function recordStatutoryDeposit(array $data): PayrollStatutoryDeposit
    {
        return DB::transaction(function () use ($data) {
            $period = FiscalPeriod::with('fiscalYear')->where('period_code', $data['bs_period'])->firstOrFail();
            $bank = BankAccount::findOrFail($data['bank_account_id']);
            $bs = BikramSambatCalendar::adToBs($data['deposit_date']);
            $amount = Money::round($data['amount_npr'], 2);

            $liabilityCode = match ($data['deposit_type']) {
                'income_tax_tds' => '2310',
                'ssf' => '2320',
                'pf_gratuity' => '2330',
                default => throw new InvalidArgumentException('Unsupported deposit type.'),
            };

            $liabilityAccId = Account::where('code', $liabilityCode)->value('id')
                ?? throw new LogicException("Account {$liabilityCode} not found.");

            $deposit = PayrollStatutoryDeposit::create([
                'fiscal_year_id' => $period->fiscal_year_id,
                'bs_period' => $period->period_code,
                'deposit_type' => $data['deposit_type'],
                'amount_npr' => Money::normalize($amount, 4),
                'deposit_date' => $data['deposit_date'],
                'bs_date' => $bs['formatted'],
                'bank_account_id' => $bank->id,
                'voucher_or_etds_ref' => $data['voucher_or_etds_ref'],
                'filing_reference' => $data['filing_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $je = $this->journalService->createAndPost(
                entryDate: $data['deposit_date'],
                description: "Payroll Statutory Deposit ({$data['deposit_type']}) — Ref {$data['voucher_or_etds_ref']}",
                lines: [
                    [
                        'account_id' => $liabilityAccId,
                        'description' => "Statutory remittance ({$period->period_code}) — {$data['voucher_or_etds_ref']}",
                        'debit_npr' => $amount,
                        'credit_npr' => '0',
                    ],
                    [
                        'account_id' => $bank->coa_account_id,
                        'description' => "Paid via {$bank->account_name}",
                        'debit_npr' => '0',
                        'credit_npr' => $amount,
                    ],
                ],
                sourceType: PayrollStatutoryDeposit::class,
                sourceId: $deposit->id,
            );

            $deposit->update(['journal_entry_id' => $je->id]);
            $this->auditLogger->log('payroll_statutory_deposit.posted', $deposit, null, [
                'deposit_type' => $deposit->deposit_type,
                'amount_npr' => $amount,
                'voucher' => $deposit->voucher_or_etds_ref,
            ]);

            return $deposit->fresh(['bankAccount', 'journalEntry']);
        });
    }

    /**
     * Monthly SSF, or provident fund and gratuity, on the basic salary of a contract.
     *
     * @return array{employee_ssf_npr: string, employer_ssf_npr: string, employee_pf_npr: string, employer_pf_gratuity_npr: string}
     */
    private function retirementContributions(EmploymentContract $contract, string $basicSalary, FiscalYear $fiscalYear, ?PayrollStatutoryConfig $config): array
    {
        $usesSsf = $contract->apply_ssf;
        $usesPfGratuity = ! $contract->apply_ssf && $contract->apply_pf_gratuity;

        if (($usesSsf || $usesPfGratuity) && $config === null) {
            throw new LogicException("No active SSF, provident fund and gratuity rates are set up for FY {$fiscalYear->code}, so the payroll of {$contract->employee->full_name} cannot be calculated.");
        }

        return [
            'employee_ssf_npr' => $usesSsf ? Money::percent($basicSalary, $config->ssf_employee_rate, 2) : '0.00',
            'employer_ssf_npr' => $usesSsf ? Money::percent($basicSalary, $config->ssf_employer_rate, 2) : '0.00',
            'employee_pf_npr' => $usesPfGratuity ? Money::percent($basicSalary, $config->pf_employee_rate, 2) : '0.00',
            'employer_pf_gratuity_npr' => $usesPfGratuity
                ? Money::add(
                    Money::percent($basicSalary, $config->pf_employer_rate, 2),
                    Money::percent($basicSalary, $config->gratuity_rate, 2),
                    2
                )
                : '0.00',
        ];
    }

    /**
     * Salary tax on festival allowance, leave encashment and other dues paid at the end of a contract.
     *
     * @return array{gross_salary_npr: string, monthly_tax_npr: string, snapshot: ?array<string, mixed>}
     */
    private function settlementTax(EmploymentContract $contract, string $settlementDate, string $benefits): array
    {
        if (Money::isZero($benefits)) {
            return ['gross_salary_npr' => '0.00', 'monthly_tax_npr' => '0.00', 'snapshot' => null];
        }

        $period = $this->journalService->resolveOpenPeriod($settlementDate);
        $config = PayrollStatutoryConfig::where('fiscal_year_id', $period->fiscal_year_id)->where('is_active', true)->first();
        $contributions = $this->retirementContributions($contract, Money::round($contract->basic_salary, 2), $period->fiscalYear, $config);

        return $this->taxCalculator->calculateSettlementTax(
            employee: $contract->employee,
            contract: $contract,
            period: $period,
            employedUntil: $this->lastDayEmployed($contract, $settlementDate),
            benefitsNpr: $benefits,
            regularMonthlyGrossNpr: Money::add($contract->basic_salary, $contract->allowance_amount, 2),
            monthlyEmployeeSsfOrPfNpr: Money::add($contributions['employee_ssf_npr'], $contributions['employee_pf_npr'], 2),
            declaration: EmployeeTaxDeclaration::where('employee_id', $contract->employee_id)
                ->where('fiscal_year_id', $period->fiscal_year_id)
                ->first(),
        );
    }

    public function createFinalSettlement(EmploymentContract $contract, array $data): FinalSettlement
    {
        return DB::transaction(function () use ($contract, $data) {
            $contract = EmploymentContract::with('employee')->lockForUpdate()->findOrFail($contract->id);
            $settlementDate = CarbonImmutable::parse($data['settlement_date'])->toDateString();
            $bs = BikramSambatCalendar::adToBs($settlementDate);

            $items = PayrollItem::with('payrollRun:id,bs_period')
                ->where('employment_contract_id', $contract->id)
                ->whereHas('payrollRun', fn ($q) => $q->whereIn('status', PayrollRun::APPROVED_STATUSES))
                ->get();
            $this->assertEveryMonthApproved($contract, $settlementDate, $items);

            $totalEarned = Money::sum($items->pluck('gross_salary_npr')->all(), 2);
            $totalPaid = Money::sum($items->pluck('paid_amount_npr')->all(), 2);
            $totalTax = Money::sum($items->pluck('income_tax_tds_npr')->all(), 2);
            $totalEmpSsf = Money::sum($items->pluck('employee_ssf_npr')->all(), 2);
            $totalEmprSsf = Money::sum($items->pluck('employer_ssf_npr')->all(), 2);
            $outstandingSalary = Money::sum($items->pluck('outstanding_amount_npr')->all(), 2);

            // Compute proportional festival allowance if not explicitly overridden
            $monthsServed = $this->calculateMonthsServed($contract, $settlementDate);
            $festivalPaidAlready = Money::sum($items->pluck('festival_allowance_npr')->all(), 2);
            $defaultProRataFestival = '0.00';
            if ($contract->festival_allowance_eligible && Money::gt($contract->basic_salary, '0')) {
                $proRata = Money::round(Money::div(Money::mul($contract->basic_salary, (string) $monthsServed, 4), '12', 4), 2);
                $defaultProRataFestival = Money::sub($proRata, $festivalPaidAlready, 2);
                if (Money::lt($defaultProRataFestival, '0')) {
                    $defaultProRataFestival = '0.00';
                }
            }

            $festivalDue = array_key_exists('festival_allowance_due_npr', $data) && $data['festival_allowance_due_npr'] !== null
                ? Money::round($data['festival_allowance_due_npr'], 2)
                : $defaultProRataFestival;
            $leaveEncashment = Money::round($data['leave_encashment_npr'] ?? '0', 2);
            $otherDues = Money::round($data['other_statutory_dues_npr'] ?? '0', 2);

            $extraBenefits = Money::sum([$festivalDue, $leaveEncashment, $otherDues], 2);
            $taxCalc = $this->settlementTax($contract, $settlementDate, $extraBenefits);
            $grossBenefits = $taxCalc['gross_salary_npr'];
            $benefitsTax = $taxCalc['monthly_tax_npr'];
            $netBenefits = Money::sub($grossBenefits, $benefitsTax, 2);
            $finalPayable = Money::add($outstandingSalary, $netBenefits, 2);

            $settlement = FinalSettlement::create([
                'settlement_number' => $this->nextNumber('SETTLE', $bs['year'], FinalSettlement::class, 'settlement_number'),
                'employee_id' => $contract->employee_id,
                'employment_contract_id' => $contract->id,
                'settlement_date' => $settlementDate,
                'bs_date' => $bs['formatted'],
                'total_salary_earned_npr' => Money::normalize($totalEarned, 4),
                'total_salary_paid_npr' => Money::normalize($totalPaid, 4),
                'outstanding_salary_npr' => Money::normalize($outstandingSalary, 4),
                'total_tax_deducted_npr' => Money::add($totalTax, $benefitsTax, 4),
                'total_employee_ssf_npr' => Money::normalize($totalEmpSsf, 4),
                'total_employer_ssf_npr' => Money::normalize($totalEmprSsf, 4),
                'festival_allowance_due_npr' => Money::normalize($festivalDue, 4),
                'leave_encashment_npr' => Money::normalize($leaveEncashment, 4),
                'other_statutory_dues_npr' => Money::normalize($otherDues, 4),
                'benefits_tax_npr' => Money::normalize($benefitsTax, 4),
                'tax_calculation_snapshot' => $taxCalc['snapshot'],
                'final_payable_amount_npr' => Money::normalize($finalPayable, 4),
                'status' => 'approved',
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            if (Money::gt($extraBenefits, '0')) {
                $salaryPayableAccId = Account::where('code', '2300')->value('id');
                $jeLines = [
                    [
                        'account_id' => $contract->salary_expense_account_id,
                        'description' => 'Pro-rata festival allowance / leave encashment / statutory dues',
                        'debit_npr' => $grossBenefits,
                        'credit_npr' => '0',
                    ],
                ];
                if (Money::gt($netBenefits, '0')) {
                    $jeLines[] = [
                        'account_id' => $salaryPayableAccId,
                        'description' => "Final settlement payable to {$contract->employee->full_name}",
                        'debit_npr' => '0',
                        'credit_npr' => $netBenefits,
                    ];
                }
                if (Money::gt($benefitsTax, '0')) {
                    $jeLines[] = [
                        'account_id' => Account::where('code', '2310')->value('id')
                            ?? throw new LogicException('Account 2310 (Employee Tax Deduction Payable) is missing.'),
                        'description' => "Employee Salary Tax / SST Payable — {$settlement->settlement_number}",
                        'debit_npr' => '0',
                        'credit_npr' => $benefitsTax,
                    ];
                }

                $accrualJe = $this->journalService->createAndPost(
                    entryDate: $settlementDate,
                    description: "Final Settlement Benefits Accrual {$settlement->settlement_number} — {$contract->employee->full_name}",
                    lines: $jeLines,
                    sourceType: FinalSettlement::class,
                    sourceId: $settlement->id,
                );
                $settlement->update(['journal_entry_id' => $accrualJe->id]);
            }

            if (! empty($data['bank_account_id']) && Money::gt($finalPayable, '0')) {
                $bank = BankAccount::findOrFail($data['bank_account_id']);
                $payDate = $data['final_payment_date'] ?? $settlementDate;
                $salaryPayableAccId = Account::where('code', '2300')->value('id');

                $payJe = $this->journalService->createAndPost(
                    entryDate: $payDate,
                    description: "Final Settlement Payout {$settlement->settlement_number} — {$contract->employee->full_name}",
                    lines: [
                        [
                            'account_id' => $salaryPayableAccId,
                            'description' => "Final settlement payment — {$contract->employee->full_name}",
                            'debit_npr' => $finalPayable,
                            'credit_npr' => '0',
                        ],
                        [
                            'account_id' => $bank->coa_account_id,
                            'description' => "Paid via {$bank->account_name}",
                            'debit_npr' => '0',
                            'credit_npr' => $finalPayable,
                        ],
                    ],
                    sourceType: FinalSettlement::class,
                    sourceId: $settlement->id,
                );

                // Mark contract items settled if paid in full
                foreach ($items as $item) {
                    if (Money::gt($item->outstanding_amount_npr, '0')) {
                        $item->update([
                            'paid_amount_npr' => $item->net_salary_payable_npr,
                            'outstanding_amount_npr' => '0.0000',
                            'payment_status' => 'paid',
                        ]);
                    }
                }

                $settlement->update([
                    'bank_account_id' => $bank->id,
                    'final_payment_date' => $payDate,
                    'payment_journal_entry_id' => $payJe->id,
                    'status' => 'paid',
                ]);
            }

            if (! empty($data['mark_contract_completed'])) {
                $contract->update(['status' => 'completed']);
                $contract->employee->update(['employment_status' => 'completed']);
            }

            $this->auditLogger->log('final_settlement.created', $settlement, null, [
                'settlement_number' => $settlement->settlement_number,
                'benefits_tax_npr' => $benefitsTax,
                'final_payable_amount_npr' => $finalPayable,
            ]);

            return $settlement->fresh(['employee', 'contract', 'journalEntry', 'paymentJournalEntry']);
        });
    }

    /**
     * The settlement pays out approved salary and taxes benefits on top of it, so the salary of a
     * month whose payroll is missing or still a draft would be left out of both.
     *
     * Months before the company's first approved payroll were paid outside this payroll, so they are
     * only required when they have a draft.
     *
     * @param  Collection<int, PayrollItem>  $approvedItems
     */
    private function assertEveryMonthApproved(EmploymentContract $contract, string $settlementDate, Collection $approvedItems): void
    {
        $lastDay = $this->lastDayEmployed($contract, $settlementDate);
        $draftNumbers = PayrollRun::where('status', PayrollRun::STATUS_DRAFT)
            ->whereHas('items', fn ($q) => $q->where('employment_contract_id', $contract->id))
            ->pluck('payroll_number', 'bs_period');
        $payrollStart = FiscalPeriod::whereIn(
            'id',
            PayrollRun::whereIn('status', PayrollRun::APPROVED_STATUSES)->select('fiscal_period_id')
        )->min('start_date') ?? $lastDay;

        $missingMonths = FiscalPeriod::where('end_date', '>=', $contract->start_date->toDateString())
            ->where('start_date', '<=', $lastDay)
            ->where(fn ($q) => $q->where('start_date', '>=', $payrollStart)->orWhereIn('period_code', $draftNumbers->keys()))
            ->orderBy('start_date')
            ->pluck('period_code')
            ->push(BikramSambatCalendar::adToBs($lastDay)['vat_period'])
            ->unique()
            ->diff($approvedItems->pluck('payrollRun.bs_period'))
            ->map(fn (string $month) => $draftNumbers->has($month) ? "{$month} (draft {$draftNumbers[$month]})" : $month);

        if ($missingMonths->isNotEmpty()) {
            throw new LogicException(
                "{$contract->employee->full_name} has no approved payroll for {$missingMonths->implode(', ')}. "
                .'Approve payroll for every month of employment before creating the final settlement, with amount 0 for an unpaid month. '
                .'If employment ended in an earlier month, correct the contract end date first.'
            );
        }
    }

    private function lastDayEmployed(EmploymentContract $contract, string $asOfDate): string
    {
        $contractEnd = $contract->end_date?->toDateString();

        return $contractEnd !== null && $contractEnd < $asOfDate ? $contractEnd : $asOfDate;
    }

    private function calculateMonthsServed(EmploymentContract $contract, string $asOfDate): string
    {
        $start = CarbonImmutable::parse($contract->start_date);
        $end = CarbonImmutable::parse($this->lastDayEmployed($contract, $asOfDate));

        $days = max(1, (int) $start->diffInDays($end) + 1);

        // ~30.4375 days/month, rounded to nearest 0.5 month for clean 3-month -> 3.0 calculation
        return (string) max(1, round($days / 30.4375));
    }

    private function nextNumber(string $prefix, int $bsYear, string $modelClass, string $column): string
    {
        $pattern = "{$prefix}-{$bsYear}-";
        $latest = $modelClass::where($column, 'like', $pattern.'%')->orderByDesc('id')->value($column);
        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $pattern, $seq);
    }
}

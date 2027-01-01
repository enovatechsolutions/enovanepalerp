<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\EmploymentContract;
use App\Models\FinalSettlement;
use App\Models\PayrollItem;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryDeposit;
use App\Services\PayrollReportService;
use App\Services\PayrollService;
use App\Support\IncomeTaxRules;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class PayrollController extends Controller
{
    public function __construct(
        private readonly PayrollService $payrollService,
        private readonly PayrollReportService $reportService,
    ) {}

    public function runsIndex(Request $request): JsonResponse
    {
        $query = PayrollRun::with([
            'fiscalYear:id,code,name',
            'fiscalPeriod:id,period_code,bs_year,bs_month,month_name',
            'items.employee:id,employee_code,full_name,pan_number,is_pan_registered,ssf_registration_status,bank_name,bank_account_number',
            'items.contract:id,contract_number,employment_type,employment_basis,job_title',
            'items.payments',
            'journalEntry:id,entry_number,entry_date',
        ])->orderByDesc('run_date')->orderByDesc('id');

        if ($request->filled('fiscal_year_id')) {
            $query->where('fiscal_year_id', $request->integer('fiscal_year_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function storeRun(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_period_id' => ['required', 'integer', 'exists:fiscal_periods,id'],
            'run_date' => ['required', 'date'],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer', 'exists:employees,id'],
            'include_festival_allowance' => ['boolean'],
            'notes' => ['nullable', 'string'],
            'custom_amounts' => ['nullable', 'array'],
            'custom_amounts.*.employee_id' => ['required_with:custom_amounts', 'integer', 'exists:employees,id'],
            'custom_amounts.*.amount_npr' => ['nullable', 'numeric', 'min:0'],
            'custom_amounts.*.employer_bears_tax' => ['nullable', 'boolean'],
        ]);

        try {
            $run = $this->payrollService->generateMonthlyPayrollRun(
                fiscalPeriodId: $validated['fiscal_period_id'],
                runDate: $validated['run_date'],
                employeeIds: $validated['employee_ids'] ?? null,
                includeFestivalAllowance: $validated['include_festival_allowance'] ?? false,
                notes: $validated['notes'] ?? null,
                customAmounts: $validated['custom_amounts'] ?? null,
            );

            return response()->json(['data' => $run], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function showRun(PayrollRun $payrollRun): JsonResponse
    {
        return response()->json([
            'data' => $payrollRun->load([
                'fiscalYear:id,code,name',
                'fiscalPeriod:id,period_code,bs_year,bs_month,month_name',
                'items.employee',
                'items.contract',
                'items.payments.bankAccount:id,bank_name,account_name',
                'journalEntry.lines.account:id,code,name',
            ]),
        ]);
    }

    public function approveRun(PayrollRun $payrollRun): JsonResponse
    {
        try {
            $approved = $this->payrollService->approvePayrollRun($payrollRun);

            return response()->json(['data' => $approved]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverseRun(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $reversed = $this->payrollService->reversePayrollRun(
                $payrollRun,
                $validated['reversal_date'],
                $validated['reason'],
            );

            return response()->json(['data' => $reversed]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function payItem(Request $request, PayrollItem $payrollItem): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'payment_date' => ['required', 'date'],
            'amount_npr' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:bank_transfer,cheque,cash,connectips'],
            'reference_no' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $payment = $this->payrollService->payPayrollItem(
                item: $payrollItem,
                bankAccountId: $validated['bank_account_id'],
                paymentDate: $validated['payment_date'],
                amountNpr: (string) $validated['amount_npr'],
                method: $validated['payment_method'],
                referenceNo: $validated['reference_no'] ?? null,
            );

            $bank = BankAccount::find($validated['bank_account_id']);
            $cashPaymentLimit = IncomeTaxRules::cashPaymentLimitOn($validated['payment_date']);
            $isCashOverLimit = (($bank && $bank->is_cash) || $validated['payment_method'] === 'cash')
                && Money::gt((string) $validated['amount_npr'], $cashPaymentLimit);

            return response()->json([
                'data' => $payment,
                'compliance_warning' => $isCashOverLimit
                    ? 'IRD Sec 21 Warning: Cash salary disbursements above NPR '.number_format((float) $cashPaymentLimit).' risk tax disallowance. Prefer Bank Transfer / ConnectIPS.'
                    : null,
            ], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reversePayment(Request $request, PayrollPayment $payrollPayment): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $reversed = $this->payrollService->reversePayrollPayment(
                $payrollPayment,
                $validated['reversal_date'],
                $validated['reason'],
            );

            return response()->json(['data' => $reversed]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function depositsIndex(Request $request): JsonResponse
    {
        $query = PayrollStatutoryDeposit::with([
            'fiscalYear:id,code,name',
            'bankAccount:id,bank_name,account_name',
            'journalEntry:id,entry_number,entry_date',
            'attachments',
        ])->orderByDesc('deposit_date')->orderByDesc('id');

        if ($request->filled('fiscal_year_id')) {
            $query->where('fiscal_year_id', $request->integer('fiscal_year_id'));
        }
        if ($request->filled('deposit_type')) {
            $query->where('deposit_type', $request->string('deposit_type')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function storeDeposit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bs_period' => ['required', 'string', 'max:10', 'exists:fiscal_periods,period_code'],
            'deposit_type' => ['required', 'in:income_tax_tds,ssf,pf_gratuity'],
            'amount_npr' => ['required', 'numeric', 'gt:0'],
            'deposit_date' => ['required', 'date'],
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'voucher_or_etds_ref' => ['required', 'string', 'max:120'],
            'filing_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $deposit = $this->payrollService->recordStatutoryDeposit($validated);

            return response()->json(['data' => $deposit], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function settlementsIndex(Request $request): JsonResponse
    {
        $query = FinalSettlement::with([
            'employee:id,employee_code,full_name,pan_number,bank_name,bank_account_number',
            'contract:id,contract_number,employment_type,job_title,start_date,end_date,status',
            'bankAccount:id,bank_name,account_name',
            'journalEntry:id,entry_number',
            'paymentJournalEntry:id,entry_number',
        ])->orderByDesc('settlement_date')->orderByDesc('id');

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function storeSettlement(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employment_contract_id' => ['required', 'integer', 'exists:employment_contracts,id'],
            'settlement_date' => ['required', 'date'],
            'festival_allowance_due_npr' => ['nullable', 'numeric', 'min:0'],
            'leave_encashment_npr' => ['nullable', 'numeric', 'min:0'],
            'other_statutory_dues_npr' => ['nullable', 'numeric', 'min:0'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'final_payment_date' => ['nullable', 'date'],
            'mark_contract_completed' => ['boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $contract = EmploymentContract::findOrFail($validated['employment_contract_id']);
            $settlement = $this->payrollService->createFinalSettlement($contract, $validated);

            return response()->json(['data' => $settlement], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reports(Request $request, string $reportType): JsonResponse
    {
        $fiscalYearId = $request->filled('fiscal_year_id') ? $request->integer('fiscal_year_id') : null;
        $employeeId = $request->filled('employee_id') ? $request->integer('employee_id') : null;
        $bsPeriod = $request->filled('bs_period') ? $request->string('bs_period')->toString() : null;

        $data = match ($reportType) {
            'employee-history' => $this->reportService->employeePayrollHistory($employeeId, $fiscalYearId),
            'monthly-expenses' => $this->reportService->monthlySalaryExpenses($fiscalYearId),
            'attendance-hours' => $this->reportService->attendanceAndWorkingHours($employeeId, $bsPeriod),
            'tax-deposits' => $this->reportService->taxDeductionsAndDeposits($fiscalYearId),
            'ssf-contributions' => $this->reportService->ssfContributions($fiscalYearId),
            'festival-benefits' => $this->reportService->festivalAllowanceAndBenefits($fiscalYearId),
            'outstanding-salaries' => $this->reportService->outstandingSalaryPayments(),
            'contract-expiry' => $this->reportService->contractExpiryAndStatus($request->integer('within_days', 45)),
            default => null,
        };

        if ($data === null) {
            return response()->json(['message' => "Unknown payroll report type: {$reportType}"], 404);
        }

        return response()->json(['data' => $data]);
    }
}

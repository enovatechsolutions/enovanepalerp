<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimItem;
use App\Models\ExpenseClaimSettlement;
use App\Services\ExpenseClaimService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class ExpenseClaimController extends Controller
{
    public function __construct(private readonly ExpenseClaimService $expenseClaimService) {}

    public function index(Request $request): JsonResponse
    {
        $query = ExpenseClaim::with([
            'employee:id,employee_code,full_name,pan_number',
            'items.expenseAccount:id,code,name',
            'items.vendor:id,code,name,pan_number',
            'items.taxRate:id,code,name,rate',
            'items.tdsCategory:id,code,name,section_ref,rate',
            'settlements.bankAccount:id,account_name,is_cash',
            'settlements.journalEntry:id,entry_number',
            'journalEntry:id,entry_number,status',
            'attachments',
        ])->orderByDesc('claim_date')->orderByDesc('id');

        if ($request->filled('claim_type')) {
            $query->where('claim_type', $request->string('claim_type')->toString());
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        $claims = $query->get();

        $activeStatuses = [
            ExpenseClaim::STATUS_APPROVED,
            ExpenseClaim::STATUS_PARTIAL,
            ExpenseClaim::STATUS_SETTLED,
        ];

        $openEmployeePayable = '0.00';
        $openDirectorPayable = '0.00';
        $nonDeductibleAddBack = '0.00';
        $claimableVatTotal = '0.00';

        foreach ($claims as $claim) {
            if (! in_array($claim->status, $activeStatuses, true)) {
                continue;
            }
            $outstanding = Money::sub((string) $claim->net_reimbursable_npr, (string) $claim->settled_amount_npr, 2);
            if ($claim->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT) {
                $openDirectorPayable = Money::add($openDirectorPayable, $outstanding, 2);
            } else {
                $openEmployeePayable = Money::add($openEmployeePayable, $outstanding, 2);
            }

            $claimableVatTotal = Money::add($claimableVatTotal, (string) $claim->claimable_vat_amount_npr, 2);
            $summary = is_array($claim->ird_compliance_summary) ? $claim->ird_compliance_summary : [];
            $nonDeductibleAddBack = Money::add($nonDeductibleAddBack, (string) ($summary['non_deductible_add_back_npr'] ?? '0.00'), 2);
        }

        return response()->json([
            'data' => $claims,
            'summary' => [
                'open_employee_reimbursement_npr' => $openEmployeePayable,
                'open_due_to_director_npr' => $openDirectorPayable,
                'non_deductible_add_back_npr' => $nonDeductibleAddBack,
                'claimable_vat_npr' => $claimableVatTotal,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'claim_type' => ['required', 'in:employee_reimbursement,director_personal_payment'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'claimant_name' => ['nullable', 'string', 'max:150'],
            'claimant_pan' => ['nullable', 'string', 'max:30'],
            'claim_date' => ['required', 'date'],
            'title' => ['required', 'string', 'max:250'],
            'director_fund_source' => ['nullable', 'in:personal_bank_transfer,personal_card_or_wallet,personal_cash'],
            'director_payment_ref' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
            'approve_immediately' => ['boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.expense_date' => ['nullable', 'date'],
            'items.*.expense_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'items.*.vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'items.*.vendor_name' => ['nullable', 'string', 'max:150'],
            'items.*.vendor_pan' => ['nullable', 'string', 'max:30'],
            'items.*.vendor_invoice_no' => ['nullable', 'string', 'max:80'],
            'items.*.invoice_type' => ['required', 'in:'.implode(',', [
                ExpenseClaimItem::INVOICE_FULL_TAX,
                ExpenseClaimItem::INVOICE_ABBREVIATED_TAX,
                ExpenseClaimItem::INVOICE_PAN_BILL,
                ExpenseClaimItem::INVOICE_NO_BILL,
            ])],
            'items.*.buyer_pan_matches_company' => ['boolean'],
            'items.*.payment_method_by_claimant' => ['required', 'in:bank_transfer,card_wallet,cheque,cash'],
            'items.*.cash_exception_reason' => ['nullable', 'in:gov_payment,primary_farmer,no_banking_area,bank_holiday,direct_bank_deposit'],
            'items.*.is_personal_expense' => ['boolean'],
            'items.*.description' => ['required', 'string', 'max:300'],
            'items.*.subtotal_npr' => ['required', 'numeric', 'gt:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'items.*.vat_claimability' => ['nullable', 'in:full,partial,none'],
            'items.*.claimable_ratio' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'items.*.tds_category_id' => ['nullable', 'integer', 'exists:tds_categories,id'],
        ]);

        if (! empty($validated['approve_immediately']) && ! $request->user()->hasPermission('reimbursements.approve')) {
            return response()->json(['message' => 'Forbidden: missing reimbursements.approve permission.'], 403);
        }

        try {
            $claim = DB::transaction(function () use ($validated) {
                $claim = $this->expenseClaimService->createClaim($validated);

                return empty($validated['approve_immediately']) ? $claim : $this->expenseClaimService->approveClaim($claim);
            });

            return response()->json(['data' => $claim], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function approve(ExpenseClaim $expenseClaim): JsonResponse
    {
        try {
            return response()->json(['data' => $this->expenseClaimService->approveClaim($expenseClaim)]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, ExpenseClaim $expenseClaim): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:300'],
        ]);

        try {
            return response()->json([
                'data' => $this->expenseClaimService->reverseClaim($expenseClaim, $validated['reversal_date'], $validated['reason']),
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function settle(Request $request, ExpenseClaim $expenseClaim): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'settlement_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'in:bank_transfer,cheque,connectips,cash'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'amount_npr' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->expenseClaimService->settleClaim($expenseClaim, $validated);

            return response()->json([
                'data' => $result['settlement'],
                'compliance_warning' => $result['compliance_warning'],
            ], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverseSettlement(Request $request, ExpenseClaimSettlement $expenseClaimSettlement): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:300'],
        ]);

        try {
            return response()->json([
                'data' => $this->expenseClaimService->reverseSettlement(
                    $expenseClaimSettlement,
                    $validated['reversal_date'],
                    $validated['reason']
                ),
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}

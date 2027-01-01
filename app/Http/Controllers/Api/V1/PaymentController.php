<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Payment;
use App\Models\TdsEntry;
use App\Services\PaymentService;
use App\Support\IncomeTaxRules;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use LogicException;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $paymentService) {}

    public function index(Request $request): JsonResponse
    {
        $query = Payment::with([
            'client:id,code,name',
            'vendor:id,code,name',
            'bankAccount:id,account_name,currency_code',
            'allocations.allocatable',
            'journalEntry:id,entry_number',
            'attachments',
        ])
            ->orderByDesc('payment_date')
            ->orderByDesc('id');

        if ($request->filled('direction')) {
            $query->where('direction', $request->string('direction')->toString());
        }
        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->string('payment_method')->toString());
        }
        if ($request->filled('cheque_status')) {
            $query->where('cheque_status', $request->string('cheque_status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function storeReceipt(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'payment_date' => [Rule::requiredIf(fn (): bool => $request->input('payment_method') !== 'cheque'), 'nullable', 'date'],
            'payment_method' => ['nullable', 'in:bank_transfer,cheque,cash,connectips,wire'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'currency_code' => ['nullable', 'string', 'size:3', 'exists:currencies,code'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'],
            'allocations.*.cash_amount' => ['required', 'numeric', 'min:0'],
            'allocations.*.tds_amount' => ['nullable', 'numeric', 'min:0'],
            'allocations.*.tds_category_id' => ['nullable', 'integer', 'exists:tds_categories,id'],
        ], $this->chequeValidationRules($request)));

        try {
            $payment = $this->paymentService->recordClientReceipt($validated);

            return response()->json(['data' => $payment], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function storeDisbursement(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'vendor_id' => ['required', 'integer', 'exists:vendors,id'],
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'payment_date' => [Rule::requiredIf(fn (): bool => $request->input('payment_method') !== 'cheque'), 'nullable', 'date'],
            'payment_method' => ['nullable', 'in:bank_transfer,cheque,cash,connectips,wire'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'currency_code' => ['nullable', 'string', 'size:3', 'exists:currencies,code'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.purchase_invoice_id' => ['required', 'integer', 'exists:purchase_invoices,id'],
            'allocations.*.cash_amount' => ['required', 'numeric', 'gt:0'],
        ], $this->chequeValidationRules($request)));

        try {
            $payment = $this->paymentService->recordVendorPayment($validated);
            $bank = BankAccount::find($validated['bank_account_id']);
            $cashPaymentLimit = IncomeTaxRules::cashPaymentLimitOn($payment->payment_date->toDateString());
            $isCashOverLimit = $payment->status === Payment::STATUS_POSTED
                && (($bank && $bank->is_cash) || (($validated['payment_method'] ?? 'bank_transfer') === 'cash'))
                && Money::gt((string) $payment->base_net_cash_npr, $cashPaymentLimit);

            return response()->json([
                'data' => $payment,
                'compliance_warning' => $isCashOverLimit
                    ? 'IRD Sec 21 Warning: Single cash payments above NPR '.number_format((float) $cashPaymentLimit).' may be disallowed for income tax deduction. Prefer Bank Transfer, Cheque, or ConnectIPS.'
                    : null,
            ], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function clearCheque(Request $request, Payment $payment): JsonResponse
    {
        $validated = $request->validate([
            'cleared_date' => ['required', 'date'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $cleared = $this->paymentService->clearCheque($payment, $validated);

            return response()->json(['data' => $cleared]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function bounceCheque(Request $request, Payment $payment): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'bounce_date' => ['nullable', 'date'],
        ]);

        try {
            $bounced = $this->paymentService->markChequeBounced(
                $payment,
                $validated['reason'],
                $validated['bounce_date'] ?? null,
            );

            return response()->json(['data' => $bounced]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, Payment $payment): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:300'],
        ]);

        try {
            return response()->json([
                'data' => $this->paymentService->reversePayment($payment, $validated['reversal_date'], $validated['reason']),
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function tdsEntries(Request $request): JsonResponse
    {
        $query = TdsEntry::with(['party', 'tdsCategory:id,code,name,section_ref,rate'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id');

        if ($request->filled('direction')) {
            $query->where('direction', $request->string('direction')->toString());
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function settleTdsPayable(Request $request, TdsEntry $tdsEntry): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'settlement_date' => ['required', 'date'],
            'voucher_no' => ['required', 'string', 'max:100'],
        ]);

        try {
            $settled = $this->paymentService->settleTdsPayable(
                $tdsEntry,
                (int) $validated['bank_account_id'],
                $validated['settlement_date'],
                $validated['voucher_no'],
            );

            return response()->json(['data' => $settled]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function verifyTdsReceivable(Request $request, TdsEntry $tdsEntry): JsonResponse
    {
        $validated = $request->validate([
            'certificate_no' => ['required', 'string', 'max:100'],
        ]);

        try {
            return response()->json(['data' => $this->paymentService->verifyTdsReceivable($tdsEntry, $validated['certificate_no'])]);
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function undoTdsVerification(TdsEntry $tdsEntry): JsonResponse
    {
        try {
            return response()->json(['data' => $this->paymentService->undoTdsVerification($tdsEntry)]);
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function bankTransfer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'to_bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'transfer_date' => ['required', 'date'],
            'amount_npr' => ['required', 'numeric', 'gt:0'],
            'description' => ['required', 'string', 'max:300'],
        ]);

        try {
            $je = $this->paymentService->transferBetweenBanks(
                (int) $validated['from_bank_account_id'],
                (int) $validated['to_bank_account_id'],
                $validated['transfer_date'],
                (string) $validated['amount_npr'],
                $validated['description'],
            );

            return response()->json(['data' => $je], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function chequeValidationRules(Request $request): array
    {
        return [
            'cheque_number' => ['required_if:payment_method,cheque', 'nullable', 'string', 'max:60'],
            'cheque_bank_name' => ['nullable', 'string', 'max:120'],
            'cheque_date' => ['required_if:payment_method,cheque', 'nullable', 'date'],
            'cheque_received_date' => ['required_if:payment_method,cheque', 'nullable', 'date'],
            'cheque_cleared_date' => [
                Rule::requiredIf(
                    fn (): bool => $request->input('payment_method') === 'cheque'
                        && $request->input('cheque_status', 'cleared') === 'cleared'
                        && ! $request->filled('payment_date')
                ),
                'nullable',
                'date',
            ],
            'cheque_status' => ['nullable', 'in:pending,cleared'],
        ];
    }
}

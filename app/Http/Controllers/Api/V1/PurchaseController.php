<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DebitNote;
use App\Models\PurchaseInvoice;
use App\Services\PurchaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class PurchaseController extends Controller
{
    public function __construct(private readonly PurchaseService $purchaseService) {}

    public function index(Request $request): JsonResponse
    {
        $query = PurchaseInvoice::with([
            'vendor:id,code,name,pan_number,vendor_type,currency_code',
            'items.expenseAccount:id,code,name',
            'tdsCategory:id,code,name,rate',
            'journalEntry:id,entry_number,status',
            'attachments',
        ])->orderByDesc('bill_date')->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:vendors,id'],
            'vendor_invoice_number' => ['required', 'string', 'max:80'],
            'bill_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'purchase_type' => ['nullable', 'in:local,import,expense,reverse_charge_service'],
            'is_reverse_charge' => ['boolean'],
            'customs_declaration_no' => ['nullable', 'string', 'max:80'],
            'currency_code' => ['nullable', 'string', 'size:3', 'exists:currencies,code'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'tds_category_id' => ['nullable', 'integer', 'exists:tds_categories,id'],
            'notes' => ['nullable', 'string'],
            'post_immediately' => ['boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', 'integer', 'exists:items,id'],
            'items.*.description' => ['required', 'string', 'max:300'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'items.*.vat_claimability' => ['nullable', 'in:full,partial,none'],
            'items.*.claimable_ratio' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'items.*.expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);

        if (! empty($validated['post_immediately']) && ! $request->user()->hasPermission('purchases.post')) {
            return response()->json(['message' => 'Forbidden: missing purchases.post permission.'], 403);
        }

        try {
            $bill = DB::transaction(function () use ($validated) {
                $bill = $this->purchaseService->createPurchase($validated);

                return empty($validated['post_immediately']) ? $bill : $this->purchaseService->postPurchase($bill);
            });

            return response()->json(['data' => $bill], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function post(PurchaseInvoice $purchaseInvoice): JsonResponse
    {
        try {
            return response()->json(['data' => $this->purchaseService->postPurchase($purchaseInvoice)]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, PurchaseInvoice $purchaseInvoice): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:300'],
        ]);

        try {
            return response()->json([
                'data' => $this->purchaseService->reversePurchase($purchaseInvoice, $validated['reversal_date'], $validated['reason']),
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function debitNotes(): JsonResponse
    {
        $notes = DebitNote::with(['vendor:id,code,name', 'purchaseInvoice:id,bill_number', 'items'])
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $notes]);
    }

    public function storeDebitNote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'purchase_invoice_id' => ['required', 'integer', 'exists:purchase_invoices,id'],
            'note_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:300'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', 'integer', 'exists:items,id'],
            'items.*.description' => ['required', 'string', 'max:300'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'items.*.vat_claimability' => ['nullable', 'in:full,partial,none'],
            'items.*.claimable_ratio' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'items.*.expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);

        try {
            $dn = $this->purchaseService->createAndPostDebitNote($validated);

            return response()->json(['data' => $dn], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}

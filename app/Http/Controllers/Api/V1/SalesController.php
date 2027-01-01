<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\CreditNote;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Services\SalesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class SalesController extends Controller
{
    public function __construct(private readonly SalesService $salesService) {}

    public function quotations(): JsonResponse
    {
        $rows = Quotation::with(['client:id,code,name,currency_code', 'items'])
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function storeQuotation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'quotation_date' => ['required', 'date'],
            'valid_until' => ['nullable', 'date'],
            'supply_type' => ['required', 'in:domestic_taxable,export_zero_rated,exempt'],
            'currency_code' => ['nullable', 'string', 'size:3', 'exists:currencies,code'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', 'integer', 'exists:items,id'],
            'items.*.description' => ['required', 'string', 'max:300'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
        ]);

        try {
            $quotation = $this->salesService->createQuotation($validated);

            return response()->json(['data' => $quotation], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function convertQuotation(Request $request, Quotation $quotation): JsonResponse
    {
        $validated = $request->validate([
            'invoice_date' => ['required', 'date'],
        ]);

        try {
            $invoice = $this->salesService->convertQuotationToInvoice($quotation, $validated['invoice_date']);

            return response()->json(['data' => $invoice], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function invoices(Request $request): JsonResponse
    {
        $query = SalesInvoice::with(['client:id,code,name,email,pan_number,vat_number,address,city,client_type,currency_code', 'items', 'journalEntry:id,entry_number,status', 'attachments.billShares'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->string('payment_status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function showInvoice(SalesInvoice $salesInvoice): JsonResponse
    {
        return response()->json([
            'data' => [
                'invoice' => $salesInvoice->load(['client', 'items', 'journalEntry:id,entry_number,status', 'attachments.billShares']),
                'company' => CompanySetting::current(),
            ],
        ]);
    }

    public function storeInvoice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'supply_type' => ['required', 'in:domestic_taxable,export_zero_rated,exempt'],
            'currency_code' => ['nullable', 'string', 'size:3', 'exists:currencies,code'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string'],
            'post_immediately' => ['boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', 'integer', 'exists:items,id'],
            'items.*.description' => ['required', 'string', 'max:300'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'items.*.revenue_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);

        if (! empty($validated['post_immediately']) && ! $request->user()->hasPermission('sales.post')) {
            return response()->json(['message' => 'Forbidden: missing sales.post permission.'], 403);
        }

        try {
            $invoice = DB::transaction(function () use ($validated) {
                $invoice = $this->salesService->createInvoice($validated);

                return empty($validated['post_immediately']) ? $invoice : $this->salesService->postInvoice($invoice);
            });

            return response()->json(['data' => $invoice], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function postInvoice(SalesInvoice $salesInvoice): JsonResponse
    {
        try {
            return response()->json(['data' => $this->salesService->postInvoice($salesInvoice)]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverseInvoice(Request $request, SalesInvoice $salesInvoice): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:300'],
        ]);

        try {
            return response()->json([
                'data' => $this->salesService->reverseInvoice($salesInvoice, $validated['reversal_date'], $validated['reason']),
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function creditNotes(): JsonResponse
    {
        $notes = CreditNote::with(['client:id,code,name', 'salesInvoice:id,invoice_number', 'items'])
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $notes]);
    }

    public function storeCreditNote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'],
            'note_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:300'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', 'integer', 'exists:items,id'],
            'items.*.description' => ['required', 'string', 'max:300'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'items.*.revenue_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);

        try {
            $cn = $this->salesService->createAndPostCreditNote($validated);

            return response()->json(['data' => $cn], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}

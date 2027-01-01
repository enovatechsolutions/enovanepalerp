<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BankStatementLine;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\ExpenseClaim;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\VatReturn;
use App\Services\JournalPostingService;
use App\Services\JournalReversalService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;

class JournalEntryController extends Controller
{
    public function __construct(
        private readonly JournalPostingService $journalService,
        private readonly JournalReversalService $reversalService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = JournalEntry::with([
            'lines.account:id,code,name',
            'lines.client:id,name',
            'lines.vendor:id,name',
            'fiscalPeriod:id,period_code,month_name',
            'attachments',
        ])
            ->orderByDesc('entry_date')
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('vat_period')) {
            $query->where('vat_period', $request->string('vat_period')->toString());
        }

        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(function ($q) use ($term) {
                $q->where('entry_number', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%")
                    ->orWhere('bs_date', 'like', "%{$term}%")
                    ->orWhereHas('lines', function ($line) use ($term) {
                        $line->where('description', 'like', "%{$term}%")
                            ->orWhereHas('client', fn ($client) => $client->where('name', 'like', "%{$term}%"))
                            ->orWhereHas('vendor', fn ($vendor) => $vendor->where('name', 'like', "%{$term}%"))
                            ->orWhereHas('account', fn ($account) => $account->where('name', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%"));
                    });
            });
        }

        $entries = $query->limit(100)->get();
        $sourcesByKey = $this->loadSourcesMap($entries, false);

        $entries->each(function (JournalEntry $entry) use ($sourcesByKey): void {
            $source = $this->lookupSource($entry, $sourcesByKey);
            $entry->setAttribute('source_summary', $this->buildSourceSummary($entry, $source));
            $entry->setAttribute('corrected_elsewhere', $this->reversalService->correctedElsewhere($entry));
        });

        return response()->json(['data' => $entries]);
    }

    public function show(JournalEntry $journalEntry): JsonResponse
    {
        $journalEntry->load([
            'lines.account',
            'lines.client',
            'lines.vendor',
            'fiscalYear',
            'fiscalPeriod',
            'reversesEntry:id,entry_number,entry_date,bs_date,description,status',
            'reversedByEntry:id,entry_number,entry_date,bs_date,description,status',
            'creator:id,name',
            'poster:id,name',
            'attachments',
        ]);

        $sourcesByKey = $this->loadSourcesMap(collect([$journalEntry]), true);
        $source = $this->lookupSource($journalEntry, $sourcesByKey);

        $journalEntry->setAttribute('source_summary', $this->buildSourceSummary($journalEntry, $source));
        $journalEntry->setAttribute('source_detail', $this->buildSourceDetail($journalEntry, $source));
        $journalEntry->setAttribute('corrected_elsewhere', $this->reversalService->correctedElsewhere($journalEntry));

        return response()->json([
            'data' => $journalEntry,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entry_date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:500'],
            'post_immediately' => ['boolean'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.description' => ['nullable', 'string', 'max:300'],
            'lines.*.debit_npr' => ['required', 'numeric', 'min:0'],
            'lines.*.credit_npr' => ['required', 'numeric', 'min:0'],
        ]);

        if (! empty($validated['post_immediately']) && ! $request->user()->hasPermission('journals.post')) {
            return response()->json(['message' => 'Forbidden: missing journals.post permission.'], 403);
        }

        try {
            $entry = ! empty($validated['post_immediately'])
                ? $this->journalService->createAndPost($validated['entry_date'], $validated['description'], $validated['lines'])
                : $this->journalService->createDraft($validated['entry_date'], $validated['description'], $validated['lines']);

            return response()->json(['data' => $entry], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function post(JournalEntry $journalEntry): JsonResponse
    {
        try {
            $posted = $this->journalService->postEntry($journalEntry);

            return response()->json(['data' => $posted]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, JournalEntry $journalEntry): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:300'],
        ]);

        try {
            $reversal = $this->reversalService->reverse(
                $journalEntry,
                $validated['reversal_date'],
                $validated['reason']
            );

            return response()->json(['data' => $reversal], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function generalLedger(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer', 'exists:accounts,id'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
        ]);

        $account = Account::findOrFail($validated['account_id']);
        $fromDate = $validated['from_date'] ?? null;
        $toDate = $validated['to_date'] ?? null;

        $baseQuery = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.account_id', $account->id)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED]);

        $openingBalance = '0.00';
        if ($fromDate) {
            $prior = (clone $baseQuery)
                ->where('journal_entries.entry_date', '<', $fromDate)
                ->selectRaw('COALESCE(SUM(debit_npr), 0) as debits, COALESCE(SUM(credit_npr), 0) as credits')
                ->first();
            $openingBalance = $account->normal_balance === 'debit'
                ? Money::round(Money::sub((string) ($prior->debits ?? '0'), (string) ($prior->credits ?? '0')), 2)
                : Money::round(Money::sub((string) ($prior->credits ?? '0'), (string) ($prior->debits ?? '0')), 2);
        }

        $periodQuery = (clone $baseQuery)
            ->select([
                'journal_entry_lines.*',
                'journal_entries.entry_number',
                'journal_entries.entry_date',
                'journal_entries.bs_date',
                'journal_entries.description as entry_description',
                'journal_entries.status as entry_status',
            ])
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.id')
            ->orderBy('journal_entry_lines.line_number');

        if ($fromDate) {
            $periodQuery->where('journal_entries.entry_date', '>=', $fromDate);
        }
        if ($toDate) {
            $periodQuery->where('journal_entries.entry_date', '<=', $toDate);
        }

        $running = $openingBalance;
        $rows = $periodQuery->get()->map(function ($row) use (&$running, $account) {
            $delta = $account->normal_balance === 'debit'
                ? Money::sub($row->debit_npr, $row->credit_npr, 2)
                : Money::sub($row->credit_npr, $row->debit_npr, 2);
            $running = Money::round(Money::add($running, $delta, 4), 2);

            return [
                'id' => $row->id,
                'journal_entry_id' => $row->journal_entry_id,
                'entry_number' => $row->entry_number,
                'entry_date' => $row->entry_date,
                'bs_date' => $row->bs_date,
                'description' => $row->description ?: $row->entry_description,
                'debit_npr' => Money::round($row->debit_npr, 2),
                'credit_npr' => Money::round($row->credit_npr, 2),
                'running_balance_npr' => $running,
                'entry_status' => $row->entry_status,
            ];
        });

        return response()->json([
            'account' => $account,
            'opening_balance_npr' => $openingBalance,
            'closing_balance_npr' => $running,
            'entries' => $rows,
        ]);
    }

    /**
     * @param  Collection<int, JournalEntry>  $entries
     * @return array<string, array<int, mixed>>
     */
    private function loadSourcesMap(Collection $entries, bool $detailed): array
    {
        $map = [];
        $grouped = $entries
            ->filter(fn (JournalEntry $e): bool => ! empty($e->source_type) && ! empty($e->source_id))
            ->groupBy('source_type');

        foreach ($grouped as $sourceType => $group) {
            $ids = $group->pluck('source_id')->unique()->values()->all();

            if ($sourceType === SalesInvoice::class) {
                $relations = $detailed
                    ? ['client:id,name,pan_number,client_type,email,phone,city,country', 'items.revenueAccount:id,code,name']
                    : ['client:id,name,pan_number', 'items:id,sales_invoice_id,description'];
                $map[$sourceType] = SalesInvoice::with($relations)->whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === PurchaseInvoice::class) {
                $relations = $detailed
                    ? ['vendor:id,name,pan_number,vendor_type', 'tdsCategory:id,code,name,section_ref', 'items.expenseAccount:id,code,name']
                    : ['vendor:id,name,pan_number', 'items:id,purchase_invoice_id,description'];
                $map[$sourceType] = PurchaseInvoice::with($relations)->whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === CreditNote::class) {
                $relations = $detailed
                    ? ['client:id,name,pan_number', 'salesInvoice:id,invoice_number', 'items.revenueAccount:id,code,name']
                    : ['client:id,name,pan_number', 'salesInvoice:id,invoice_number', 'items:id,credit_note_id,description'];
                $map[$sourceType] = CreditNote::with($relations)->whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === DebitNote::class) {
                $relations = $detailed
                    ? ['vendor:id,name,pan_number', 'purchaseInvoice:id,bill_number', 'items.expenseAccount:id,code,name']
                    : ['vendor:id,name,pan_number', 'purchaseInvoice:id,bill_number', 'items:id,debit_note_id,description'];
                $map[$sourceType] = DebitNote::with($relations)->whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === ExpenseClaim::class) {
                $relations = $detailed
                    ? ['items.expenseAccount:id,code,name', 'employee:id,full_name,pan_number']
                    : ['items:id,expense_claim_id,description,vendor_name'];
                $map[$sourceType] = ExpenseClaim::with($relations)->whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === Payment::class) {
                $relations = $detailed
                    ? ['client:id,name,pan_number', 'vendor:id,name,pan_number', 'bankAccount:id,account_name,bank_name,currency_code', 'allocations.allocatable']
                    : ['client:id,name,pan_number', 'vendor:id,name,pan_number', 'bankAccount:id,account_name,currency_code', 'allocations.allocatable'];
                $map[$sourceType] = Payment::with($relations)->whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === FixedAsset::class) {
                $map[$sourceType] = FixedAsset::whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === PayrollRun::class) {
                $map[$sourceType] = PayrollRun::whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === VatReturn::class) {
                $map[$sourceType] = VatReturn::whereIn('id', $ids)->get()->keyBy('id')->all();
            } elseif ($sourceType === BankStatementLine::class) {
                $map[$sourceType] = BankStatementLine::whereIn('id', $ids)->get()->keyBy('id')->all();
            }
        }

        return $map;
    }

    /**
     * @param  array<string, array<int, mixed>>  $sourcesByKey
     */
    private function lookupSource(JournalEntry $entry, array $sourcesByKey): mixed
    {
        if (empty($entry->source_type) || empty($entry->source_id)) {
            return null;
        }

        return $sourcesByKey[$entry->source_type][$entry->source_id] ?? null;
    }

    /**
     * @return array{
     *     category: string,
     *     source_label: string,
     *     doc_number: ?string,
     *     party_name: ?string,
     *     party_pan: ?string,
     *     item_titles: array<int, string>,
     *     items_preview: ?string
     * }
     */
    private function buildSourceSummary(JournalEntry $entry, mixed $source): array
    {
        if ($source instanceof SalesInvoice) {
            $titles = $source->items->pluck('description')->filter()->unique()->values()->all();

            return [
                'category' => 'sales',
                'source_label' => 'Sales Invoice',
                'doc_number' => $source->invoice_number,
                'party_name' => $source->client?->name,
                'party_pan' => $source->client?->pan_number,
                'item_titles' => $titles,
                'items_preview' => $this->joinPreview($titles),
            ];
        }

        if ($source instanceof CreditNote) {
            $titles = $source->items->pluck('description')->filter()->unique()->values()->all();

            return [
                'category' => 'sales',
                'source_label' => 'Credit Note',
                'doc_number' => $source->credit_note_number,
                'party_name' => $source->client?->name,
                'party_pan' => $source->client?->pan_number,
                'item_titles' => $titles,
                'items_preview' => $this->joinPreview($titles),
            ];
        }

        if ($source instanceof PurchaseInvoice) {
            $titles = $source->items->pluck('description')->filter()->unique()->values()->all();

            return [
                'category' => 'purchase',
                'source_label' => 'Purchase Bill',
                'doc_number' => $source->bill_number,
                'party_name' => $source->vendor?->name,
                'party_pan' => $source->vendor?->pan_number,
                'item_titles' => $titles,
                'items_preview' => $this->joinPreview($titles),
            ];
        }

        if ($source instanceof DebitNote) {
            $titles = $source->items->pluck('description')->filter()->unique()->values()->all();

            return [
                'category' => 'purchase',
                'source_label' => 'Debit Note',
                'doc_number' => $source->debit_note_number,
                'party_name' => $source->vendor?->name,
                'party_pan' => $source->vendor?->pan_number,
                'item_titles' => $titles,
                'items_preview' => $this->joinPreview($titles),
            ];
        }

        if ($source instanceof ExpenseClaim) {
            $titles = $source->items->pluck('description')->filter()->unique()->values()->all();
            $vendorNames = $source->items->pluck('vendor_name')->filter()->unique()->values()->all();
            $party = count($vendorNames) > 0 ? implode(', ', array_slice($vendorNames, 0, 2)) : $source->claimant_name;

            return [
                'category' => 'claim',
                'source_label' => $source->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT
                    ? 'Director Payment Claim'
                    : 'Expense Claim',
                'doc_number' => $source->claim_number,
                'party_name' => $party,
                'party_pan' => $source->claimant_pan,
                'item_titles' => $titles,
                'items_preview' => $this->joinPreview($titles),
            ];
        }

        if ($source instanceof Payment) {
            $docs = $source->allocations->map(function ($alloc): ?string {
                $target = $alloc->allocatable;
                if ($target instanceof SalesInvoice) {
                    return $target->invoice_number;
                }
                if ($target instanceof PurchaseInvoice) {
                    return $target->bill_number;
                }

                return null;
            })->filter()->unique()->values()->all();

            return [
                'category' => 'payment',
                'source_label' => $source->direction === Payment::DIRECTION_RECEIPT ? 'Client Receipt' : 'Vendor Payment',
                'doc_number' => $source->payment_number,
                'party_name' => $source->client?->name ?? $source->vendor?->name,
                'party_pan' => $source->client?->pan_number ?? $source->vendor?->pan_number,
                'item_titles' => $docs,
                'items_preview' => count($docs) > 0
                    ? 'Allocated: '.implode(', ', $docs)
                    : ($source->bankAccount?->account_name ?? null),
            ];
        }

        if ($source instanceof FixedAsset) {
            return [
                'category' => 'other',
                'source_label' => 'Fixed Asset',
                'doc_number' => $source->asset_code ?? null,
                'party_name' => $source->name ?? null,
                'party_pan' => null,
                'item_titles' => array_filter([$source->name ?? null]),
                'items_preview' => $source->name ?? null,
            ];
        }

        if ($source instanceof PayrollRun) {
            return [
                'category' => 'other',
                'source_label' => 'Payroll Run',
                'doc_number' => $source->payroll_number ?? null,
                'party_name' => null,
                'party_pan' => null,
                'item_titles' => [],
                'items_preview' => $source->bs_period ? "Payroll Period {$source->bs_period}" : null,
            ];
        }

        if ($source instanceof VatReturn) {
            return [
                'category' => 'other',
                'source_label' => 'VAT Settlement',
                'doc_number' => $source->bs_period ?? null,
                'party_name' => 'Inland Revenue Department',
                'party_pan' => null,
                'item_titles' => [],
                'items_preview' => $source->bs_period ? "VAT Period {$source->bs_period}" : null,
            ];
        }

        if ($source instanceof BankStatementLine) {
            return [
                'category' => 'other',
                'source_label' => 'Bank Reconciliation',
                'doc_number' => $source->reference_no ?? null,
                'party_name' => null,
                'party_pan' => null,
                'item_titles' => array_filter([$source->description ?? null]),
                'items_preview' => $source->description ?? null,
            ];
        }

        $lineMemos = $entry->lines->pluck('description')->filter()->unique()->values()->all();
        $lineParty = $entry->lines->map(fn ($l) => $l->client?->name ?? $l->vendor?->name)->filter()->first();

        return [
            'category' => empty($entry->source_type) ? 'manual' : 'other',
            'source_label' => empty($entry->source_type) ? 'Manual Journal' : class_basename($entry->source_type),
            'doc_number' => null,
            'party_name' => $lineParty,
            'party_pan' => null,
            'item_titles' => $lineMemos,
            'items_preview' => $this->joinPreview($lineMemos),
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    private function buildSourceDetail(JournalEntry $entry, mixed $source): ?array
    {
        if ($source instanceof SalesInvoice) {
            return [
                'kind' => 'sales_invoice',
                'doc_number' => $source->invoice_number,
                'date_ad' => $source->invoice_date?->format('Y-m-d'),
                'bs_date' => $source->bs_date,
                'due_date' => $source->due_date?->format('Y-m-d'),
                'supply_type' => $source->supply_type,
                'currency_code' => $source->currency_code,
                'exchange_rate' => $source->exchange_rate,
                'status' => $source->status,
                'payment_status' => $source->payment_status,
                'notes' => $source->notes,
                'party' => $source->client ? [
                    'name' => $source->client->name,
                    'pan_number' => $source->client->pan_number,
                    'type' => $source->client->client_type,
                    'email' => $source->client->email,
                    'phone' => $source->client->phone,
                    'location' => trim(($source->client->city ?? '').', '.($source->client->country ?? ''), ', '),
                ] : null,
                'totals' => [
                    'subtotal' => $source->subtotal,
                    'discount_total' => $source->discount_total,
                    'taxable_amount' => $source->taxable_amount,
                    'zero_rated_amount' => $source->zero_rated_amount,
                    'exempt_amount' => $source->exempt_amount,
                    'vat_amount' => $source->vat_amount,
                    'grand_total' => $source->grand_total,
                    'base_grand_total' => $source->base_grand_total,
                    'paid_amount' => $source->paid_amount,
                    'credited_amount' => $source->credited_amount,
                ],
                'items' => $source->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit' => $item->unit,
                    'unit_price' => $item->unit_price,
                    'discount_amount' => $item->discount_amount,
                    'tax_name' => $item->tax_name_snapshot,
                    'tax_rate' => $item->tax_rate_snapshot,
                    'line_subtotal' => $item->line_subtotal,
                    'tax_amount' => $item->tax_amount,
                    'line_total' => $item->line_total,
                    'base_line_total' => $item->base_line_total,
                    'account' => $item->revenueAccount ? "{$item->revenueAccount->code} — {$item->revenueAccount->name}" : null,
                ])->values()->all(),
            ];
        }

        if ($source instanceof PurchaseInvoice) {
            return [
                'kind' => 'purchase_invoice',
                'doc_number' => $source->bill_number,
                'vendor_invoice_number' => $source->vendor_invoice_number,
                'date_ad' => $source->bill_date?->format('Y-m-d'),
                'bs_date' => $source->bs_date,
                'due_date' => $source->due_date?->format('Y-m-d'),
                'purchase_type' => $source->purchase_type,
                'is_reverse_charge' => $source->is_reverse_charge,
                'customs_declaration_no' => $source->customs_declaration_no,
                'currency_code' => $source->currency_code,
                'exchange_rate' => $source->exchange_rate,
                'status' => $source->status,
                'payment_status' => $source->payment_status,
                'notes' => $source->notes,
                'tds_category' => $source->tdsCategory ? [
                    'code' => $source->tdsCategory->code,
                    'name' => $source->tdsCategory->name,
                    'section_ref' => $source->tdsCategory->section_ref,
                ] : null,
                'party' => $source->vendor ? [
                    'name' => $source->vendor->name,
                    'pan_number' => $source->vendor->pan_number,
                    'type' => $source->vendor->vendor_type,
                ] : null,
                'totals' => [
                    'taxable_amount' => $source->taxable_amount,
                    'exempt_amount' => $source->exempt_amount,
                    'input_vat_total' => $source->input_vat_total,
                    'claimable_vat_amount' => $source->claimable_vat_amount,
                    'non_claimable_vat_amount' => $source->non_claimable_vat_amount,
                    'reverse_charge_vat_amount' => $source->reverse_charge_vat_amount,
                    'tds_rate_snapshot' => $source->tds_rate_snapshot,
                    'tds_amount' => $source->tds_amount,
                    'grand_total' => $source->grand_total,
                    'net_payable_amount' => $source->net_payable_amount,
                    'base_net_payable_amount' => $source->base_net_payable_amount,
                    'paid_amount' => $source->paid_amount,
                ],
                'items' => $source->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit' => $item->unit,
                    'unit_price' => $item->unit_price,
                    'tax_name' => $item->tax_name_snapshot,
                    'tax_rate' => $item->tax_rate_snapshot,
                    'vat_claimability' => $item->vat_claimability,
                    'claimable_ratio' => $item->claimable_ratio_snapshot,
                    'line_subtotal' => $item->line_subtotal,
                    'tax_amount' => $item->tax_amount,
                    'claimable_vat_amount' => $item->claimable_vat_amount,
                    'non_claimable_vat_amount' => $item->non_claimable_vat_amount,
                    'line_total' => $item->line_total,
                    'base_line_total' => $item->base_line_total,
                    'account' => $item->expenseAccount ? "{$item->expenseAccount->code} — {$item->expenseAccount->name}" : null,
                ])->values()->all(),
            ];
        }

        if ($source instanceof ExpenseClaim) {
            return [
                'kind' => 'expense_claim',
                'doc_number' => $source->claim_number,
                'claim_type' => $source->claim_type,
                'title' => $source->title,
                'claimant_name' => $source->claimant_name,
                'claimant_pan' => $source->claimant_pan,
                'date_ad' => $source->claim_date?->format('Y-m-d'),
                'bs_date' => $source->bs_date,
                'director_fund_source' => $source->director_fund_source,
                'director_payment_ref' => $source->director_payment_ref,
                'status' => $source->status,
                'notes' => $source->notes,
                'totals' => [
                    'taxable_amount_npr' => $source->taxable_amount_npr,
                    'exempt_amount_npr' => $source->exempt_amount_npr,
                    'claimable_vat_amount_npr' => $source->claimable_vat_amount_npr,
                    'non_claimable_vat_amount_npr' => $source->non_claimable_vat_amount_npr,
                    'tds_amount_npr' => $source->tds_amount_npr,
                    'gross_amount_npr' => $source->gross_amount_npr,
                    'net_reimbursable_npr' => $source->net_reimbursable_npr,
                    'settled_amount_npr' => $source->settled_amount_npr,
                ],
                'items' => $source->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'expense_date' => $item->expense_date?->format('Y-m-d'),
                    'bs_date' => $item->bs_date,
                    'vendor_name' => $item->vendor_name,
                    'vendor_pan' => $item->vendor_pan,
                    'vendor_invoice_no' => $item->vendor_invoice_no,
                    'invoice_type' => $item->invoice_type,
                    'description' => $item->description,
                    'subtotal_npr' => $item->subtotal_npr,
                    'vat_amount_npr' => $item->vat_amount_npr,
                    'vat_claimability' => $item->vat_claimability,
                    'claimable_vat_npr' => $item->claimable_vat_npr,
                    'non_claimable_vat_npr' => $item->non_claimable_vat_npr,
                    'tds_amount_npr' => $item->tds_amount_npr,
                    'gross_amount_npr' => $item->gross_amount_npr,
                    'net_reimbursable_npr' => $item->net_reimbursable_npr,
                    'account' => $item->expenseAccount ? "{$item->expenseAccount->code} — {$item->expenseAccount->name}" : null,
                ])->values()->all(),
            ];
        }

        if ($source instanceof Payment) {
            return [
                'kind' => 'payment',
                'doc_number' => $source->payment_number,
                'direction' => $source->direction,
                'date_ad' => $source->payment_date?->format('Y-m-d'),
                'bs_date' => $source->bs_date,
                'payment_method' => $source->payment_method,
                'reference_no' => $source->reference_no,
                'currency_code' => $source->currency_code,
                'exchange_rate' => $source->exchange_rate,
                'status' => $source->status,
                'notes' => $source->notes,
                'party' => $source->client
                    ? ['name' => $source->client->name, 'pan_number' => $source->client->pan_number, 'role' => 'Client']
                    : ($source->vendor
                        ? ['name' => $source->vendor->name, 'pan_number' => $source->vendor->pan_number, 'role' => 'Vendor']
                        : null),
                'bank_account' => $source->bankAccount ? [
                    'name' => $source->bankAccount->account_name,
                    'bank_name' => $source->bankAccount->bank_name,
                    'currency_code' => $source->bankAccount->currency_code,
                ] : null,
                'totals' => [
                    'gross_settled_amount' => $source->gross_settled_amount,
                    'tds_amount' => $source->tds_amount,
                    'net_cash_amount' => $source->net_cash_amount,
                    'base_net_cash_npr' => $source->base_net_cash_npr,
                    'base_tds_npr' => $source->base_tds_npr,
                    'fx_gain_loss_npr' => $source->fx_gain_loss_npr,
                ],
                'allocations' => $source->allocations->map(function ($alloc): array {
                    $target = $alloc->allocatable;
                    $docNumber = null;
                    $docType = class_basename($alloc->allocatable_type);

                    if ($target instanceof SalesInvoice) {
                        $docNumber = $target->invoice_number;
                        $docType = 'Sales Invoice';
                    } elseif ($target instanceof PurchaseInvoice) {
                        $docNumber = $target->bill_number;
                        $docType = 'Purchase Bill';
                    }

                    return [
                        'id' => $alloc->id,
                        'doc_type' => $docType,
                        'doc_number' => $docNumber,
                        'cash_allocated_amount' => $alloc->cash_allocated_amount,
                        'tds_allocated_amount' => $alloc->tds_allocated_amount,
                        'total_settled_amount' => $alloc->total_settled_amount,
                        'fx_gain_loss_npr' => $alloc->fx_gain_loss_npr,
                    ];
                })->values()->all(),
            ];
        }

        if ($source instanceof CreditNote) {
            return [
                'kind' => 'credit_note',
                'doc_number' => $source->credit_note_number,
                'ref_doc_number' => $source->salesInvoice?->invoice_number,
                'date_ad' => $source->note_date?->format('Y-m-d'),
                'bs_date' => $source->bs_date,
                'reason' => $source->reason,
                'currency_code' => $source->currency_code,
                'party' => $source->client ? [
                    'name' => $source->client->name,
                    'pan_number' => $source->client->pan_number,
                ] : null,
                'totals' => [
                    'taxable_amount' => $source->taxable_amount,
                    'vat_amount' => $source->vat_amount,
                    'grand_total' => $source->grand_total,
                    'base_grand_total' => $source->base_grand_total,
                ],
                'items' => $source->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_subtotal' => $item->line_subtotal,
                    'tax_amount' => $item->tax_amount,
                    'line_total' => $item->line_total,
                ])->values()->all(),
            ];
        }

        if ($source instanceof DebitNote) {
            return [
                'kind' => 'debit_note',
                'doc_number' => $source->debit_note_number,
                'ref_doc_number' => $source->purchaseInvoice?->bill_number,
                'date_ad' => $source->note_date?->format('Y-m-d'),
                'bs_date' => $source->bs_date,
                'reason' => $source->reason,
                'currency_code' => $source->currency_code,
                'party' => $source->vendor ? [
                    'name' => $source->vendor->name,
                    'pan_number' => $source->vendor->pan_number,
                ] : null,
                'totals' => [
                    'taxable_amount' => $source->taxable_amount,
                    'claimable_vat_amount' => $source->claimable_vat_amount,
                    'non_claimable_vat_amount' => $source->non_claimable_vat_amount,
                    'grand_total' => $source->grand_total,
                    'base_grand_total' => $source->base_grand_total,
                ],
                'items' => $source->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_subtotal' => $item->line_subtotal,
                    'claimable_vat_amount' => $item->claimable_vat_amount,
                    'line_total' => $item->line_total,
                ])->values()->all(),
            ];
        }

        return null;
    }

    /**
     * @param  array<int, string>  $titles
     */
    private function joinPreview(array $titles): ?string
    {
        if (count($titles) === 0) {
            return null;
        }

        $slice = array_slice($titles, 0, 2);
        $preview = implode(', ', $slice);

        if (count($titles) > 2) {
            $preview .= ' +'.(count($titles) - 2).' more';
        }

        return $preview;
    }
}

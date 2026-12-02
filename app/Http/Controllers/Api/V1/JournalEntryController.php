<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\JournalPostingService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class JournalEntryController extends Controller
{
    public function __construct(private readonly JournalPostingService $journalService) {}

    public function index(Request $request): JsonResponse
    {
        $query = JournalEntry::with(['lines.account:id,code,name', 'fiscalPeriod:id,period_code,month_name', 'attachments'])
            ->orderByDesc('entry_date')
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('vat_period')) {
            $query->where('vat_period', $request->string('vat_period')->toString());
        }

        return response()->json(['data' => $query->limit(100)->get()]);
    }

    public function show(JournalEntry $journalEntry): JsonResponse
    {
        return response()->json([
            'data' => $journalEntry->load(['lines.account', 'fiscalYear', 'fiscalPeriod', 'reversesEntry', 'reversedByEntry', 'attachments']),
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
            $reversal = $this->journalService->reverseEntry(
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
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Services\BankReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class BankReconciliationController extends Controller
{
    public function __construct(private readonly BankReconciliationService $brsService) {}

    public function index(Request $request): JsonResponse
    {
        $query = BankStatement::with(['bankAccount.coaAccount:id,code,name', 'lines.matchedJournalLine.journalEntry:id,entry_number,entry_date,bs_date', 'attachments'])
            ->orderByDesc('to_date')
            ->orderByDesc('id');

        if ($request->filled('bank_account_id')) {
            $query->where('bank_account_id', $request->integer('bank_account_id'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date'],
            'opening_balance' => ['required', 'numeric'],
            'closing_balance' => ['required', 'numeric'],
            'notes' => ['nullable', 'string'],
            'auto_match' => ['boolean'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.transaction_date' => ['required', 'date'],
            'lines.*.reference_no' => ['nullable', 'string', 'max:100'],
            'lines.*.description' => ['required', 'string', 'max:300'],
            'lines.*.debit_amount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit_amount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.running_balance' => ['nullable', 'numeric'],
            'lines.*.explanation' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $statement = $this->brsService->createStatement($validated);
            $matchedCount = 0;
            if (! empty($validated['auto_match'])) {
                $auto = $this->brsService->autoMatch($statement);
                $statement = $auto['statement'];
                $matchedCount = $auto['matched_count'];
            }

            return response()->json([
                'data' => $this->brsService->computeBrsSummary($statement),
                'auto_matched_count' => $matchedCount,
            ], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function show(BankStatement $bankStatement): JsonResponse
    {
        $summary = $this->brsService->computeBrsSummary($bankStatement);
        $summary['unmatched_book_lines'] = $this->brsService
            ->unmatchedBookLines($bankStatement->bankAccount, $bankStatement->to_date->toDateString())
            ->map(fn ($l) => [
                'id' => $l->id,
                'entry_number' => $l->journalEntry->entry_number,
                'entry_date' => $l->journalEntry->entry_date->toDateString(),
                'bs_date' => $l->journalEntry->bs_date,
                'description' => $l->description ?: $l->journalEntry->description,
                'debit_npr' => $l->debit_npr,
                'credit_npr' => $l->credit_npr,
            ])
            ->values();

        return response()->json(['data' => $summary]);
    }

    public function autoMatch(BankStatement $bankStatement): JsonResponse
    {
        try {
            $res = $this->brsService->autoMatch($bankStatement);

            return response()->json([
                'matched_count' => $res['matched_count'],
                'data' => $this->brsService->computeBrsSummary($res['statement']),
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function matchLine(Request $request, BankStatementLine $bankStatementLine): JsonResponse
    {
        $validated = $request->validate([
            'journal_entry_line_id' => ['required', 'integer', 'exists:journal_entry_lines,id'],
            'explanation' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $line = $this->brsService->matchLine(
                $bankStatementLine,
                $validated['journal_entry_line_id'],
                $validated['explanation'] ?? null
            );

            return response()->json(['data' => $line]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function unmatchLine(BankStatementLine $bankStatementLine): JsonResponse
    {
        try {
            return response()->json(['data' => $this->brsService->unmatchLine($bankStatementLine)]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function adjustLine(Request $request, BankStatementLine $bankStatementLine): JsonResponse
    {
        $validated = $request->validate([
            'counter_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'description' => ['nullable', 'string', 'max:300'],
            'explanation' => ['required', 'string', 'max:300'],
        ]);

        try {
            return response()->json([
                'data' => $this->brsService->createAdjustmentAndMatch($bankStatementLine, $validated),
            ], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function finalize(BankStatement $bankStatement): JsonResponse
    {
        try {
            $reconciled = $this->brsService->finalizeReconciliation($bankStatement);

            return response()->json(['data' => $this->brsService->computeBrsSummary($reconciled)]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function unmatchedBookLines(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'to_date' => ['required', 'date'],
        ]);

        $bank = BankAccount::findOrFail($validated['bank_account_id']);
        $lines = $this->brsService->unmatchedBookLines($bank, $validated['to_date'])->map(fn ($l) => [
            'id' => $l->id,
            'entry_number' => $l->journalEntry->entry_number,
            'entry_date' => $l->journalEntry->entry_date->toDateString(),
            'bs_date' => $l->journalEntry->bs_date,
            'description' => $l->description ?: $l->journalEntry->description,
            'debit_npr' => $l->debit_npr,
            'credit_npr' => $l->credit_npr,
        ])->values();

        return response()->json(['data' => $lines]);
    }
}

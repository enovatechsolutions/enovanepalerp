<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Support\BikramSambatCalendar;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class BankReconciliationService
{
    public function __construct(
        private readonly JournalPostingService $journalService,
        private readonly JournalReversalService $reversalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Create a bank statement and its transaction lines.
     *
     * @param  array<string, mixed>  $data
     */
    public function createStatement(array $data): BankStatement
    {
        return DB::transaction(function () use ($data) {
            $bank = BankAccount::with('coaAccount')->findOrFail($data['bank_account_id']);
            if ($bank->is_cash) {
                throw new InvalidArgumentException('Bank statements and BRS apply to bank accounts, not physical petty cash.');
            }

            $fromDate = (string) $data['from_date'];
            $toDate = (string) $data['to_date'];
            if ($fromDate > $toDate) {
                throw new InvalidArgumentException('Statement from_date cannot be after to_date.');
            }

            $fromBs = BikramSambatCalendar::adToBs($fromDate);
            $toBs = BikramSambatCalendar::adToBs($toDate);
            $period = FiscalPeriod::where('start_date', '<=', $toDate)
                ->where('end_date', '>=', $toDate)
                ->first();

            $statement = BankStatement::create([
                'statement_number' => $this->nextNumber('BRS', $toBs['year']),
                'bank_account_id' => $bank->id,
                'fiscal_period_id' => $period?->id,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'from_bs_date' => $fromBs['formatted'],
                'to_bs_date' => $toBs['formatted'],
                'opening_balance' => Money::normalize((string) $data['opening_balance'], 4),
                'closing_balance' => Money::normalize((string) $data['closing_balance'], 4),
                'status' => BankStatement::STATUS_OPEN,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($data['lines'] as $index => $line) {
                $debit = Money::round((string) ($line['debit_amount'] ?? '0'), 2);
                $credit = Money::round((string) ($line['credit_amount'] ?? '0'), 2);
                if (Money::gt($debit, '0') && Money::gt($credit, '0')) {
                    throw new InvalidArgumentException('A bank statement line cannot have both withdrawal (debit) and deposit (credit).');
                }
                if (Money::isZero($debit) && Money::isZero($credit)) {
                    throw new InvalidArgumentException('Each bank statement line must have either a debit or credit amount > 0.');
                }

                $txnDate = (string) $line['transaction_date'];
                $txnBs = BikramSambatCalendar::adToBs($txnDate);

                BankStatementLine::create([
                    'bank_statement_id' => $statement->id,
                    'line_number' => $index + 1,
                    'transaction_date' => $txnDate,
                    'bs_date' => $txnBs['formatted'],
                    'reference_no' => $line['reference_no'] ?? null,
                    'description' => (string) $line['description'],
                    'debit_amount' => Money::normalize($debit, 4),
                    'credit_amount' => Money::normalize($credit, 4),
                    'running_balance' => isset($line['running_balance']) && $line['running_balance'] !== ''
                        ? Money::normalize((string) $line['running_balance'], 4)
                        : null,
                    'match_status' => BankStatementLine::STATUS_UNMATCHED,
                    'explanation' => $line['explanation'] ?? null,
                ]);
            }

            $this->auditLogger->log('bank_statement.created', $statement, null, [
                'statement_number' => $statement->statement_number,
                'bank_account_id' => $bank->id,
                'line_count' => count($data['lines']),
            ]);

            return $statement->load(['bankAccount.coaAccount', 'lines.matchedJournalLine.journalEntry', 'attachments']);
        });
    }

    /**
     * Auto-match unmatched bank statement lines against posted GL lines within +/- 5 days.
     *
     * @return array{matched_count: int, statement: BankStatement}
     */
    public function autoMatch(BankStatement $statement): array
    {
        return DB::transaction(function () use ($statement) {
            $locked = BankStatement::with(['bankAccount', 'lines'])->lockForUpdate()->findOrFail($statement->id);
            if ($locked->status === BankStatement::STATUS_RECONCILED) {
                throw new LogicException('Cannot auto-match an already reconciled statement.');
            }

            $bouncedChequeIds = $this->bouncedChequeIds();
            $unmatchedBookLines = $this->unmatchedBookLines($locked->bankAccount, $locked->to_date->toDateString())
                ->filter(fn (JournalEntryLine $glLine) => $this->canBeOnBankStatement($glLine->journalEntry, $bouncedChequeIds));
            $usedBookIds = [];
            $matchedCount = 0;

            foreach ($locked->lines as $stmtLine) {
                if ($stmtLine->match_status !== BankStatementLine::STATUS_UNMATCHED) {
                    continue;
                }

                $stmtIsDeposit = Money::gt((string) $stmtLine->credit_amount, '0');
                $targetAmount = $stmtIsDeposit
                    ? Money::round((string) $stmtLine->credit_amount, 2)
                    : Money::round((string) $stmtLine->debit_amount, 2);
                $stmtDate = CarbonImmutable::parse($stmtLine->transaction_date);

                $bestCandidate = null;
                $bestScore = PHP_INT_MAX;

                foreach ($unmatchedBookLines as $glLine) {
                    if (in_array($glLine->id, $usedBookIds, true)) {
                        continue;
                    }

                    // Bank deposit (credit on bank statement) = Debit on Bank Asset COA in GL
                    // Bank withdrawal (debit on bank statement) = Credit on Bank Asset COA in GL
                    $glAmount = $stmtIsDeposit
                        ? Money::round((string) $glLine->debit_npr, 2)
                        : Money::round((string) $glLine->credit_npr, 2);

                    if (! Money::eq($targetAmount, $glAmount)) {
                        continue;
                    }

                    $glDate = CarbonImmutable::parse($glLine->journalEntry->entry_date);
                    $dayDiff = abs((int) $stmtDate->diffInDays($glDate, false));
                    if ($dayDiff <= 5 && $dayDiff < $bestScore) {
                        $bestScore = $dayDiff;
                        $bestCandidate = $glLine;
                    }
                }

                if ($bestCandidate) {
                    $stmtLine->update([
                        'match_status' => BankStatementLine::STATUS_MATCHED,
                        'matched_journal_line_id' => $bestCandidate->id,
                        'matched_at' => now(),
                        'matched_by' => Auth::id(),
                    ]);
                    $usedBookIds[] = $bestCandidate->id;
                    $matchedCount++;
                }
            }

            return [
                'matched_count' => $matchedCount,
                'statement' => $locked->fresh(['bankAccount.coaAccount', 'lines.matchedJournalLine.journalEntry', 'attachments']),
            ];
        });
    }

    public function matchLine(BankStatementLine $line, int $journalEntryLineId, ?string $explanation = null): BankStatementLine
    {
        return DB::transaction(function () use ($line, $journalEntryLineId, $explanation) {
            $lockedLine = BankStatementLine::with('bankStatement.bankAccount')->lockForUpdate()->findOrFail($line->id);
            $statement = $lockedLine->bankStatement;
            if ($statement->status === BankStatement::STATUS_RECONCILED) {
                throw new LogicException('Cannot modify lines on a reconciled bank statement.');
            }
            if ($lockedLine->match_status === BankStatementLine::STATUS_ADJUSTED) {
                throw new LogicException('This bank statement line has its own adjusting entry. Undo that entry first.');
            }

            $glLine = JournalEntryLine::with('journalEntry')->findOrFail($journalEntryLineId);
            if ($glLine->account_id !== $statement->bankAccount->coa_account_id) {
                throw new InvalidArgumentException('Selected GL line does not belong to this bank account ledger.');
            }
            if (! in_array($glLine->journalEntry->status, [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED], true)) {
                throw new InvalidArgumentException('Only posted journal lines can be reconciled.');
            }

            $alreadyMatched = BankStatementLine::where('matched_journal_line_id', $glLine->id)
                ->where('id', '!=', $lockedLine->id)
                ->exists();
            if ($alreadyMatched) {
                throw new InvalidArgumentException('This GL journal line is already matched to another bank statement line.');
            }

            $stmtIsDeposit = Money::gt((string) $lockedLine->credit_amount, '0');
            $stmtAmt = $stmtIsDeposit
                ? Money::round((string) $lockedLine->credit_amount, 2)
                : Money::round((string) $lockedLine->debit_amount, 2);
            $glAmt = $stmtIsDeposit
                ? Money::round((string) $glLine->debit_npr, 2)
                : Money::round((string) $glLine->credit_npr, 2);

            if (! Money::eq($stmtAmt, $glAmt)) {
                throw new InvalidArgumentException("Amount mismatch: statement line is {$stmtAmt} while GL line is {$glAmt}.");
            }

            $lockedLine->update([
                'match_status' => BankStatementLine::STATUS_MATCHED,
                'matched_journal_line_id' => $glLine->id,
                'matched_at' => now(),
                'matched_by' => Auth::id(),
                'explanation' => $explanation ?? $lockedLine->explanation,
            ]);

            return $lockedLine->fresh('matchedJournalLine.journalEntry');
        });
    }

    /**
     * An adjustment exists only to explain its line, so its entry is taken back with the match.
     */
    public function unmatchLine(BankStatementLine $line): BankStatementLine
    {
        return DB::transaction(function () use ($line) {
            $lockedLine = BankStatementLine::with(['bankStatement', 'matchedJournalLine.journalEntry'])->lockForUpdate()->findOrFail($line->id);
            if ($lockedLine->bankStatement->status === BankStatement::STATUS_RECONCILED) {
                throw new LogicException('Cannot unmatch lines on a reconciled bank statement.');
            }

            $wasAdjusted = $lockedLine->match_status === BankStatementLine::STATUS_ADJUSTED;
            $entry = $lockedLine->matchedJournalLine?->journalEntry;

            $lockedLine->update([
                'match_status' => BankStatementLine::STATUS_UNMATCHED,
                'matched_journal_line_id' => null,
                'matched_at' => null,
                'matched_by' => null,
            ]);

            if ($wasAdjusted && $entry?->status === JournalEntry::STATUS_POSTED) {
                $this->reversalService->reverse($entry, $entry->entry_date->toDateString(), 'Bank adjustment undone');
            }

            return $lockedLine->fresh();
        });
    }

    /**
     * @return Collection<int, int>
     */
    private function bouncedChequeIds(): Collection
    {
        return Payment::where('cheque_status', Payment::CHEQUE_BOUNCED)->pluck('id');
    }

    /**
     * An entry and its reversal cancel out, so neither is a deposit in transit nor an unpresented cheque.
     *
     * @param  Collection<int, JournalEntryLine>  $bookLines
     * @return Collection<int, JournalEntryLine>
     */
    private function withoutUndoneEntries(Collection $bookLines): Collection
    {
        $bouncedChequeIds = $this->bouncedChequeIds();
        $remaining = $bookLines->groupBy('journal_entry_id');

        // Latest first: when a reversal is itself reversed, those two cancel out and the first entry counts again.
        foreach ($remaining->keys()->sortDesc() as $entryId) {
            $reversal = $remaining->get($entryId)?->first()->journalEntry;
            $reversedLines = $reversal?->reverses_entry_id ? $remaining->get($reversal->reverses_entry_id) : null;
            if ($reversedLines === null || $this->canBeOnBankStatement($reversal, $bouncedChequeIds)) {
                continue;
            }

            $pair = $remaining->get($entryId)->concat($reversedLines);
            if (Money::eq(Money::sum($pair->pluck('debit_npr')), Money::sum($pair->pluck('credit_npr')))) {
                $remaining->forget([$entryId, $reversal->reverses_entry_id]);
            }
        }

        return $bookLines->whereIn('journal_entry_id', $remaining->keys());
    }

    /**
     * Money of a reversed entry never moved, except for a bounced cheque: the bank shows the payment and its return.
     *
     * @param  Collection<int, int>  $bouncedChequeIds
     */
    private function canBeOnBankStatement(JournalEntry $entry, Collection $bouncedChequeIds): bool
    {
        return ($entry->reverses_entry_id === null && ! $this->isUndone($entry))
            || ($entry->source_type === Payment::class && $bouncedChequeIds->contains($entry->source_id));
    }

    private function isUndone(JournalEntry $entry): bool
    {
        return $entry->reversedByEntry !== null && ! $this->isUndone($entry->reversedByEntry);
    }

    /**
     * Post a missing bank adjustment journal (e.g. bank fee, interest income, or documented deposit) and match the line.
     *
     * @param  array<string, mixed>  $data
     */
    public function createAdjustmentAndMatch(BankStatementLine $line, array $data): BankStatementLine
    {
        return DB::transaction(function () use ($line, $data) {
            $lockedLine = BankStatementLine::with('bankStatement.bankAccount')->lockForUpdate()->findOrFail($line->id);
            $statement = $lockedLine->bankStatement;
            if ($statement->status === BankStatement::STATUS_RECONCILED) {
                throw new LogicException('Cannot adjust lines on a reconciled bank statement.');
            }
            if ($lockedLine->match_status !== BankStatementLine::STATUS_UNMATCHED) {
                throw new LogicException('Only unmatched bank statement lines can be adjusted.');
            }

            $counterAccount = Account::findOrFail($data['counter_account_id']);
            $bankCoaId = $statement->bankAccount->coa_account_id;
            $isDeposit = Money::gt((string) $lockedLine->credit_amount, '0');
            $amount = $isDeposit
                ? Money::round((string) $lockedLine->credit_amount, 2)
                : Money::round((string) $lockedLine->debit_amount, 2);

            $desc = (string) ($data['description'] ?? $lockedLine->description);
            $explanation = (string) ($data['explanation'] ?? $desc);

            $jeLines = $isDeposit
                ? [
                    [
                        'account_id' => $bankCoaId,
                        'description' => "BRS Bank Credit Adjustment — {$desc}",
                        'debit_npr' => $amount,
                        'credit_npr' => '0',
                    ],
                    [
                        'account_id' => $counterAccount->id,
                        'description' => $explanation,
                        'debit_npr' => '0',
                        'credit_npr' => $amount,
                    ],
                ]
                : [
                    [
                        'account_id' => $counterAccount->id,
                        'description' => $explanation,
                        'debit_npr' => $amount,
                        'credit_npr' => '0',
                    ],
                    [
                        'account_id' => $bankCoaId,
                        'description' => "BRS Bank Debit Adjustment — {$desc}",
                        'debit_npr' => '0',
                        'credit_npr' => $amount,
                    ],
                ];

            $je = $this->journalService->createAndPost(
                entryDate: $lockedLine->transaction_date->toDateString(),
                description: "BRS Adjustment ({$statement->statement_number}): {$desc}",
                lines: $jeLines,
                sourceType: BankStatementLine::class,
                sourceId: $lockedLine->id,
            );

            $bankLine = $je->lines->firstWhere('account_id', $bankCoaId);

            $lockedLine->update([
                'match_status' => BankStatementLine::STATUS_ADJUSTED,
                'matched_journal_line_id' => $bankLine?->id,
                'matched_at' => now(),
                'matched_by' => Auth::id(),
                'explanation' => $explanation,
            ]);

            $this->auditLogger->log('bank_statement_line.adjusted', $lockedLine, null, [
                'journal_entry_id' => $je->id,
                'amount_npr' => $amount,
            ]);

            return $lockedLine->fresh('matchedJournalLine.journalEntry');
        });
    }

    /**
     * Compute the formal Bank Reconciliation Statement (BRS) and IRD unexplained bank credit alert.
     *
     * @return array<string, mixed>
     */
    public function computeBrsSummary(BankStatement $statement): array
    {
        $statement->loadMissing(['bankAccount.coaAccount', 'lines.matchedJournalLine.journalEntry', 'attachments']);
        $toDate = $statement->to_date->toDateString();
        $bankCoaId = $statement->bankAccount->coa_account_id;

        $bookTotals = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.account_id', $bankCoaId)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->where('journal_entries.entry_date', '<=', $toDate)
            ->selectRaw('COALESCE(SUM(debit_npr), 0) as debits, COALESCE(SUM(credit_npr), 0) as credits')
            ->first();

        $bookBalance = Money::sub(
            Money::round((string) ($bookTotals->debits ?? '0'), 2),
            Money::round((string) ($bookTotals->credits ?? '0'), 2),
            2
        );

        $unmatchedStmtCredits = '0.00';
        $unmatchedStmtCreditsCount = 0;
        $unmatchedStmtDebits = '0.00';
        $unmatchedStmtCount = 0;

        foreach ($statement->lines as $line) {
            if ($line->match_status === BankStatementLine::STATUS_UNMATCHED) {
                $unmatchedStmtCount++;
                if (Money::gt((string) $line->credit_amount, '0')) {
                    $unmatchedStmtCredits = Money::add($unmatchedStmtCredits, (string) $line->credit_amount, 2);
                    $unmatchedStmtCreditsCount++;
                } else {
                    $unmatchedStmtDebits = Money::add($unmatchedStmtDebits, (string) $line->debit_amount, 2);
                }
            }
        }

        $unmatchedBook = $this->withoutUndoneEntries($this->unmatchedBookLines($statement->bankAccount, $toDate));
        $depositsInTransit = '0.00';
        $unpresentedCheques = '0.00';
        $depositsList = [];
        $chequesList = [];

        foreach ($unmatchedBook as $glLine) {
            if (Money::gt((string) $glLine->debit_npr, '0')) {
                $amt = Money::round((string) $glLine->debit_npr, 2);
                $depositsInTransit = Money::add($depositsInTransit, $amt, 2);
                $depositsList[] = [
                    'id' => $glLine->id,
                    'entry_number' => $glLine->journalEntry->entry_number,
                    'entry_date' => $glLine->journalEntry->entry_date->toDateString(),
                    'bs_date' => $glLine->journalEntry->bs_date,
                    'description' => $glLine->description ?: $glLine->journalEntry->description,
                    'amount_npr' => $amt,
                ];
            } elseif (Money::gt((string) $glLine->credit_npr, '0')) {
                $amt = Money::round((string) $glLine->credit_npr, 2);
                $unpresentedCheques = Money::add($unpresentedCheques, $amt, 2);
                $chequesList[] = [
                    'id' => $glLine->id,
                    'entry_number' => $glLine->journalEntry->entry_number,
                    'entry_date' => $glLine->journalEntry->entry_date->toDateString(),
                    'bs_date' => $glLine->journalEntry->bs_date,
                    'description' => $glLine->description ?: $glLine->journalEntry->description,
                    'amount_npr' => $amt,
                ];
            }
        }

        $bankClosing = Money::round((string) $statement->closing_balance, 2);
        $adjustedBankBalance = Money::sub(
            Money::add($bankClosing, $depositsInTransit, 2),
            $unpresentedCheques,
            2
        );
        $adjustedBookBalance = Money::sub(
            Money::add($bookBalance, $unmatchedStmtCredits, 2),
            $unmatchedStmtDebits,
            2
        );
        $reconciliationDiff = Money::sub($adjustedBankBalance, $adjustedBookBalance, 2);

        return [
            'statement' => $statement,
            'brs' => [
                'as_of_date' => $toDate,
                'as_of_bs_date' => $statement->to_bs_date,
                'bank_closing_balance_npr' => $bankClosing,
                'deposits_in_transit_npr' => $depositsInTransit,
                'unpresented_cheques_npr' => $unpresentedCheques,
                'adjusted_bank_balance_npr' => $adjustedBankBalance,
                'book_balance_npr' => $bookBalance,
                'unmatched_statement_credits_npr' => $unmatchedStmtCredits,
                'unmatched_statement_debits_npr' => $unmatchedStmtDebits,
                'adjusted_book_balance_npr' => $adjustedBookBalance,
                'difference_npr' => $reconciliationDiff,
                'is_balanced' => Money::isZero($reconciliationDiff) && $unmatchedStmtCount === 0,
                'unmatched_statement_lines_count' => $unmatchedStmtCount,
                'unexplained_bank_credits_count' => $unmatchedStmtCreditsCount,
                'ird_unexplained_credit_alert' => $unmatchedStmtCreditsCount > 0,
                'deposits_in_transit' => $depositsList,
                'unpresented_cheques' => $chequesList,
            ],
        ];
    }

    public function finalizeReconciliation(BankStatement $statement): BankStatement
    {
        return DB::transaction(function () use ($statement) {
            $locked = BankStatement::with('lines')->lockForUpdate()->findOrFail($statement->id);
            if ($locked->status === BankStatement::STATUS_RECONCILED) {
                throw new LogicException('This bank statement is already reconciled.');
            }

            $summary = $this->computeBrsSummary($locked);
            if ($summary['brs']['unmatched_statement_lines_count'] > 0) {
                throw new LogicException('All bank statement lines must be matched or adjusted before finalizing BRS (IRD unexplained credit safeguard).');
            }
            if (! Money::isZero($summary['brs']['difference_npr'])) {
                throw new LogicException("Reconciled bank balance and book balance differ by NPR {$summary['brs']['difference_npr']}. Resolve discrepancy first.");
            }

            $locked->update([
                'status' => BankStatement::STATUS_RECONCILED,
                'reconciled_at' => now(),
                'reconciled_by' => Auth::id(),
            ]);

            $this->auditLogger->log('bank_statement.reconciled', $locked, null, [
                'statement_number' => $locked->statement_number,
                'closing_balance' => $locked->closing_balance,
            ]);

            return $locked->fresh(['bankAccount.coaAccount', 'lines.matchedJournalLine.journalEntry', 'attachments']);
        });
    }

    /**
     * @return Collection<int, JournalEntryLine>
     */
    public function unmatchedBookLines(BankAccount $bank, string $toDate)
    {
        $matchedIds = BankStatementLine::whereNotNull('matched_journal_line_id')
            ->pluck('matched_journal_line_id')
            ->all();

        return JournalEntryLine::with('journalEntry.reversedByEntry')
            ->where('account_id', $bank->coa_account_id)
            ->when(! empty($matchedIds), fn ($q) => $q->whereNotIn('id', $matchedIds))
            ->whereHas('journalEntry', function ($q) use ($toDate) {
                $q->whereIn('status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
                    ->where('entry_date', '<=', $toDate);
            })
            ->orderBy('id')
            ->get();
    }

    private function nextNumber(string $prefix, int $bsYear): string
    {
        $pattern = "{$prefix}-{$bsYear}-";
        $latest = BankStatement::where('statement_number', 'like', $pattern.'%')
            ->orderByDesc('id')
            ->value('statement_number');
        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $pattern, $seq);
    }
}

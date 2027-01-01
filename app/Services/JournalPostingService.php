<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\CompanySetting;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Support\BikramSambatCalendar;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class JournalPostingService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function createDraft(
        string $entryDate,
        string $description,
        array $lines,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?int $reversesEntryId = null,
    ): JournalEntry {
        return DB::transaction(function () use ($entryDate, $description, $lines, $sourceType, $sourceId, $reversesEntryId) {
            $period = $this->resolveOpenPeriod($entryDate);
            $bs = BikramSambatCalendar::adToBs($entryDate);
            $validatedLines = $this->validateAndNormalizeLines($lines);

            $totalDebit = Money::sum(array_column($validatedLines, 'debit_npr'));
            $totalCredit = Money::sum(array_column($validatedLines, 'credit_npr'));

            $entry = JournalEntry::create([
                'entry_number' => $this->generateEntryNumber($period->fiscalYear->start_bs_year),
                'entry_date' => $entryDate,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'fiscal_year_id' => $period->fiscal_year_id,
                'fiscal_period_id' => $period->id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'description' => $description,
                'status' => JournalEntry::STATUS_DRAFT,
                'total_debit_npr' => $totalDebit,
                'total_credit_npr' => $totalCredit,
                'created_by' => Auth::id(),
                'reverses_entry_id' => $reversesEntryId,
            ]);

            foreach ($validatedLines as $index => $line) {
                JournalEntryLine::create([
                    'journal_entry_id' => $entry->id,
                    'line_number' => $index + 1,
                    ...$line,
                ]);
            }

            return $entry->load('lines.account');
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function createAndPost(
        string $entryDate,
        string $description,
        array $lines,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?int $reversesEntryId = null,
    ): JournalEntry {
        return DB::transaction(function () use ($entryDate, $description, $lines, $sourceType, $sourceId, $reversesEntryId) {
            $draft = $this->createDraft($entryDate, $description, $lines, $sourceType, $sourceId, $reversesEntryId);

            return $this->postEntry($draft);
        });
    }

    public function postEntry(JournalEntry $entry): JournalEntry
    {
        return DB::transaction(function () use ($entry) {
            $locked = JournalEntry::with('lines.account')->lockForUpdate()->findOrFail($entry->id);

            if ($locked->status !== JournalEntry::STATUS_DRAFT) {
                throw new LogicException("Journal entry {$locked->entry_number} is already {$locked->status}.");
            }

            $this->resolveOpenPeriod($locked->entry_date->toDateString());

            if ($locked->lines->count() < 2) {
                throw new InvalidArgumentException('A journal entry must contain at least 2 lines.');
            }

            $totalDebit = Money::sum($locked->lines->pluck('debit_npr')->all());
            $totalCredit = Money::sum($locked->lines->pluck('credit_npr')->all());

            if (Money::lte($totalDebit, '0') || ! Money::eq($totalDebit, $totalCredit)) {
                throw new InvalidArgumentException(
                    "Unbalanced journal entry: debits ({$totalDebit}) must equal credits ({$totalCredit}) and be > 0."
                );
            }

            $locked->update([
                'status' => JournalEntry::STATUS_POSTED,
                'total_debit_npr' => $totalDebit,
                'total_credit_npr' => $totalCredit,
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ]);

            $this->auditLogger->log('journal_entry.posted', $locked, null, [
                'entry_number' => $locked->entry_number,
                'total_debit_npr' => $totalDebit,
                'total_credit_npr' => $totalCredit,
            ]);

            return $locked->fresh('lines.account');
        });
    }

    /**
     * @param  bool  $bankShowsBoth  true for a bounced cheque, whose payment and return are both on the bank statement
     */
    public function reverseEntry(JournalEntry $entry, string $reversalDate, string $reason, bool $bankShowsBoth = false): JournalEntry
    {
        return DB::transaction(function () use ($entry, $reversalDate, $reason, $bankShowsBoth) {
            $original = JournalEntry::with('lines')->lockForUpdate()->findOrFail($entry->id);

            if ($original->status !== JournalEntry::STATUS_POSTED) {
                throw new LogicException("Only posted journal entries can be reversed (current status: {$original->status}).");
            }

            if ($original->reversed_by_entry_id !== null) {
                throw new LogicException("Journal entry {$original->entry_number} has already been reversed.");
            }

            $reversalLines = $original->lines->map(fn (JournalEntryLine $line) => [
                'account_id' => $line->account_id,
                'client_id' => $line->client_id,
                'vendor_id' => $line->vendor_id,
                'description' => "Reversal of {$original->entry_number}: ".($line->description ?? ''),
                'debit_npr' => $line->credit_npr,
                'credit_npr' => $line->debit_npr,
                'currency_code' => $line->currency_code,
                'fx_debit' => $line->fx_credit,
                'fx_credit' => $line->fx_debit,
                'exchange_rate' => $line->exchange_rate,
            ])->all();

            $reversal = $this->createAndPost(
                entryDate: $reversalDate,
                description: "Reversal of {$original->entry_number} ({$reason})",
                lines: $reversalLines,
                sourceType: $original->source_type,
                sourceId: $original->source_id,
                reversesEntryId: $original->id,
            );

            $original->update([
                'status' => JournalEntry::STATUS_REVERSED,
                'reversed_by_entry_id' => $reversal->id,
            ]);

            if (! $bankShowsBoth) {
                $this->leaveBankLinesUnexplained($original);
            }

            $this->auditLogger->log('journal_entry.reversed', $original, null, [
                'original_entry_number' => $original->entry_number,
                'reversal_entry_number' => $reversal->entry_number,
                'reason' => $reason,
            ]);

            return $reversal;
        });
    }

    /**
     * The books no longer contain the entry, so it cannot explain a line of a bank statement that is still open.
     */
    private function leaveBankLinesUnexplained(JournalEntry $entry): void
    {
        BankStatementLine::whereIn('matched_journal_line_id', $entry->lines->modelKeys())
            ->whereRelation('bankStatement', 'status', BankStatement::STATUS_OPEN)
            ->update([
                'match_status' => BankStatementLine::STATUS_UNMATCHED,
                'matched_journal_line_id' => null,
                'matched_at' => null,
                'matched_by' => null,
            ]);
    }

    public function resolveOpenPeriod(string $entryDate): FiscalPeriod
    {
        $period = FiscalPeriod::with('fiscalYear')
            ->where('start_date', '<=', $entryDate)
            ->where('end_date', '>=', $entryDate)
            ->first();

        if (! $period) {
            throw new InvalidArgumentException("No configured fiscal period covers date {$entryDate}.");
        }

        if ($period->fiscalYear->is_closed || $period->is_closed) {
            throw new LogicException("Fiscal period {$period->period_code} is closed for posting.");
        }

        return $period;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function validateAndNormalizeLines(array $lines): array
    {
        if (count($lines) < 2) {
            throw new InvalidArgumentException('A journal entry requires at least 2 lines.');
        }

        $accountIds = array_unique(array_column($lines, 'account_id'));
        $accounts = Account::whereIn('id', $accountIds)->get()->keyBy('id');

        $normalized = [];
        foreach ($lines as $line) {
            $account = $accounts->get($line['account_id'] ?? null);
            if (! $account || ! $account->is_active) {
                throw new InvalidArgumentException('Invalid or inactive account selected on journal line.');
            }
            if ($account->sub_type === 'header') {
                throw new InvalidArgumentException("Cannot post directly to header account {$account->code} ({$account->name}).");
            }

            $debit = Money::round($line['debit_npr'] ?? '0', 2);
            $credit = Money::round($line['credit_npr'] ?? '0', 2);

            if (Money::lt($debit, '0') || Money::lt($credit, '0')) {
                throw new InvalidArgumentException('Journal line debit and credit amounts cannot be negative.');
            }
            if (Money::gt($debit, '0') && Money::gt($credit, '0')) {
                throw new InvalidArgumentException('A single journal line cannot have both positive debit and credit.');
            }
            if (Money::isZero($debit) && Money::isZero($credit)) {
                throw new InvalidArgumentException('Each journal line must have a positive debit or credit amount.');
            }

            $normalized[] = [
                'account_id' => $account->id,
                'client_id' => $line['client_id'] ?? null,
                'vendor_id' => $line['vendor_id'] ?? null,
                'description' => $line['description'] ?? null,
                'debit_npr' => Money::normalize($debit, 4),
                'credit_npr' => Money::normalize($credit, 4),
                'currency_code' => $line['currency_code'] ?? 'NPR',
                'fx_debit' => Money::normalize($line['fx_debit'] ?? $debit, 4),
                'fx_credit' => Money::normalize($line['fx_credit'] ?? $credit, 4),
                'exchange_rate' => $line['exchange_rate'] ?? '1.00000000',
            ];
        }

        $totalDebit = Money::sum(array_column($normalized, 'debit_npr'));
        $totalCredit = Money::sum(array_column($normalized, 'credit_npr'));
        if (! Money::eq($totalDebit, $totalCredit)) {
            throw new InvalidArgumentException(
                "Journal entry is unbalanced: total debits ({$totalDebit}) != total credits ({$totalCredit})."
            );
        }

        return $normalized;
    }

    private function generateEntryNumber(int $bsYear): string
    {
        $prefix = CompanySetting::current()?->journal_entry_prefix ?? 'JE';
        $pattern = "{$prefix}-{$bsYear}-";
        $latest = JournalEntry::where('entry_number', 'like', $pattern.'%')
            ->orderByDesc('id')
            ->value('entry_number');

        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $pattern, $seq);
    }
}

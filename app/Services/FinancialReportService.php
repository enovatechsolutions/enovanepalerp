<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Support\Money;

class FinancialReportService
{
    public function trialBalance(?string $fromDate = null, ?string $toDate = null): array
    {
        $accounts = Account::where(function ($query) {
            $query->whereNull('sub_type')->orWhere('sub_type', '!=', 'header');
        })->orderBy('code')->get();

        $query = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED]);

        if ($fromDate) {
            $query->where('journal_entries.entry_date', '>=', $fromDate);
        }
        if ($toDate) {
            $query->where('journal_entries.entry_date', '<=', $toDate);
        }

        $sums = $query->groupBy('journal_entry_lines.account_id')
            ->selectRaw('journal_entry_lines.account_id, COALESCE(SUM(debit_npr), 0) as debits, COALESCE(SUM(credit_npr), 0) as credits')
            ->get()
            ->keyBy('account_id');

        $rows = [];
        $totalDebit = '0.00';
        $totalCredit = '0.00';

        foreach ($accounts as $acc) {
            $row = $sums->get($acc->id);
            $d = Money::round((string) ($row->debits ?? '0'), 2);
            $c = Money::round((string) ($row->credits ?? '0'), 2);
            $net = Money::sub($d, $c, 2);

            if (Money::isZero($d) && Money::isZero($c)) {
                continue;
            }

            $closingDebit = Money::gt($net, '0') ? $net : '0.00';
            $closingCredit = Money::lt($net, '0') ? ltrim($net, '-') : '0.00';

            $totalDebit = Money::add($totalDebit, $closingDebit, 2);
            $totalCredit = Money::add($totalCredit, $closingCredit, 2);

            $rows[] = [
                'account_id' => $acc->id,
                'code' => $acc->code,
                'name' => $acc->name,
                'type' => $acc->type,
                'period_debit_npr' => $d,
                'period_credit_npr' => $c,
                'closing_debit_npr' => $closingDebit,
                'closing_credit_npr' => $closingCredit,
            ];
        }

        return [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'rows' => $rows,
            'total_closing_debit_npr' => $totalDebit,
            'total_closing_credit_npr' => $totalCredit,
            'is_balanced' => Money::eq($totalDebit, $totalCredit),
        ];
    }

    public function profitAndLoss(string $fromDate, string $toDate): array
    {
        $tb = $this->trialBalance($fromDate, $toDate);
        $revenues = [];
        $expenses = [];
        $totalRevenue = '0.00';
        $totalExpense = '0.00';

        foreach ($tb['rows'] as $row) {
            if ($row['type'] === Account::TYPE_REVENUE) {
                $amount = Money::sub($row['period_credit_npr'], $row['period_debit_npr'], 2);
                $totalRevenue = Money::add($totalRevenue, $amount, 2);
                $revenues[] = ['code' => $row['code'], 'name' => $row['name'], 'amount_npr' => $amount];
            } elseif ($row['type'] === Account::TYPE_EXPENSE) {
                $amount = Money::sub($row['period_debit_npr'], $row['period_credit_npr'], 2);
                $totalExpense = Money::add($totalExpense, $amount, 2);
                $expenses[] = ['code' => $row['code'], 'name' => $row['name'], 'amount_npr' => $amount];
            }
        }

        $netProfit = Money::sub($totalRevenue, $totalExpense, 2);

        return [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'revenues' => $revenues,
            'expenses' => $expenses,
            'total_revenue_npr' => $totalRevenue,
            'total_expense_npr' => $totalExpense,
            'net_profit_npr' => $netProfit,
        ];
    }

    public function balanceSheet(string $asOfDate): array
    {
        $tb = $this->trialBalance(null, $asOfDate);
        $assets = [];
        $liabilities = [];
        $equity = [];

        $totalAssets = '0.00';
        $totalLiabilities = '0.00';
        $totalEquity = '0.00';
        $currentNetProfit = '0.00';

        foreach ($tb['rows'] as $row) {
            if ($row['type'] === Account::TYPE_ASSET) {
                $bal = Money::sub($row['period_debit_npr'], $row['period_credit_npr'], 2);
                $totalAssets = Money::add($totalAssets, $bal, 2);
                $assets[] = ['code' => $row['code'], 'name' => $row['name'], 'balance_npr' => $bal];
            } elseif ($row['type'] === Account::TYPE_LIABILITY) {
                $bal = Money::sub($row['period_credit_npr'], $row['period_debit_npr'], 2);
                $totalLiabilities = Money::add($totalLiabilities, $bal, 2);
                $liabilities[] = ['code' => $row['code'], 'name' => $row['name'], 'balance_npr' => $bal];
            } elseif ($row['type'] === Account::TYPE_EQUITY) {
                $bal = Money::sub($row['period_credit_npr'], $row['period_debit_npr'], 2);
                $totalEquity = Money::add($totalEquity, $bal, 2);
                $equity[] = ['code' => $row['code'], 'name' => $row['name'], 'balance_npr' => $bal];
            } elseif ($row['type'] === Account::TYPE_REVENUE) {
                $rev = Money::sub($row['period_credit_npr'], $row['period_debit_npr'], 2);
                $currentNetProfit = Money::add($currentNetProfit, $rev, 2);
            } elseif ($row['type'] === Account::TYPE_EXPENSE) {
                $exp = Money::sub($row['period_debit_npr'], $row['period_credit_npr'], 2);
                $currentNetProfit = Money::sub($currentNetProfit, $exp, 2);
            }
        }

        $equity[] = ['code' => 'NET-PL', 'name' => 'Current Period Net Profit / (Loss)', 'balance_npr' => $currentNetProfit];
        $totalEquity = Money::add($totalEquity, $currentNetProfit, 2);
        $totalLiabilitiesAndEquity = Money::add($totalLiabilities, $totalEquity, 2);

        return [
            'as_of_date' => $asOfDate,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'total_assets_npr' => $totalAssets,
            'total_liabilities_npr' => $totalLiabilities,
            'total_equity_npr' => $totalEquity,
            'total_liabilities_and_equity_npr' => $totalLiabilitiesAndEquity,
            'is_balanced' => Money::eq($totalAssets, $totalLiabilitiesAndEquity),
        ];
    }

    public function cashFlowStatement(string $fromDate, string $toDate): array
    {
        $cashAccountIds = Account::whereIn('sub_type', ['cash', 'bank'])->pluck('id')->all();

        $opening = $this->cashBalanceBefore($cashAccountIds, $fromDate);
        $lines = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->whereIn('journal_entry_lines.account_id', $cashAccountIds)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->whereBetween('journal_entries.entry_date', [$fromDate, $toDate])
            ->select([
                'journal_entry_lines.journal_entry_id',
                'journal_entry_lines.debit_npr',
                'journal_entry_lines.credit_npr',
                'journal_entries.entry_number',
                'journal_entries.entry_date',
                'journal_entries.description',
            ])
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entry_lines.id')
            ->get();

        // Inspect counterpart lines on same JE to classify Operating vs Investing vs Financing
        $counterparts = JournalEntryLine::query()
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->whereIntegerInRaw('journal_entry_lines.journal_entry_id', $lines->pluck('journal_entry_id')->unique())
            ->whereNotIn('journal_entry_lines.account_id', $cashAccountIds)
            ->orderBy('journal_entry_lines.id')
            ->get(['journal_entry_lines.journal_entry_id', 'accounts.type', 'accounts.sub_type'])
            ->groupBy('journal_entry_id');

        $operating = '0.00';
        $investing = '0.00';
        $financing = '0.00';
        $items = [];

        foreach ($lines as $line) {
            $netCash = Money::sub($line->debit_npr, $line->credit_npr, 2);
            $counterpartTypes = $counterparts->get($line->journal_entry_id)?->pluck('sub_type', 'type')->all() ?? [];

            $category = 'operating';
            if (in_array('fixed_asset', $counterpartTypes, true)) {
                $category = 'investing';
                $investing = Money::add($investing, $netCash, 2);
            } elseif (array_key_exists(Account::TYPE_EQUITY, $counterpartTypes)) {
                $category = 'financing';
                $financing = Money::add($financing, $netCash, 2);
            } else {
                $operating = Money::add($operating, $netCash, 2);
            }

            $items[] = [
                'entry_date' => $line->entry_date,
                'entry_number' => $line->entry_number,
                'description' => $line->description,
                'category' => $category,
                'net_cash_npr' => $netCash,
            ];
        }

        $netChange = Money::sum([$operating, $investing, $financing], 2);
        $closing = Money::add($opening, $netChange, 2);

        return [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'opening_cash_npr' => $opening,
            'operating_cash_flow_npr' => $operating,
            'investing_cash_flow_npr' => $investing,
            'financing_cash_flow_npr' => $financing,
            'net_cash_change_npr' => $netChange,
            'closing_cash_npr' => $closing,
            'movements' => $items,
        ];
    }

    private function cashBalanceBefore(array $cashAccountIds, string $fromDate): string
    {
        if (empty($cashAccountIds)) {
            return '0.00';
        }

        $row = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->whereIn('journal_entry_lines.account_id', $cashAccountIds)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->where('journal_entries.entry_date', '<', $fromDate)
            ->selectRaw('COALESCE(SUM(debit_npr), 0) as debits, COALESCE(SUM(credit_npr), 0) as credits')
            ->first();

        return Money::round(Money::sub((string) ($row->debits ?? '0'), (string) ($row->credits ?? '0'), 4), 2);
    }
}

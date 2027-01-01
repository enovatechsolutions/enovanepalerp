<?php

namespace App\Services;

use App\Models\AdvanceTaxInstallment;
use App\Models\BankStatementLine;
use App\Models\CorporateTaxComputation;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimSettlement;
use App\Models\FinalSettlement;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryDeposit;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\TdsEntry;
use App\Models\VatReturn;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Reverses entries from the Journals page without leaving the record behind the entry unchanged.
 */
class JournalReversalService
{
    private const CORRECTED_ON_ITS_OWN_PAGE = [
        SalesInvoice::class => 'Reverse the invoice on the Sales page, after reversing any payment of it. An invoice with a credit note cannot be reversed.',
        CreditNote::class => 'A credit note stays in the sales register. Issue a new invoice for the amount instead.',
        PurchaseInvoice::class => 'Reverse the bill on the Purchases page, after reversing any payment of it. A bill with a debit note cannot be reversed.',
        DebitNote::class => 'A debit note stays in the purchase register. Enter a new bill for the amount instead.',
        Payment::class => 'Reverse the payment, or mark its cheque as bounced, on the Payments page.',
        ExpenseClaim::class => 'Reverse the claim on the Reimbursements page, after reversing any payment of it.',
        ExpenseClaimSettlement::class => 'Reverse the claim payment on the Reimbursements page.',
        FixedAsset::class => 'The asset register has no undo. Take a wrong asset out with a disposal on the Fixed Assets page, otherwise post a correcting journal entry.',
        PayrollRun::class => 'Reverse the payroll run on the Payroll page, after reversing any salary payment of it.',
        PayrollPayment::class => 'Reverse the salary payment on the Payroll page.',
        PayrollStatutoryDeposit::class => 'Post a correcting journal entry for a payroll tax deposit.',
        FinalSettlement::class => 'Post a correcting journal entry for a final settlement.',
    ];

    public function __construct(private readonly JournalPostingService $journalService) {}

    /**
     * How to correct an entry that cannot be reversed on the Journals page, or null when it can.
     */
    public function correctedElsewhere(JournalEntry $entry): ?string
    {
        if ($entry->source_type === null) {
            return null;
        }

        if ($entry->reverses_entry_id !== null) {
            return 'It undoes another entry. Record the transaction again on its own page instead.';
        }

        return self::CORRECTED_ON_ITS_OWN_PAGE[$entry->source_type] ?? null;
    }

    public function reverse(JournalEntry $entry, string $reversalDate, string $reason): JournalEntry
    {
        $correctedElsewhere = $this->correctedElsewhere($entry);
        if ($correctedElsewhere !== null) {
            throw new LogicException("{$entry->entry_number} cannot be reversed here. {$correctedElsewhere}");
        }

        return DB::transaction(function () use ($entry, $reversalDate, $reason) {
            $reversal = $this->journalService->reverseEntry($entry, $reversalDate, $reason);
            $this->reopenRecord($entry);

            return $reversal;
        });
    }

    /**
     * A reversed tax payment is due again, and an income tax return without its provision is a draft again.
     */
    private function reopenRecord(JournalEntry $entry): void
    {
        match ($entry->source_type) {
            TdsEntry::class => TdsEntry::where('settlement_journal_entry_id', $entry->id)->where('status', 'settled')->update([
                'status' => 'pending',
                'certificate_or_voucher_no' => null,
                'settled_at' => null,
                'settlement_journal_entry_id' => null,
            ]),
            VatReturn::class => VatReturn::where('settlement_journal_entry_id', $entry->id)->update([
                'settlement_status' => 'unpaid',
                'payment_voucher_no' => null,
                'payment_date' => null,
                'bank_account_id' => null,
                'settlement_journal_entry_id' => null,
            ]),
            AdvanceTaxInstallment::class => AdvanceTaxInstallment::where('journal_entry_id', $entry->id)->update([
                'status' => 'pending',
                'paid_amount_npr' => '0',
                'payment_date' => null,
                'voucher_no' => null,
                'bank_account_id' => null,
                'journal_entry_id' => null,
            ]),
            CorporateTaxComputation::class => CorporateTaxComputation::firstWhere('provision_journal_entry_id', $entry->id)?->reopen(),
            BankStatementLine::class => $this->assertExplainsNoReconciledLine($entry),
            default => null,
        };
    }

    private function assertExplainsNoReconciledLine(JournalEntry $entry): void
    {
        if (BankStatementLine::whereIn('matched_journal_line_id', $entry->lines()->pluck('id'))->exists()) {
            throw new LogicException("{$entry->entry_number} explains a line of a reconciled bank statement and cannot be reversed.");
        }
    }
}

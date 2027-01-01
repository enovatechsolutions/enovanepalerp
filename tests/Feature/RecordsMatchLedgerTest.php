<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AdvanceTaxInstallment;
use App\Models\BankAccount;
use App\Models\BankStatementLine;
use App\Models\Client;
use App\Models\CorporateTaxComputation;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Employee;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimSettlement;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Models\PurchaseInvoice;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Models\TdsCategory;
use App\Models\TdsEntry;
use App\Models\User;
use App\Models\VatReturn;
use App\Models\Vendor;
use App\Services\JournalPostingService;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A document and its journal entry must always tell the same story.
 */
class RecordsMatchLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-11-30';

    private const VAT_PERIOD = '2083-08';

    private const CLEARED_CHEQUE = [
        'payment_method' => 'cheque',
        'cheque_number' => '000123',
        'cheque_date' => self::DATE,
        'cheque_received_date' => self::DATE,
        'cheque_cleared_date' => self::DATE,
    ];

    private User $accountant;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $this->bank = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
    }

    public function test_reversing_a_receipt_reopens_its_invoice_and_cancels_its_withheld_tax(): void
    {
        $invoice = $this->postInvoice();
        $first = $this->receive($invoice, 50000, 1500);
        $second = $this->receive($invoice, 61500);
        $this->assertSame('paid', $invoice->fresh()->payment_status);

        $this->reversePayment($first)->assertOk()->assertJsonPath('data.status', 'reversed');

        $invoice->refresh();
        $this->assertSame(['partially_paid', '61500.0000', '0.0000'], [$invoice->payment_status, $invoice->paid_amount, $invoice->tds_withheld_amount]);
        $this->assertSame('reversed', TdsEntry::where('source_type', Payment::class)->where('source_id', $first->id)->sole()->status);
        $this->assertSame('61500.00', $this->balance($this->bank->coa_account_id));
        $this->assertSame('51500.00', $this->balance($this->accountId('1100')));
        $this->assertSame('0.00', $this->balance($this->accountId('1210')));

        $this->reversePayment($second)->assertOk();

        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
        $this->assertSame('113000.00', $this->balance($this->accountId('1100')));
    }

    public function test_reversing_a_vendor_payment_reopens_its_bill_so_it_can_be_paid_again(): void
    {
        $bill = $this->postBill();
        $payment = $this->pay($bill, 1130);

        $this->reversePayment($payment)->assertOk();

        $bill->refresh();
        $this->assertSame(['unpaid', '0.0000'], [$bill->payment_status, $bill->paid_amount]);
        $this->assertSame('0.00', $this->balance($this->bank->coa_account_id));
        $this->assertSame('paid', $this->payAndReload($bill, 1130)->payment_status);
    }

    public function test_invoice_credited_in_full_stays_closed_when_its_receipt_is_reversed(): void
    {
        $invoice = $this->postInvoice();
        $receipt = $this->receive($invoice, 113000);
        $this->creditInvoice($invoice, 100000);

        $this->reversePayment($receipt)->assertOk();

        $this->assertSame('paid', $invoice->fresh()->payment_status);
    }

    public function test_a_payment_is_reversed_only_once(): void
    {
        $payment = $this->pay($this->postBill(), 1130);
        $this->reversePayment($payment)->assertOk();

        $this->reversePayment($payment)->assertUnprocessable();

        $this->assertSame(2, JournalEntry::where('source_type', Payment::class)->count());
    }

    public function test_a_payment_whose_entry_is_already_reversed_can_still_be_taken_back(): void
    {
        $invoice = $this->postInvoice();
        $payment = $this->receive($invoice, 113000);
        $this->app->make(JournalPostingService::class)->reverseEntry($payment->journalEntry, self::DATE, 'Mistake');

        $this->reversePayment($payment)->assertOk();

        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
        $this->assertSame('113000.00', $this->balance($this->accountId('1100')));
        $this->assertSame('0.00', $this->balance($this->bank->coa_account_id));
    }

    public function test_a_receipt_is_reversed_only_after_the_verification_of_its_tax_certificate_is_undone(): void
    {
        $invoice = $this->postInvoice();
        $receipt = $this->receive($invoice, 50000, 1500);
        $tds = TdsEntry::sole();
        $this->api('POST', "/tds-entries/{$tds->id}/unverify")->assertUnprocessable();
        $this->api('POST', "/tds-entries/{$tds->id}/verify", ['certificate_no' => 'TDS-1'])->assertOk();

        $this->reversePayment($receipt)->assertUnprocessable();
        $this->assertSame('50000.0000', $invoice->fresh()->paid_amount);
        $this->assertSame(JournalEntry::STATUS_POSTED, $receipt->journalEntry->fresh()->status);

        $this->api('POST', "/tds-entries/{$tds->id}/unverify")->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertNull($tds->fresh()->certificate_or_voucher_no);
        $this->reversePayment($receipt)->assertOk();
        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
    }

    public function test_a_payment_cannot_be_taken_back_before_the_day_it_was_made(): void
    {
        $payment = $this->pay($this->postBill(), 1130);
        $cheque = $this->pay($this->postBill(['vendor_invoice_number' => 'B-2']), 1130, self::CLEARED_CHEQUE);

        $this->api('POST', "/payments/{$payment->id}/reverse", ['reversal_date' => '2026-11-29', 'reason' => 'Mistake'])->assertUnprocessable();
        $this->api('POST', "/payments/{$cheque->id}/bounce-cheque", ['bounce_date' => '2026-11-29', 'reason' => 'No funds'])->assertUnprocessable();

        $this->assertSame(2, Payment::where('status', Payment::STATUS_POSTED)->count());
        $this->assertSame('-2260.00', $this->balance($this->bank->coa_account_id));
    }

    public function test_an_invoice_with_only_withheld_tax_settled_cannot_be_reversed(): void
    {
        $invoice = $this->postInvoice();
        $this->receive($invoice, 0, 1500);

        $this->api('POST', "/sales-invoices/{$invoice->id}/reverse", ['reversal_date' => self::DATE, 'reason' => 'Mistake'])->assertUnprocessable();

        $this->assertSame('111500.00', $this->balance($this->accountId('1100')));
    }

    public function test_a_cheque_is_taken_back_as_bounced_not_reversed(): void
    {
        $bill = $this->postBill();
        $cheque = $this->pay($bill, 1130, self::CLEARED_CHEQUE);

        $response = $this->reversePayment($cheque)->assertUnprocessable();

        $this->assertStringContainsString('bounced', $response->json('message'));
        $this->assertSame('paid', $bill->fresh()->payment_status);
    }

    public function test_reversing_a_payment_needs_its_own_permission(): void
    {
        $payment = $this->pay($this->postBill(), 1130);
        $viewer = $this->createMember($this->firstCompany, 'viewer');

        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/v1/payments/{$payment->id}/reverse", ['reversal_date' => self::DATE, 'reason' => 'Mistake'])
            ->assertForbidden();
    }

    public function test_entries_of_documents_are_not_reversed_on_the_journals_page(): void
    {
        $invoice = $this->postInvoice();
        $this->creditInvoice($invoice, 1000);
        $bill = $this->postBill();
        $this->api('POST', '/debit-notes', [
            'purchase_invoice_id' => $bill->id,
            'note_date' => self::DATE,
            'reason' => 'Returned',
            'items' => [$this->expenseLine(100)],
        ])->assertCreated();
        $this->reversePayment($this->pay($bill, 500))->assertOk();
        $this->settleClaim($this->claimExpense());
        $this->buyAsset();

        $entries = JournalEntry::whereNotNull('source_type')->where('status', JournalEntry::STATUS_POSTED)->get();

        $this->assertEqualsCanonicalizing([
            SalesInvoice::class, CreditNote::class, PurchaseInvoice::class, DebitNote::class,
            Payment::class, ExpenseClaim::class, ExpenseClaimSettlement::class, FixedAsset::class,
        ], $entries->pluck('source_type')->all());
        $listed = collect($this->api('GET', '/journal-entries')->json('data'))->keyBy('id');
        foreach ($entries as $entry) {
            $this->assertStringContainsString($entry->entry_number, $this->reverseEntry($entry->id)->assertUnprocessable()->json('message'));
            $this->assertSame(JournalEntry::STATUS_POSTED, $entry->fresh()->status);
            $this->assertNotNull($listed[$entry->id]['corrected_elsewhere'], $entry->source_type);
            $hint = $this->api('GET', "/journal-entries/{$entry->id}")->json('data.corrected_elsewhere');
            $this->assertNotNull($hint, $entry->source_type);
            $this->assertSame($entry->reverses_entry_id !== null, str_contains($hint, 'undoes another entry'), $entry->source_type);
        }
    }

    public function test_reversing_a_withheld_tax_deposit_makes_the_tax_due_again(): void
    {
        $bill = $this->postBill(['tds_category_id' => TdsCategory::where('code', 'TDS-SVC-VAT-1.5')->sole()->id]);
        $tds = TdsEntry::where('source_type', PurchaseInvoice::class)->where('source_id', $bill->id)->sole();
        $deposit = fn (): TestResponse => $this->api('POST', "/tds-entries/{$tds->id}/settle", [
            'bank_account_id' => $this->bank->id,
            'settlement_date' => self::DATE,
            'voucher_no' => 'V-1',
        ]);
        $deposit()->assertOk();

        $this->reverseEntry($tds->fresh()->settlement_journal_entry_id)->assertCreated();

        $tds->refresh();
        $this->assertSame(['pending', null, null, null], [$tds->status, $tds->certificate_or_voucher_no, $tds->settled_at, $tds->settlement_journal_entry_id]);
        $this->assertSame('-15.00', $this->balance($this->accountId('2220')));
        $deposit()->assertOk();
        $this->assertSame('0.00', $this->balance($this->accountId('2220')));
    }

    public function test_reversing_a_vat_settlement_makes_the_vat_due_again(): void
    {
        $this->postInvoice();
        $settle = fn (): TestResponse => $this->api('POST', '/vat-reports/settle', [
            'vat_period' => self::VAT_PERIOD,
            'payment_date' => '2026-12-02',
            'bank_account_id' => $this->bank->id,
            'payment_voucher_no' => 'RBB-1',
        ]);
        $entryId = $settle()->assertOk()->json('data.settlement_journal_entry_id');

        $this->reverseEntry($entryId)->assertCreated();

        $vatReturn = VatReturn::where('bs_period', self::VAT_PERIOD)->sole();
        $this->assertSame(
            ['finalized', 'unpaid', null, null, null],
            [$vatReturn->status, $vatReturn->settlement_status, $vatReturn->payment_voucher_no, $vatReturn->payment_date, $vatReturn->settlement_journal_entry_id],
        );
        $this->assertSame('-13000.00', $this->balance($this->accountId('2200')));
        $settle()->assertOk();
        $this->assertSame('0.00', $this->balance($this->accountId('2200')));
    }

    public function test_reversing_an_advance_tax_payment_takes_it_out_of_the_income_tax_return(): void
    {
        $fiscalYearId = $this->fiscalYearId();
        $this->api('GET', "/advance-tax-installments?fiscal_year_id={$fiscalYearId}")->assertOk();
        $installment = AdvanceTaxInstallment::where('fiscal_year_id', $fiscalYearId)->where('installment_number', 1)->sole();
        $pay = fn (int $amount): TestResponse => $this->api('POST', "/advance-tax-installments/{$installment->id}/pay", [
            'bank_account_id' => $this->bank->id,
            'payment_date' => self::DATE,
            'amount_npr' => $amount,
            'voucher_no' => 'ADV-1',
        ]);
        $paidInReturn = fn (): string => $this->api('GET', "/tax-computation?fiscal_year_id={$fiscalYearId}")->json('data.tax_credits.sec94_advance_tax_paid_npr');
        $pay(20000)->assertOk();
        $this->assertSame('20000.00', $paidInReturn());

        $this->reverseEntry($installment->fresh()->journal_entry_id)->assertCreated();

        $installment->refresh();
        $this->assertSame(
            ['pending', '0.0000', null, null, null],
            [$installment->status, $installment->paid_amount_npr, $installment->payment_date, $installment->voucher_no, $installment->journal_entry_id],
        );
        $this->assertSame('0.00', $paidInReturn());
        $pay(25000)->assertOk();
        $this->assertSame('25000.00', $paidInReturn());
    }

    public function test_income_tax_return_is_open_again_after_its_provision_is_reversed(): void
    {
        $this->postInvoice();
        $entryId = $this->saveIncomeTaxReturn(25, true)->assertOk()->json('record.provision_journal_entry_id');
        $this->saveIncomeTaxReturn(20, false)->assertUnprocessable();
        $this->assertSame('25.0000', CorporateTaxComputation::sole()->corporate_tax_rate_percent);

        $this->reverseEntry($entryId)->assertCreated();

        $computation = CorporateTaxComputation::sole();
        $this->assertSame(['draft', null, null], [$computation->status, $computation->finalized_at, $computation->provision_journal_entry_id]);
        $this->assertSame('0.00', $this->balance($this->accountId('2410')));
        $this->saveIncomeTaxReturn(20, false)->assertOk();
        $this->saveIncomeTaxReturn(20, true)->assertOk();
        $this->assertSame('-20000.00', $this->balance($this->accountId('2410')));
    }

    public function test_income_tax_return_is_not_locked_by_a_provision_that_is_already_reversed(): void
    {
        $this->postInvoice();
        $this->saveIncomeTaxReturn(25, true)->assertOk();
        $this->app->make(JournalPostingService::class)
            ->reverseEntry(CorporateTaxComputation::sole()->provisionJournalEntry, self::DATE, 'Mistake');

        $this->saveIncomeTaxReturn(20, true)->assertOk();

        $this->assertSame('-20000.00', $this->balance($this->accountId('2410')));
    }

    public function test_a_provision_reversed_in_the_next_year_is_not_income_of_that_year(): void
    {
        $this->postEntry(['5300' => 25000, '2410' => -25000], '2026-07-16');
        $this->reverseEntry(JournalEntry::sole()->id)->assertCreated();

        $computation = $this->api('GET', "/tax-computation?fiscal_year_id={$this->fiscalYearId()}")->assertOk()->json('data');

        $this->assertSame('0.00', $computation['accounting_summary']['accounting_net_profit_before_tax_npr']);
        $this->assertSame('0.00', $computation['tax_calculation']['total_tax_liability_npr']);
    }

    public function test_reversing_a_bank_adjustment_makes_the_statement_line_unmatched_again(): void
    {
        $line = $this->adjustedBankLine();

        $this->reverseEntry($line->matchedJournalLine->journal_entry_id)->assertCreated();

        $this->assertUnexplained($line);
        $this->api('POST', "/bank-statements/{$line->bank_statement_id}/auto-match")->assertOk()->assertJsonPath('matched_count', 0);
        $this->assertUnexplained($line);
    }

    public function test_unmatching_an_adjusted_bank_line_takes_its_entry_back(): void
    {
        $line = $this->adjustedBankLine();

        $this->api('POST', "/bank-statement-lines/{$line->id}/unmatch")->assertOk();

        $this->assertUnexplained($line);
        $this->assertSame('0.00', $this->balance($this->accountId('5250')));
        $this->adjust($line->id);
        $this->assertSame('500.00', $this->balance($this->accountId('5250')));
        $this->api('POST', "/bank-statements/{$line->bank_statement_id}/finalize")->assertOk();
    }

    public function test_an_adjustment_that_a_reconciled_statement_of_another_bank_shows_is_not_undone(): void
    {
        $line = $this->bankLine(500);
        $otherBank = $this->bank->replicate()->fill(['account_name' => 'Savings', 'coa_account_id' => $this->accountId('1025')]);
        $otherBank->save();
        $this->adjust($line->id, $otherBank->coa_account_id);
        $received = $this->bankLine(-500, bank: $otherBank);
        $this->api('POST', "/bank-statements/{$received->bank_statement_id}/finalize")->assertOk();

        $this->api('POST', "/bank-statement-lines/{$line->id}/unmatch")->assertUnprocessable();

        $this->assertSame(BankStatementLine::STATUS_ADJUSTED, $line->fresh()->match_status);
        $this->assertSame('500.00', $this->balance($otherBank->coa_account_id));
    }

    public function test_an_adjusted_bank_line_is_not_matched_to_a_second_entry(): void
    {
        $line = $this->adjustedBankLine();
        $feeId = $this->postEntry(['5250' => 500, '1020' => -500]);
        $bankLineId = JournalEntryLine::where('journal_entry_id', $feeId)->where('account_id', $this->bank->coa_account_id)->sole()->id;

        $this->api('POST', "/bank-statement-lines/{$line->id}/match", ['journal_entry_line_id' => $bankLineId])->assertUnprocessable();

        $this->assertSame(BankStatementLine::STATUS_ADJUSTED, $line->fresh()->match_status);
    }

    public function test_an_undone_adjustment_is_not_money_in_transit(): void
    {
        $line = $this->adjustedBankLine();
        $this->api('POST', "/bank-statement-lines/{$line->id}/unmatch")->assertOk();
        $this->adjust($line->id);

        $this->api('GET', "/bank-statements/{$line->bank_statement_id}")
            ->assertOk()
            ->assertJsonPath('data.brs.deposits_in_transit_npr', '0.00')
            ->assertJsonPath('data.brs.unpresented_cheques_npr', '0.00')
            ->assertJsonPath('data.brs.is_balanced', true);
    }

    public function test_an_entry_whose_reversal_is_reversed_counts_again_on_the_bank_statement(): void
    {
        $entryId = $this->postEntry(['5250' => 700, '1020' => -700]);
        $reversalId = $this->reverseEntry($entryId, self::DATE)->assertCreated()->json('data.id');
        $this->reverseEntry($reversalId, self::DATE)->assertCreated();
        $fee = $this->adjustedBankLine();

        $this->api('GET', "/bank-statements/{$fee->bank_statement_id}")
            ->assertOk()
            ->assertJsonPath('data.brs.deposits_in_transit_npr', '0.00')
            ->assertJsonPath('data.brs.unpresented_cheques_npr', '700.00')
            ->assertJsonPath('data.brs.is_balanced', true);
        $this->assertSame($entryId, $this->bankLine(700)->matchedJournalLine?->journal_entry_id);
    }

    public function test_a_bounced_cheque_the_bank_has_not_shown_yet_stays_in_transit(): void
    {
        $cheque = $this->pay($this->postBill(), 1130, self::CLEARED_CHEQUE);
        $this->api('POST', "/payments/{$cheque->id}/bounce-cheque", ['bounce_date' => self::DATE, 'reason' => 'No funds'])->assertOk();
        $line = $this->adjustedBankLine();

        $this->api('GET', "/bank-statements/{$line->bank_statement_id}")
            ->assertOk()
            ->assertJsonPath('data.brs.deposits_in_transit_npr', '1130.00')
            ->assertJsonPath('data.brs.unpresented_cheques_npr', '1130.00');
    }

    public function test_reversing_a_payment_leaves_its_bank_line_to_be_explained(): void
    {
        $bill = $this->postBill();
        $payment = $this->pay($bill, 1130);
        $line = $this->bankLine(1130);
        $this->assertSame(BankStatementLine::STATUS_MATCHED, $line->match_status);

        $this->reversePayment($payment)->assertOk();

        $this->assertUnexplained($line);
        $this->pay($bill, 1130);
        $this->api('POST', "/bank-statements/{$line->bank_statement_id}/auto-match")->assertOk()->assertJsonPath('matched_count', 1);
        $this->assertSame(JournalEntry::STATUS_POSTED, $line->fresh()->matchedJournalLine->journalEntry->status);
    }

    public function test_a_bounced_cheque_keeps_its_bank_line_because_the_bank_shows_both_movements(): void
    {
        $cheque = $this->pay($this->postBill(), 1130, self::CLEARED_CHEQUE);
        $line = $this->bankLine(1130);

        $this->api('POST', "/payments/{$cheque->id}/bounce-cheque", ['bounce_date' => '2026-12-01', 'reason' => 'No funds'])->assertOk();

        $this->assertSame(BankStatementLine::STATUS_MATCHED, $line->fresh()->match_status);
        $returned = $this->bankLine(-1130, '2026-12-01');
        $this->assertSame(BankStatementLine::STATUS_MATCHED, $returned->match_status);
    }

    public function test_an_adjustment_of_a_reconciled_bank_statement_cannot_be_reversed(): void
    {
        $line = $this->adjustedBankLine();
        $this->api('POST', "/bank-statements/{$line->bank_statement_id}/finalize")->assertOk();
        $entry = $line->matchedJournalLine->journalEntry;

        $this->reverseEntry($entry->id)->assertUnprocessable();

        $this->assertSame(JournalEntry::STATUS_POSTED, $entry->fresh()->status);
        $this->assertSame(BankStatementLine::STATUS_ADJUSTED, $line->fresh()->match_status);
    }

    public function test_the_reversal_of_a_tax_deposit_cannot_be_reversed_itself(): void
    {
        $this->postInvoice();
        $entryId = $this->api('POST', '/vat-reports/settle', [
            'vat_period' => self::VAT_PERIOD,
            'payment_date' => '2026-12-02',
            'bank_account_id' => $this->bank->id,
        ])->assertOk()->json('data.settlement_journal_entry_id');
        $reversalId = $this->reverseEntry($entryId)->assertCreated()->json('data.id');

        $this->reverseEntry($reversalId)->assertUnprocessable();

        $this->assertSame('-13000.00', $this->balance($this->accountId('2200')));
    }

    public function test_journal_search_finds_entries_older_than_the_listed_ones(): void
    {
        $entry = JournalEntry::findOrFail($this->postEntry(['5250' => 500, '1020' => -500]));
        JournalEntry::insert(array_map(fn (int $number): array => [
            ...$entry->only(['fiscal_year_id', 'fiscal_period_id', 'vat_period', 'status']),
            'entry_number' => "JE-NEWER-{$number}",
            'entry_date' => '2026-12-05',
            'bs_date' => '2083-08-19',
            'description' => 'Newer entry',
        ], range(1, 100)));

        $this->assertNotContains($entry->entry_number, $this->api('GET', '/journal-entries')->assertOk()->json('data.*.entry_number'));
        $this->api('GET', "/journal-entries?search={$entry->entry_number}")
            ->assertOk()
            ->assertJsonPath('data.*.entry_number', [$entry->entry_number]);
        foreach (['Manual entry', '5250', 'Bank — NPR', $entry->bs_date] as $term) {
            $this->api('GET', "/journal-entries?search={$term}")->assertOk()->assertJsonPath('data.*.entry_number', [$entry->entry_number]);
        }
    }

    public function test_manual_entries_stay_reversible_on_the_journals_page(): void
    {
        $entryId = $this->postEntry(['5120' => 100, '1020' => -100]);

        $this->api('GET', "/journal-entries/{$entryId}")->assertJsonPath('data.corrected_elsewhere', null);
        $this->reverseEntry($entryId)->assertCreated();
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('documentsPostedInOneStep')]
    public function test_a_document_that_cannot_be_posted_is_not_left_behind_as_a_draft(string $model, string $path, string $request): void
    {
        $data = $this->{$request}();
        FiscalPeriod::where('period_code', self::VAT_PERIOD)->sole()->update(['is_closed' => true]);

        $this->api('POST', $path, $data)->assertUnprocessable();

        $this->assertSame(0, $model::count());
    }

    /**
     * @return array<string, array{class-string, string, string}>
     */
    public static function documentsPostedInOneStep(): array
    {
        return [
            'sales invoice' => [SalesInvoice::class, '/sales-invoices', 'invoiceData'],
            'purchase bill' => [PurchaseInvoice::class, '/purchase-invoices', 'billData'],
            'expense claim' => [ExpenseClaim::class, '/expense-claims', 'claimData'],
        ];
    }

    public function test_a_payment_cannot_name_the_same_document_twice(): void
    {
        $invoice = $this->postInvoice();
        $bill = $this->postBill();

        $this->api('POST', '/payments/receipts', [
            'client_id' => $invoice->client_id,
            'bank_account_id' => $this->bank->id,
            'payment_date' => self::DATE,
            'allocations' => [
                ['sales_invoice_id' => $invoice->id, 'cash_amount' => 113000],
                ['sales_invoice_id' => "+{$invoice->id}", 'cash_amount' => 113000],
            ],
        ])->assertUnprocessable();
        $this->api('POST', '/payments/disbursements', [
            'vendor_id' => $bill->vendor_id,
            'bank_account_id' => $this->bank->id,
            'payment_date' => self::DATE,
            'allocations' => array_fill(0, 2, ['purchase_invoice_id' => $bill->id, 'cash_amount' => 1130]),
        ])->assertUnprocessable();

        $this->assertSame(0, Payment::count());
    }

    public function test_an_older_cheque_that_names_a_bill_twice_cannot_be_cleared(): void
    {
        $bill = $this->postBill();
        $cheque = $this->pay($bill, 1130, [...self::CLEARED_CHEQUE, 'cheque_status' => 'pending']);
        $cheque->allocations()->sole()->replicate()->save();

        $this->api('POST', "/payments/{$cheque->id}/clear-cheque", ['cleared_date' => self::DATE])->assertUnprocessable();

        $this->assertSame('0.0000', $bill->fresh()->paid_amount);
    }

    public function test_a_quotation_that_cannot_be_marked_converted_leaves_no_invoice_behind(): void
    {
        $data = $this->invoiceData();
        $quotationId = $this->api('POST', '/quotations', [...$data, 'quotation_date' => self::DATE])->assertCreated()->json('data.id');
        Quotation::updating(fn () => throw new LogicException('Stopped'));

        $this->api('POST', "/quotations/{$quotationId}/convert", ['invoice_date' => self::DATE])->assertUnprocessable();

        $this->assertSame(0, SalesInvoice::count());
    }

    /**
     * @param  array<string, int>  $lines
     */
    #[DataProvider('cashMovements')]
    public function test_cash_flow_groups_a_movement_by_everything_it_paid_for(array $lines, string $activity): void
    {
        $this->postEntry($lines);

        $report = $this->api('GET', '/reports/cash-flow?from_date='.self::DATE.'&to_date='.self::DATE)->assertOk()->json('data');

        $this->assertSame($activity, $report['movements'][0]['category']);
        $this->assertSame(number_format($lines['1020'], 2, '.', ''), $report["{$activity}_cash_flow_npr"]);
    }

    /**
     * @return array<string, array{array<string, int>, string}>
     */
    public static function cashMovements(): array
    {
        return [
            'asset bought with VAT' => [['1500' => 100000, '1200' => 13000, '1020' => -113000], 'investing'],
            'asset bought with VAT listed first' => [['1200' => 13000, '1500' => 100000, '1020' => -113000], 'investing'],
            'expense paid with VAT' => [['5120' => 1000, '1200' => 130, '1020' => -1130], 'operating'],
            'share capital with a fee' => [['1020' => 99000, '5250' => 1000, '3010' => -100000], 'financing'],
        ];
    }

    public function test_cash_flow_counts_the_asset_part_of_a_paid_bill_as_investing(): void
    {
        $payment = $this->pay($this->postBill(['items' => [$this->assetLine(100000), $this->expenseLine(25000)]]), 70625);

        $this->assertCashFlow(investing: '-56500.00', operating: '-14125.00');

        $this->reversePayment($payment)->assertOk();

        $this->assertCashFlow(investing: '0.00', operating: '0.00');
    }

    public function test_cash_flow_leaves_out_what_was_returned_before_the_payment(): void
    {
        $bill = $this->postBill(['items' => [$this->assetLine(100000), $this->expenseLine(25000)]]);
        $this->returnToVendor($bill, $this->assetLine(100000));

        $this->pay($bill, 28250);

        $this->assertCashFlow(investing: '0.00', operating: '-28250.00');
    }

    public function test_cash_flow_keeps_a_payment_that_was_made_before_the_return(): void
    {
        $bill = $this->postBill(['items' => [$this->assetLine(100000), $this->expenseLine(25000)]]);
        $this->pay($bill, 28250);

        $this->returnToVendor($bill, $this->assetLine(100000));

        $this->assertCashFlow(investing: '-22600.00', operating: '-5650.00');
    }

    public function test_cash_flow_never_counts_more_than_the_payment_when_a_return_went_to_another_account(): void
    {
        $bill = $this->postBill(['items' => [$this->assetLine(100000)]]);
        $this->returnToVendor($bill, $this->expenseLine(10000));

        $this->pay($bill, 101700);

        $this->assertCashFlow(investing: '-101700.00', operating: '0.00');
    }

    public function test_cash_flow_counts_an_asset_on_an_expense_claim_as_investing(): void
    {
        $claim = $this->claimData();
        $claim['items'] = [
            [...$claim['items'][0], 'expense_account_id' => $this->accountId('1500'), 'subtotal_npr' => 600],
            [...$claim['items'][0], 'subtotal_npr' => 400],
        ];

        $this->settleClaim($this->api('POST', '/expense-claims', $claim)->assertCreated()->json('data.id'));

        $this->assertCashFlow(investing: '-600.00', operating: '-400.00');
    }

    private function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->actingAs($this->accountant, 'sanctum')->json($method, "/api/v1{$path}", $data);
    }

    private function assertCashFlow(string $investing, string $operating): void
    {
        $report = $this->api('GET', '/reports/cash-flow?from_date='.self::DATE.'&to_date='.self::DATE)->assertOk()->json('data');

        $this->assertSame(
            [$investing, $operating, Money::add($investing, $operating, 2)],
            [$report['investing_cash_flow_npr'], $report['operating_cash_flow_npr'], $report['net_cash_change_npr']],
        );
    }

    private function reversePayment(Payment $payment): TestResponse
    {
        return $this->api('POST', "/payments/{$payment->id}/reverse", ['reversal_date' => self::DATE, 'reason' => 'Mistake']);
    }

    private function reverseEntry(int $journalEntryId, string $date = '2026-12-05'): TestResponse
    {
        return $this->api('POST', "/journal-entries/{$journalEntryId}/reverse", ['reversal_date' => $date, 'reason' => 'Mistake']);
    }

    private function saveIncomeTaxReturn(int $taxRate, bool $finalize): TestResponse
    {
        return $this->api('POST', '/tax-computation', [
            'fiscal_year_id' => $this->fiscalYearId(),
            'corporate_tax_rate_percent' => $taxRate,
            'it_export_concession_percent' => 0,
            'finalize' => $finalize,
            'post_provision_je' => $finalize,
            'provision_date' => self::DATE,
        ]);
    }

    private function accountId(string $code): int
    {
        return Account::where('code', $code)->sole()->id;
    }

    private function fiscalYearId(): int
    {
        return FiscalYear::where('start_bs_year', 2083)->sole()->id;
    }

    /**
     * Debit less credit over every posted and reversed entry.
     */
    private function balance(int $accountId): string
    {
        $lines = JournalEntryLine::where('account_id', $accountId)
            ->whereRelation('journalEntry', 'status', '!=', JournalEntry::STATUS_DRAFT)
            ->get();

        return Money::sub(Money::sum($lines->pluck('debit_npr')->all()), Money::sum($lines->pluck('credit_npr')->all()), 2);
    }

    /**
     * @param  array<string, int>  $lines  debit less credit by account code
     */
    private function postEntry(array $lines, string $date = self::DATE): int
    {
        return $this->api('POST', '/journal-entries', [
            'entry_date' => $date,
            'description' => 'Manual entry',
            'post_immediately' => true,
            'lines' => collect($lines)->map(fn (int $amount, string $code) => [
                'account_id' => $this->accountId($code),
                'debit_npr' => max($amount, 0),
                'credit_npr' => max(-$amount, 0),
            ])->values()->all(),
        ])->assertCreated()->json('data.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceData(): array
    {
        return [
            'client_id' => Client::firstOrCreate(['code' => 'CL-LEDGER'], [
                'name' => 'Ledger Client',
                'client_type' => 'domestic_b2b',
                'pan_number' => '600112233',
                'country' => 'Nepal',
                'currency_code' => 'NPR',
            ])->id,
            'invoice_date' => self::DATE,
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Services', 'quantity' => 1, 'unit_price' => 100000]],
        ];
    }

    private function postInvoice(): SalesInvoice
    {
        return SalesInvoice::findOrFail($this->api('POST', '/sales-invoices', $this->invoiceData())->assertCreated()->json('data.id'));
    }

    private function creditInvoice(SalesInvoice $invoice, int $amount): void
    {
        $this->api('POST', '/credit-notes', [
            'sales_invoice_id' => $invoice->id,
            'note_date' => self::DATE,
            'reason' => 'Refund',
            'items' => [['description' => 'Refund', 'quantity' => 1, 'unit_price' => $amount]],
        ])->assertCreated();
    }

    private function receive(SalesInvoice $invoice, int $cash, int $tds = 0): Payment
    {
        return Payment::findOrFail($this->api('POST', '/payments/receipts', [
            'client_id' => $invoice->client_id,
            'bank_account_id' => $this->bank->id,
            'payment_date' => self::DATE,
            'allocations' => [['sales_invoice_id' => $invoice->id, 'cash_amount' => $cash, 'tds_amount' => $tds]],
        ])->assertCreated()->json('data.id'));
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseLine(int $amount): array
    {
        return [
            'description' => 'Supplies',
            'quantity' => 1,
            'unit_price' => $amount,
            'expense_account_id' => $this->accountId('5120'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function assetLine(int $amount): array
    {
        return [...$this->expenseLine($amount), 'expense_account_id' => $this->accountId('1500')];
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function returnToVendor(PurchaseInvoice $bill, array $line): void
    {
        $this->api('POST', '/debit-notes', [
            'purchase_invoice_id' => $bill->id,
            'note_date' => self::DATE,
            'reason' => 'Returned',
            'items' => [$line],
        ])->assertCreated();
    }

    /**
     * @return array<string, mixed>
     */
    private function billData(): array
    {
        return [
            'vendor_id' => Vendor::firstOrCreate(['code' => 'VN-LEDGER'], [
                'name' => 'Ledger Vendor',
                'vendor_type' => 'local_vat',
                'is_vat_registered' => true,
                'pan_number' => '600223344',
                'country' => 'Nepal',
                'currency_code' => 'NPR',
            ])->id,
            'vendor_invoice_number' => 'B-1',
            'bill_date' => self::DATE,
            'purchase_type' => 'local',
            'post_immediately' => true,
            'items' => [$this->expenseLine(1000)],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function postBill(array $overrides = []): PurchaseInvoice
    {
        return PurchaseInvoice::findOrFail(
            $this->api('POST', '/purchase-invoices', [...$this->billData(), ...$overrides])->assertCreated()->json('data.id')
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pay(PurchaseInvoice $bill, int $cash, array $overrides = []): Payment
    {
        return Payment::findOrFail($this->api('POST', '/payments/disbursements', [
            'vendor_id' => $bill->vendor_id,
            'bank_account_id' => $this->bank->id,
            'payment_date' => self::DATE,
            'allocations' => [['purchase_invoice_id' => $bill->id, 'cash_amount' => $cash]],
            ...$overrides,
        ])->assertCreated()->json('data.id'));
    }

    private function payAndReload(PurchaseInvoice $bill, int $cash): PurchaseInvoice
    {
        $this->pay($bill, $cash);

        return $bill->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function claimData(): array
    {
        return [
            'claim_type' => 'employee_reimbursement',
            'employee_id' => Employee::firstOrCreate(['employee_code' => 'EMP-LEDGER'], ['full_name' => 'Claimant'])->id,
            'claim_date' => self::DATE,
            'title' => 'Site materials',
            'approve_immediately' => true,
            'items' => [[
                'expense_account_id' => $this->accountId('5110'),
                'vendor_name' => 'Local Shop',
                'vendor_pan' => '600998877',
                'expense_date' => self::DATE,
                'invoice_type' => 'pan_bill',
                'payment_method_by_claimant' => 'bank_transfer',
                'description' => 'Materials',
                'subtotal_npr' => 1000,
            ]],
        ];
    }

    private function claimExpense(): int
    {
        return $this->api('POST', '/expense-claims', $this->claimData())->assertCreated()->json('data.id');
    }

    private function settleClaim(int $claimId): void
    {
        $this->api('POST', "/expense-claims/{$claimId}/settle", [
            'bank_account_id' => $this->bank->id,
            'settlement_date' => self::DATE,
            'amount_npr' => 1000,
            'payment_method' => 'bank_transfer',
        ])->assertSuccessful();
    }

    private function buyAsset(): void
    {
        $this->api('POST', '/fixed-assets', [
            'name' => 'Laptop',
            'tax_pool' => 'B',
            'asset_account_id' => $this->accountId('1500'),
            'acquisition_date' => self::DATE,
            'cost_npr' => 90000,
            'salvage_value_npr' => 0,
            'useful_life_years' => 5,
            'post_acquisition_je' => true,
            'bank_account_id' => $this->bank->id,
        ])->assertCreated();
    }

    private function assertUnexplained(BankStatementLine $line): void
    {
        $line->refresh();

        $this->assertSame([BankStatementLine::STATUS_UNMATCHED, null], [$line->match_status, $line->matched_journal_line_id]);
    }

    /**
     * A statement with one line, matched to the books when they hold the same amount.
     *
     * @param  int  $withdrawal  negative for money that came in
     */
    private function bankLine(int $withdrawal, string $date = self::DATE, ?BankAccount $bank = null): BankStatementLine
    {
        return BankStatementLine::findOrFail($this->api('POST', '/bank-statements', [
            'bank_account_id' => ($bank ?? $this->bank)->id,
            'from_date' => $date,
            'to_date' => $date,
            'opening_balance' => 0,
            'closing_balance' => -$withdrawal,
            'auto_match' => true,
            'lines' => [[
                'transaction_date' => $date,
                'description' => 'Bank movement',
                'debit_amount' => max($withdrawal, 0),
                'credit_amount' => max(-$withdrawal, 0),
            ]],
        ])->assertCreated()->json('data.statement.lines.0.id'));
    }

    private function adjust(int $lineId, ?int $counterAccountId = null): void
    {
        $this->api('POST', "/bank-statement-lines/{$lineId}/adjust", [
            'counter_account_id' => $counterAccountId ?? $this->accountId('5250'),
            'explanation' => 'Fee',
        ])->assertCreated();
    }

    private function adjustedBankLine(): BankStatementLine
    {
        $line = $this->bankLine(500);
        $this->adjust($line->id);

        return $line->fresh('matchedJournalLine.journalEntry');
    }
}

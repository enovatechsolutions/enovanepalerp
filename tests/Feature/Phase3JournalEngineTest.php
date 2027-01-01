<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\Client;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\VatReturn;
use App\Services\JournalPostingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class Phase3JournalEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_rejects_unbalanced_or_header_account_journal_entries(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bank = Account::where('code', '1020')->firstOrFail();
        $equity = Account::where('code', '3010')->firstOrFail();
        $header = Account::where('code', '1000')->firstOrFail();

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/journal-entries', [
                'entry_date' => '2026-11-30',
                'description' => 'Unbalanced test',
                'post_immediately' => true,
                'lines' => [
                    ['account_id' => $bank->id, 'debit_npr' => 1000, 'credit_npr' => 0],
                    ['account_id' => $equity->id, 'debit_npr' => 0, 'credit_npr' => 900],
                ],
            ])
            ->assertStatus(422);

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/journal-entries', [
                'entry_date' => '2026-11-30',
                'description' => 'Header account test',
                'lines' => [
                    ['account_id' => $header->id, 'debit_npr' => 1000, 'credit_npr' => 0],
                    ['account_id' => $equity->id, 'debit_npr' => 0, 'credit_npr' => 1000],
                ],
            ])
            ->assertStatus(422);
    }

    public function test_posts_balanced_entry_enforces_immutability_and_reverses_cleanly(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bank = Account::where('code', '1020')->firstOrFail();
        $equity = Account::where('code', '3010')->firstOrFail();

        $res = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/journal-entries', [
                'entry_date' => '2026-11-30',
                'description' => 'Initial capital injection',
                'post_immediately' => true,
                'lines' => [
                    ['account_id' => $bank->id, 'debit_npr' => 500000, 'credit_npr' => 0],
                    ['account_id' => $equity->id, 'debit_npr' => 0, 'credit_npr' => 500000],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.bs_date', '2083-08-15');

        $jeId = $res->json('data.id');
        $je = JournalEntry::findOrFail($jeId);

        // Immutability check: cannot delete or edit posted journal entry directly
        try {
            $je->delete();
            $this->fail('Expected LogicException when deleting posted journal entry.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        // General Ledger balance check
        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/general-ledger?account_id={$bank->id}")
            ->assertOk()
            ->assertJsonPath('closing_balance_npr', '500000.00');

        // Reversal entry
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/journal-entries/{$jeId}/reverse", [
                'reversal_date' => '2026-11-30',
                'reason' => 'Booked to wrong bank account',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'posted');

        $this->assertDatabaseHas('journal_entries', [
            'id' => $jeId,
            'status' => 'reversed',
        ]);

        // Net balance after reversal returns to zero
        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/general-ledger?account_id={$bank->id}")
            ->assertOk()
            ->assertJsonPath('closing_balance_npr', '0.00');
    }

    public function test_rejects_posting_into_closed_period(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bank = Account::where('code', '1020')->firstOrFail();
        $equity = Account::where('code', '3010')->firstOrFail();

        FiscalPeriod::where('period_code', '2083-08')->update(['is_closed' => true]);

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/journal-entries', [
                'entry_date' => '2026-11-30',
                'description' => 'Closed period attempt',
                'post_immediately' => true,
                'lines' => [
                    ['account_id' => $bank->id, 'debit_npr' => 1000, 'credit_npr' => 0],
                    ['account_id' => $equity->id, 'debit_npr' => 0, 'credit_npr' => 1000],
                ],
            ])
            ->assertStatus(422);
    }

    public function test_journal_index_and_show_include_source_summary_and_item_details(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        $client = Client::create([
            'code' => 'CL-JE-1',
            'name' => 'Himalayan Tech Client',
            'client_type' => 'domestic_b2b',
            'pan_number' => '609876543',
            'vat_number' => '609876543',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $invRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/sales-invoices', [
                'client_id' => $client->id,
                'invoice_date' => '2026-11-30',
                'supply_type' => 'domestic_taxable',
                'post_immediately' => true,
                'items' => [
                    ['description' => 'Annual Cloud Hosting Package', 'quantity' => 1, 'unit_price' => 50000],
                ],
            ])
            ->assertStatus(201);

        $jeId = $invRes->json('data.journal_entry_id');
        $this->assertNotNull($jeId);

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/journal-entries')
            ->assertOk()
            ->assertJsonPath('data.0.id', $jeId)
            ->assertJsonPath('data.0.source_summary.category', 'sales')
            ->assertJsonPath('data.0.source_summary.source_label', 'Sales Invoice')
            ->assertJsonPath('data.0.source_summary.party_name', 'Himalayan Tech Client')
            ->assertJsonPath('data.0.source_summary.item_titles.0', 'Annual Cloud Hosting Package');

        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/journal-entries/{$jeId}")
            ->assertOk()
            ->assertJsonPath('data.source_detail.kind', 'sales_invoice')
            ->assertJsonPath('data.source_detail.items.0.description', 'Annual Cloud Hosting Package');
    }

    public function test_payroll_journal_shows_its_payroll_number_and_period(): void
    {
        $period = FiscalPeriod::where('period_code', '2083-08')->firstOrFail();
        $payrollRun = PayrollRun::create([
            'payroll_number' => 'PAY-2083-08-001',
            'fiscal_year_id' => $period->fiscal_year_id,
            'fiscal_period_id' => $period->id,
            'bs_period' => '2083-08',
            'run_date' => '2026-11-30',
            'bs_date' => '2083-08-14',
        ]);

        $summary = $this->sourceSummaryForJournalOf($payrollRun);

        $this->assertSame('Payroll Run', $summary['source_label']);
        $this->assertSame('PAY-2083-08-001', $summary['doc_number']);
        $this->assertSame('Payroll Period 2083-08', $summary['items_preview']);
    }

    public function test_vat_settlement_journal_shows_its_vat_period(): void
    {
        $period = FiscalPeriod::where('period_code', '2083-08')->firstOrFail();
        $vatReturn = VatReturn::create([
            'fiscal_year_id' => $period->fiscal_year_id,
            'fiscal_period_id' => $period->id,
            'bs_period' => '2083-08',
        ]);

        $summary = $this->sourceSummaryForJournalOf($vatReturn);

        $this->assertSame('VAT Settlement', $summary['source_label']);
        $this->assertSame('2083-08', $summary['doc_number']);
        $this->assertSame('VAT Period 2083-08', $summary['items_preview']);
    }

    public function test_bank_reconciliation_journal_shows_the_statement_line_reference(): void
    {
        $statement = BankStatement::create([
            'statement_number' => 'BRS-2083-08-001',
            'bank_account_id' => BankAccount::where('currency_code', 'NPR')->firstOrFail()->id,
            'from_date' => '2026-11-17',
            'to_date' => '2026-12-15',
            'from_bs_date' => '2083-08-01',
            'to_bs_date' => '2083-08-29',
        ]);
        $statementLine = $statement->lines()->create([
            'line_number' => 1,
            'transaction_date' => '2026-11-30',
            'bs_date' => '2083-08-14',
            'reference_no' => 'CHG-7781',
            'description' => 'Quarterly service charge',
        ]);

        $summary = $this->sourceSummaryForJournalOf($statementLine);

        $this->assertSame('Bank Reconciliation', $summary['source_label']);
        $this->assertSame('CHG-7781', $summary['doc_number']);
        $this->assertSame('Quarterly service charge', $summary['items_preview']);
    }

    /**
     * Post a balanced entry for the source record and return the summary the journal list reports for it.
     *
     * @return array<string, mixed>
     */
    private function sourceSummaryForJournalOf(Model $source): array
    {
        $entry = app(JournalPostingService::class)->createAndPost(
            entryDate: '2026-11-30',
            description: 'Entry posted from a source record',
            lines: [
                ['account_id' => Account::where('code', '1020')->value('id'), 'debit_npr' => '1000', 'credit_npr' => '0'],
                ['account_id' => Account::where('code', '3010')->value('id'), 'debit_npr' => '0', 'credit_npr' => '1000'],
            ],
            sourceType: $source::class,
            sourceId: $source->getKey(),
        );

        return $this->actingAs(User::where('email', 'accounts@example.test')->firstOrFail(), 'sanctum')
            ->getJson('/api/v1/journal-entries')
            ->assertOk()
            ->assertJsonPath('data.0.id', $entry->id)
            ->json('data.0.source_summary');
    }
}

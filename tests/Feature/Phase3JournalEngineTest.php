<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Client;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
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
}

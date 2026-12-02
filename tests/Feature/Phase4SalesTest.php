<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Client;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class Phase4SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_quotation_converts_and_domestic_13_percent_invoice_posts_balanced_je_and_preserves_snapshot(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();

        $client = Client::create([
            'code' => 'CL-DOM-1',
            'name' => 'Nepal Telecom Partner Ltd.',
            'client_type' => 'domestic_b2b',
            'pan_number' => '601234567',
            'vat_number' => '601234567',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $qRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/quotations', [
                'client_id' => $client->id,
                'quotation_date' => '2026-11-30',
                'supply_type' => 'domestic_taxable',
                'items' => [
                    ['description' => 'ERP Module Development', 'quantity' => 1, 'unit_price' => 100000],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.grand_total', '113000.0000');

        $invRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/quotations/'.$qRes->json('data.id').'/convert', [
                'invoice_date' => '2026-11-30',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.payment_status', 'unpaid');

        $invId = $invRes->json('data.id');

        $postRes = $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/sales-invoices/{$invId}/post")
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.bs_date', '2083-08-15')
            ->assertJsonPath('data.vat_period', '2083-08');

        $je = $postRes->json('data.journal_entry');
        $this->assertSame('113000.0000', $je['total_debit_npr']);
        $this->assertSame('113000.0000', $je['total_credit_npr']);

        // Snapshot protection: modifying master tax rate later does NOT change posted invoice snapshot
        TaxRate::where('code', 'VAT-13')->update(['rate' => '15.0000']);
        $invoice = SalesInvoice::with('items')->findOrFail($invId);
        $this->assertSame('13.0000', $invoice->items->first()->tax_rate_snapshot);

        // Immutability check
        try {
            $invoice->update(['vat_amount' => '0']);
            $this->fail('Expected LogicException when editing posted invoice.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        // Credit note adjusts Output VAT & AR
        $cnRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/credit-notes', [
                'sales_invoice_id' => $invId,
                'note_date' => '2026-11-30',
                'reason' => 'Post-invoice scope reduction',
                'items' => [
                    ['description' => 'Scope reduction', 'quantity' => 1, 'unit_price' => 20000],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.vat_amount', '2600.0000')
            ->assertJsonPath('data.grand_total', '22600.0000');

        $this->assertSame('22600.0000', $cnRes->json('data.journal_entry.total_debit_npr'));

        // Output VAT net credit balance = 13,000 - 2,600 = 10,400
        $outputVatAcc = Account::where('code', '2200')->firstOrFail();
        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/general-ledger?account_id={$outputVatAcc->id}")
            ->assertOk()
            ->assertJsonPath('closing_balance_npr', '10400.00');
    }

    public function test_foreign_usd_zero_rated_export_invoice_posts_npr_equivalent(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();

        $client = Client::create([
            'code' => 'CL-EXP-1',
            'name' => 'Global SaaS Corp',
            'client_type' => 'foreign_export',
            'country' => 'United States',
            'currency_code' => 'USD',
        ]);

        $res = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/sales-invoices', [
                'client_id' => $client->id,
                'invoice_date' => '2026-11-30',
                'supply_type' => 'export_zero_rated',
                'currency_code' => 'USD',
                'exchange_rate' => 135.50,
                'post_immediately' => true,
                'items' => [
                    ['description' => 'Dedicated Engineering Retainer', 'quantity' => 1, 'unit_price' => 2000],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.vat_amount', '0.0000')
            ->assertJsonPath('data.zero_rated_amount', '2000.0000')
            ->assertJsonPath('data.base_grand_total', '271000.0000');

        $this->assertSame('271000.0000', $res->json('data.journal_entry.total_debit_npr'));
    }
}

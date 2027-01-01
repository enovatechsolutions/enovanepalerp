<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\JournalEntry;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\TdsCategory;
use App\Models\TdsEntry;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChequeTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_pending_client_cheque_tracks_dates_without_posting_gl_until_cleared_on_amount_received_date(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        Sanctum::actingAs($accountant);

        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $tdsCat = TdsCategory::where('code', 'TDS-SVC-VAT-1.5')->firstOrFail();

        $client = Client::create([
            'code' => 'CL-CHQ-01',
            'name' => 'Himalayan Tech Client',
            'client_type' => 'domestic_b2b',
            'pan_number' => '601234567',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        // Invoice: 10,000 + 1,300 VAT = 11,300
        $invRes = $this->postJson('/api/v1/sales-invoices', [
            'client_id' => $client->id,
            'invoice_date' => '2026-11-25',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Consulting Service', 'quantity' => 1, 'unit_price' => 10000]],
        ])->assertStatus(201);

        $invId = $invRes->json('data.id');

        // Record PDC / pending cheque: received Dec 1, cheque date Dec 10
        $pendingRes = $this->postJson('/api/v1/payments/receipts', [
            'client_id' => $client->id,
            'bank_account_id' => $bankNpr->id,
            'payment_method' => 'cheque',
            'cheque_number' => 'CHQ-998877',
            'cheque_bank_name' => 'Nabil Bank Ltd.',
            'cheque_received_date' => '2026-12-01',
            'cheque_date' => '2026-12-10',
            'cheque_status' => 'pending',
            'allocations' => [
                [
                    'sales_invoice_id' => $invId,
                    'cash_amount' => 11150,
                    'tds_amount' => 150,
                    'tds_category_id' => $tdsCat->id,
                ],
            ],
        ]);

        $pendingRes->assertStatus(201)
            ->assertJsonPath('data.status', 'pending_clearance')
            ->assertJsonPath('data.cheque_status', 'pending')
            ->assertJsonPath('data.cheque_number', 'CHQ-998877')
            ->assertJsonPath('data.cheque_bank_name', 'Nabil Bank Ltd.')
            ->assertJsonPath('data.cheque_received_date', '2026-12-01')
            ->assertJsonPath('data.cheque_date', '2026-12-10')
            ->assertJsonPath('data.cheque_cleared_date', null)
            ->assertJsonPath('data.journal_entry_id', null);

        $paymentId = $pendingRes->json('data.id');

        // Invoice must still be unpaid and no TDS entry posted yet
        $invoice = SalesInvoice::findOrFail($invId);
        $this->assertSame('unpaid', $invoice->payment_status);
        $this->assertSame('0.0000', $invoice->paid_amount);
        $this->assertSame(0, TdsEntry::where('source_id', $paymentId)->count());

        // Clear the cheque on Actual Amount Received Date (2026-12-12)
        $clearRes = $this->postJson("/api/v1/payments/{$paymentId}/clear-cheque", [
            'cleared_date' => '2026-12-12',
            'notes' => 'Cleared in Nabil statement',
        ]);

        $clearRes->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.cheque_status', 'cleared')
            ->assertJsonPath('data.cheque_cleared_date', '2026-12-12')
            ->assertJsonPath('data.payment_date', '2026-12-12');

        $this->assertNotNull($clearRes->json('data.cheque_received_bs_date'));
        $this->assertNotNull($clearRes->json('data.cheque_bs_date'));
        $this->assertNotNull($clearRes->json('data.cheque_cleared_bs_date'));

        $jeId = $clearRes->json('data.journal_entry_id');
        $this->assertNotNull($jeId);
        $je = JournalEntry::findOrFail($jeId);
        $this->assertSame('2026-12-12', $je->entry_date->format('Y-m-d'));

        $invoice->refresh();
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertSame('11150.0000', $invoice->paid_amount);
        $this->assertSame('150.0000', $invoice->tds_withheld_amount);

        $this->assertSame(1, TdsEntry::where('source_id', $paymentId)->where('status', 'pending')->count());
    }

    public function test_already_cleared_client_cheque_posts_immediately_with_all_three_dates(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        Sanctum::actingAs($accountant);

        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $client = Client::create([
            'code' => 'CL-CHQ-02',
            'name' => 'Cleared Cheque Client',
            'client_type' => 'domestic_b2b',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $invRes = $this->postJson('/api/v1/sales-invoices', [
            'client_id' => $client->id,
            'invoice_date' => '2026-11-20',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Web App', 'quantity' => 1, 'unit_price' => 5000]],
        ])->assertStatus(201);

        $invId = $invRes->json('data.id');

        $res = $this->postJson('/api/v1/payments/receipts', [
            'client_id' => $client->id,
            'bank_account_id' => $bankNpr->id,
            'payment_method' => 'cheque',
            'cheque_number' => 'CHQ-112233',
            'cheque_bank_name' => 'Siddhartha Bank',
            'cheque_received_date' => '2026-12-01',
            'cheque_date' => '2026-12-03',
            'cheque_status' => 'cleared',
            'cheque_cleared_date' => '2026-12-05',
            'allocations' => [
                [
                    'sales_invoice_id' => $invId,
                    'cash_amount' => 5650,
                ],
            ],
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.cheque_status', 'cleared')
            ->assertJsonPath('data.cheque_received_date', '2026-12-01')
            ->assertJsonPath('data.cheque_date', '2026-12-03')
            ->assertJsonPath('data.cheque_cleared_date', '2026-12-05')
            ->assertJsonPath('data.payment_date', '2026-12-05');

        $invoice = SalesInvoice::findOrFail($invId);
        $this->assertSame('paid', $invoice->payment_status);
    }

    public function test_bounced_cheque_marks_pending_bounced_and_reverses_cleared_cheque(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        Sanctum::actingAs($accountant);

        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $client = Client::create([
            'code' => 'CL-CHQ-03',
            'name' => 'Bounce Test Client',
            'client_type' => 'domestic_b2b',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $invRes = $this->postJson('/api/v1/sales-invoices', [
            'client_id' => $client->id,
            'invoice_date' => '2026-11-20',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 2000]],
        ])->assertStatus(201);
        $invId = $invRes->json('data.id');

        // 1) Bounce a pending cheque
        $p1 = $this->postJson('/api/v1/payments/receipts', [
            'client_id' => $client->id,
            'bank_account_id' => $bankNpr->id,
            'payment_method' => 'cheque',
            'cheque_number' => 'CHQ-BNC-1',
            'cheque_received_date' => '2026-12-01',
            'cheque_date' => '2026-12-05',
            'cheque_status' => 'pending',
            'allocations' => [['sales_invoice_id' => $invId, 'cash_amount' => 2260]],
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/v1/payments/{$p1}/bounce-cheque", [
            'reason' => 'Signature mismatch',
        ])->assertOk()
            ->assertJsonPath('data.status', 'bounced')
            ->assertJsonPath('data.cheque_status', 'bounced')
            ->assertJsonPath('data.cheque_bounce_reason', 'Signature mismatch');

        // 2) Clear another cheque and then bounce/reverse it
        $p2 = $this->postJson('/api/v1/payments/receipts', [
            'client_id' => $client->id,
            'bank_account_id' => $bankNpr->id,
            'payment_method' => 'cheque',
            'cheque_number' => 'CHQ-BNC-2',
            'cheque_received_date' => '2026-12-02',
            'cheque_date' => '2026-12-06',
            'cheque_status' => 'cleared',
            'cheque_cleared_date' => '2026-12-08',
            'allocations' => [['sales_invoice_id' => $invId, 'cash_amount' => 2260]],
        ])->assertStatus(201)->json('data.id');

        $this->assertSame('paid', SalesInvoice::findOrFail($invId)->payment_status);

        $this->postJson("/api/v1/payments/{$p2}/bounce-cheque", [
            'reason' => 'Insufficient funds',
            'bounce_date' => '2026-12-09',
        ])->assertOk()
            ->assertJsonPath('data.status', 'reversed')
            ->assertJsonPath('data.cheque_status', 'bounced');

        $invoice = SalesInvoice::findOrFail($invId);
        $this->assertSame('unpaid', $invoice->payment_status);
        $this->assertSame('0.0000', $invoice->paid_amount);
    }

    public function test_vendor_cheque_disbursement_pending_and_clear(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        Sanctum::actingAs($accountant);

        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $expAccount = Account::where('code', '5120')->firstOrFail();

        $vendor = Vendor::create([
            'code' => 'VN-CHQ-01',
            'name' => 'Vendor Cheque Supplier',
            'vendor_type' => 'local_vat',
            'is_vat_registered' => true,
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $billRes = $this->postJson('/api/v1/purchase-invoices', [
            'vendor_id' => $vendor->id,
            'vendor_invoice_number' => 'SUP-009',
            'bill_date' => '2026-11-28',
            'purchase_type' => 'local',
            'post_immediately' => true,
            'items' => [
                [
                    'description' => 'Software License',
                    'quantity' => 1,
                    'unit_price' => 4000,
                    'expense_account_id' => $expAccount->id,
                ],
            ],
        ])->assertStatus(201);
        $billId = $billRes->json('data.id');

        $payRes = $this->postJson('/api/v1/payments/disbursements', [
            'vendor_id' => $vendor->id,
            'bank_account_id' => $bankNpr->id,
            'payment_method' => 'cheque',
            'cheque_number' => 'CHQ-VND-55',
            'cheque_received_date' => '2026-12-01',
            'cheque_date' => '2026-12-05',
            'cheque_status' => 'pending',
            'allocations' => [['purchase_invoice_id' => $billId, 'cash_amount' => 4520]],
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'pending_clearance')
            ->assertJsonPath('data.cheque_status', 'pending');

        $paymentId = $payRes->json('data.id');
        $this->assertSame('unpaid', PurchaseInvoice::findOrFail($billId)->payment_status);

        $this->postJson("/api/v1/payments/{$paymentId}/clear-cheque", [
            'cleared_date' => '2026-12-07',
        ])->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.cheque_status', 'cleared')
            ->assertJsonPath('data.cheque_cleared_date', '2026-12-07');

        $this->assertSame('paid', PurchaseInvoice::findOrFail($billId)->payment_status);
    }
}

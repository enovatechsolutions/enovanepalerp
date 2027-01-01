<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\TaxRate;
use App\Models\TdsCategory;
use App\Models\TdsEntry;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class Phase6PaymentsAndTdsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_partial_receipt_with_client_tds_and_fx_gain_updates_payment_status(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $bankUsd = BankAccount::where('currency_code', 'USD')->firstOrFail();
        $tdsCat = TdsCategory::where('code', 'TDS-SVC-VAT-1.5')->firstOrFail();

        $domClient = Client::create([
            'code' => 'CL-DOM-P6',
            'name' => 'Everest Bank Ltd.',
            'client_type' => 'domestic_b2b',
            'pan_number' => '600001111',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        // Invoice: 100,000 + 13,000 VAT = 113,000
        $inv = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/sales-invoices', [
                'client_id' => $domClient->id,
                'invoice_date' => '2026-11-30',
                'supply_type' => 'domestic_taxable',
                'post_immediately' => true,
                'items' => [['description' => 'Core Banking API', 'quantity' => 1, 'unit_price' => 100000]],
            ])
            ->assertStatus(201);

        $invId = $inv->json('data.id');

        // Partial receipt: 50,000 cash + 1,500 TDS withheld = 51,500 settled -> partially_paid
        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/payments/receipts', [
                'client_id' => $domClient->id,
                'bank_account_id' => $bankNpr->id,
                'payment_date' => '2026-11-30',
                'allocations' => [
                    [
                        'sales_invoice_id' => $invId,
                        'cash_amount' => 50000,
                        'tds_amount' => 1500,
                        'tds_category_id' => $tdsCat->id,
                    ],
                ],
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('sales_invoices', [
            'id' => $invId,
            'status' => 'posted',
            'payment_status' => 'partially_paid',
        ]);

        // Remaining balance receipt: 61,500 -> paid
        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/payments/receipts', [
                'client_id' => $domClient->id,
                'bank_account_id' => $bankNpr->id,
                'payment_date' => '2026-11-30',
                'allocations' => [
                    ['sales_invoice_id' => $invId, 'cash_amount' => 61500, 'tds_amount' => 0],
                ],
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('sales_invoices', [
            'id' => $invId,
            'payment_status' => 'paid',
        ]);

        // Foreign USD invoice booked at 135.50 ($1,000 = NPR 135,500), settled at 137.00 (NPR 137,000) -> FX Gain 1,500
        $expClient = Client::create([
            'code' => 'CL-EXP-P6',
            'name' => 'Pacific SaaS Inc.',
            'client_type' => 'foreign_export',
            'country' => 'United States',
            'currency_code' => 'USD',
        ]);

        $usdInv = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/sales-invoices', [
                'client_id' => $expClient->id,
                'invoice_date' => '2026-11-30',
                'supply_type' => 'export_zero_rated',
                'currency_code' => 'USD',
                'exchange_rate' => 135.50,
                'post_immediately' => true,
                'items' => [['description' => 'Offshore Dev', 'quantity' => 1, 'unit_price' => 1000]],
            ])
            ->assertStatus(201);

        $rcpt = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/payments/receipts', [
                'client_id' => $expClient->id,
                'bank_account_id' => $bankUsd->id,
                'payment_date' => '2026-11-30',
                'currency_code' => 'USD',
                'exchange_rate' => 137.00,
                'allocations' => [
                    ['sales_invoice_id' => $usdInv->json('data.id'), 'cash_amount' => 1000],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.fx_gain_loss_npr', '1500.0000');

        $this->assertSame('137000.0000', $rcpt->json('data.journal_entry.total_debit_npr'));
    }

    public function test_a_payment_is_booked_in_the_currency_of_its_document_whatever_the_bank_uses(): void
    {
        $this->actingAs(User::where('email', 'accounts@example.test')->firstOrFail(), 'sanctum');
        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $bankUsd = BankAccount::where('currency_code', 'USD')->firstOrFail();
        $client = Client::create(['code' => 'CL-FX', 'name' => 'Harbour Ltd.', 'client_type' => 'foreign_export', 'country' => 'Australia', 'currency_code' => 'USD']);
        $vendor = Vendor::create(['code' => 'VN-FX', 'name' => 'Cloud Inc.', 'vendor_type' => 'non_resident', 'is_non_resident' => true, 'country' => 'Ireland', 'currency_code' => 'USD']);

        $invoices = [];
        $bills = [];
        foreach (['USD' => 140, 'NPR' => 1] as $currency => $rate) {
            $document = ['currency_code' => $currency, 'exchange_rate' => $rate, 'post_immediately' => true, 'items' => [['description' => 'Work', 'quantity' => 1, 'unit_price' => 1000]]];
            $invoices[$currency] = $this->postJson('/api/v1/sales-invoices', [...$document, 'client_id' => $client->id, 'invoice_date' => '2026-11-30', 'supply_type' => 'export_zero_rated'])->assertCreated()->json('data');
            $bills[$currency] = $this->postJson('/api/v1/purchase-invoices', [...$document, 'vendor_id' => $vendor->id, 'vendor_invoice_number' => "C-{$currency}", 'bill_date' => '2026-11-30', 'purchase_type' => 'expense'])->assertCreated()->json('data');
        }

        $receive = fn (string $document, array $data): TestResponse => $this->postJson('/api/v1/payments/receipts', [
            'client_id' => $client->id,
            'payment_date' => '2026-11-30',
            'allocations' => [['sales_invoice_id' => $invoices[$document]['id'], 'cash_amount' => 100]],
            ...$data,
        ]);
        $pay = fn (string $document, array $data): TestResponse => $this->postJson('/api/v1/payments/disbursements', [
            'vendor_id' => $vendor->id,
            'payment_date' => '2026-11-30',
            'allocations' => [['purchase_invoice_id' => $bills[$document]['id'], 'cash_amount' => 100]],
            ...$data,
        ]);

        // Counting dollars as rupees, or rupees as dollars, would book a gain or loss that never happened.
        $receive('USD', ['bank_account_id' => $bankNpr->id])->assertUnprocessable()
            ->assertExactJson(['message' => "Invoice {$invoices['USD']['invoice_number']} is in USD, so the payment must be entered in USD, not in NPR."]);
        $receive('NPR', ['bank_account_id' => $bankUsd->id, 'exchange_rate' => 137])->assertUnprocessable();
        $pay('USD', ['bank_account_id' => $bankNpr->id])->assertUnprocessable()
            ->assertExactJson(['message' => "Bill {$bills['USD']['bill_number']} is in USD, so the payment must be entered in USD, not in NPR."]);
        $pay('NPR', ['bank_account_id' => $bankUsd->id, 'exchange_rate' => 137])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);

        $receive('USD', ['bank_account_id' => $bankNpr->id, 'currency_code' => 'USD', 'exchange_rate' => 137])->assertCreated()
            ->assertJsonPath('data.base_net_cash_npr', '13700.0000')->assertJsonPath('data.fx_gain_loss_npr', '-300.0000');
        $receive('NPR', ['bank_account_id' => $bankUsd->id, 'currency_code' => 'NPR'])->assertCreated()
            ->assertJsonPath('data.base_net_cash_npr', '100.0000')->assertJsonPath('data.fx_gain_loss_npr', '0.0000');
        $pay('USD', ['bank_account_id' => $bankNpr->id, 'currency_code' => 'USD', 'exchange_rate' => 137])->assertCreated()
            ->assertJsonPath('data.base_net_cash_npr', '13700.0000')->assertJsonPath('data.fx_gain_loss_npr', '300.0000');
        $pay('NPR', ['bank_account_id' => $bankUsd->id, 'currency_code' => 'NPR'])->assertCreated()
            ->assertJsonPath('data.base_net_cash_npr', '100.0000')->assertJsonPath('data.fx_gain_loss_npr', '0.0000');
    }

    public function test_vendor_bill_tds_creates_payable_entry_and_ird_settlement_clears_liability(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $rentTds = TdsCategory::where('code', 'TDS-RENT-10')->firstOrFail();
        $rentAcc = Account::where('code', '5110')->firstOrFail();
        $tdsPayableAcc = Account::where('code', '2220')->firstOrFail();

        $landlord = Vendor::create([
            'code' => 'VN-RENT-1',
            'name' => 'Lalitpur Commercial Plaza',
            'vendor_type' => 'local_pan',
            'is_vat_registered' => false,
            'pan_number' => '301234567',
            'default_tds_category_id' => $rentTds->id,
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $exempt = TaxRate::where('code', 'VAT-EXEMPT')->firstOrFail();

        // Rent 50,000 -> 10% TDS = 5,000, net payable = 45,000
        $bill = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/purchase-invoices', [
                'vendor_id' => $landlord->id,
                'vendor_invoice_number' => 'RENT-2083-08',
                'bill_date' => '2026-11-30',
                'purchase_type' => 'expense',
                'tds_category_id' => $rentTds->id,
                'post_immediately' => true,
                'items' => [
                    [
                        'description' => 'Office Rent Mangsir 2083',
                        'quantity' => 1,
                        'unit_price' => 50000,
                        'tax_rate_id' => $exempt->id,
                        'expense_account_id' => $rentAcc->id,
                    ],
                ],
            ])
            ->assertStatus(201);

        $tdsEntry = TdsEntry::where('direction', 'payable')->firstOrFail();
        $this->assertSame('5000.0000', $tdsEntry->tds_amount_npr);

        // Pay landlord 45,000
        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/payments/disbursements', [
                'vendor_id' => $landlord->id,
                'bank_account_id' => $bankNpr->id,
                'payment_date' => '2026-11-30',
                'allocations' => [
                    ['purchase_invoice_id' => $bill->json('data.id'), 'cash_amount' => 45000],
                ],
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('purchase_invoices', [
            'id' => $bill->json('data.id'),
            'payment_status' => 'paid',
        ]);

        // Settle 5,000 TDS Payable to IRD
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/tds-entries/{$tdsEntry->id}/settle", [
                'bank_account_id' => $bankNpr->id,
                'settlement_date' => '2026-11-30',
                'voucher_no' => 'IRD-ETDS-2083-08-001',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'settled');

        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/general-ledger?account_id={$tdsPayableAcc->id}")
            ->assertOk()
            ->assertJsonPath('closing_balance_npr', '0.00');
    }
}

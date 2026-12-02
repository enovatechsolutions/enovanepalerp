<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\TdsCategory;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase5PurchaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_non_claimable_and_partial_vat_capitalize_non_claimable_portion_and_compute_tds_on_base(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();
        $tdsSvcVat = TdsCategory::where('code', 'TDS-SVC-VAT-1.5')->firstOrFail();
        $vehicleAcc = Account::where('code', '1510')->firstOrFail();
        $hospAcc = Account::where('code', '5140')->firstOrFail();
        $inputVatAcc = Account::where('code', '1200')->firstOrFail();

        $localVendor = Vendor::create([
            'code' => 'VN-LOC-1',
            'name' => 'Kathmandu Auto & Hospitality',
            'vendor_type' => 'local_vat',
            'is_vat_registered' => true,
            'pan_number' => '601222333',
            'vat_number' => '601222333',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        // 1. Non-claimable hospitality VAT: 10,000 + 1,300 = 11,300 -> all 11,300 goes to expense 5140, 0 to Input VAT 1200
        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/purchase-invoices', [
                'vendor_id' => $localVendor->id,
                'vendor_invoice_number' => 'SUP-001',
                'bill_date' => '2026-11-30',
                'purchase_type' => 'expense',
                'post_immediately' => true,
                'items' => [
                    [
                        'description' => 'Team dinner hospitality',
                        'quantity' => 1,
                        'unit_price' => 10000,
                        'vat_claimability' => 'none',
                        'expense_account_id' => $hospAcc->id,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.claimable_vat_amount', '0.0000')
            ->assertJsonPath('data.non_claimable_vat_amount', '1300.0000');

        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/general-ledger?account_id={$hospAcc->id}")
            ->assertOk()
            ->assertJsonPath('closing_balance_npr', '11300.00');

        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/general-ledger?account_id={$inputVatAcc->id}")
            ->assertOk()
            ->assertJsonPath('closing_balance_npr', '0.00');

        // 2. Partial (40%) vehicle VAT + 1.5% TDS on taxable base (100,000 -> TDS 1,500)
        $billRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/purchase-invoices', [
                'vendor_id' => $localVendor->id,
                'vendor_invoice_number' => 'SUP-002',
                'bill_date' => '2026-11-30',
                'purchase_type' => 'local',
                'tds_category_id' => $tdsSvcVat->id,
                'post_immediately' => true,
                'items' => [
                    [
                        'description' => 'Office Passenger Vehicle',
                        'quantity' => 1,
                        'unit_price' => 100000,
                        'vat_claimability' => 'partial',
                        'claimable_ratio' => 0.4,
                        'expense_account_id' => $vehicleAcc->id,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.claimable_vat_amount', '5200.0000')
            ->assertJsonPath('data.non_claimable_vat_amount', '7800.0000')
            ->assertJsonPath('data.tds_amount', '1500.0000')
            ->assertJsonPath('data.net_payable_amount', '111500.0000');

        $this->assertSame('113000.0000', $billRes->json('data.journal_entry.total_debit_npr'));

        // Asset 1510 capitalized with 100,000 + 7,800 = 107,800
        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/general-ledger?account_id={$vehicleAcc->id}")
            ->assertOk()
            ->assertJsonPath('closing_balance_npr', '107800.00');

        // Debit note reduces bill & claimable VAT proportionally
        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/debit-notes', [
                'purchase_invoice_id' => $billRes->json('data.id'),
                'note_date' => '2026-11-30',
                'reason' => 'Supplier rebate',
                'items' => [
                    [
                        'description' => 'Rebate',
                        'quantity' => 1,
                        'unit_price' => 10000,
                        'vat_claimability' => 'partial',
                        'claimable_ratio' => 0.4,
                        'expense_account_id' => $vehicleAcc->id,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.claimable_vat_amount', '520.0000')
            ->assertJsonPath('data.grand_total', '11300.0000');
    }

    public function test_non_resident_cloud_bill_records_reverse_charge_vat_and_foreign_tds(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();
        $foreignTds = TdsCategory::where('code', 'TDS-FOREIGN-SAAS-15')->firstOrFail();
        $cloudAcc = Account::where('code', '5010')->firstOrFail();

        $aws = Vendor::create([
            'code' => 'VN-AWS-1',
            'name' => 'Amazon Web Services Inc.',
            'vendor_type' => 'non_resident',
            'is_vat_registered' => false,
            'is_non_resident' => true,
            'default_tds_category_id' => $foreignTds->id,
            'country' => 'United States',
            'currency_code' => 'USD',
        ]);

        $res = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/purchase-invoices', [
                'vendor_id' => $aws->id,
                'vendor_invoice_number' => 'AWS-2026-11',
                'bill_date' => '2026-11-30',
                'purchase_type' => 'reverse_charge_service',
                'is_reverse_charge' => true,
                'currency_code' => 'USD',
                'exchange_rate' => 135.50,
                'post_immediately' => true,
                'items' => [
                    [
                        'description' => 'AWS EC2 & RDS November',
                        'quantity' => 1,
                        'unit_price' => 1000,
                        'vat_claimability' => 'full',
                        'expense_account_id' => $cloudAcc->id,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.is_reverse_charge', true)
            ->assertJsonPath('data.base_taxable_amount', '135500.0000')
            ->assertJsonPath('data.base_reverse_charge_vat_amount', '17615.0000')
            ->assertJsonPath('data.base_tds_amount', '20325.0000')
            ->assertJsonPath('data.base_net_payable_amount', '115175.0000');

        $this->assertSame('153115.0000', $res->json('data.journal_entry.total_debit_npr'));
    }
}

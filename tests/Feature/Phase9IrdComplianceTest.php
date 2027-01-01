<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase9IrdComplianceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_vat_settlement_annex13_advance_tax_cash_warning_and_dashboard_alerts(): void
    {
        // Dashboard alerts report the BS period containing today, so pin today inside 2083-08.
        $this->travelTo('2026-12-02 10:00:00');
        Storage::fake('local');
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $pettyCash = BankAccount::where('currency_code', 'NPR')->where('is_cash', true)->firstOrFail();
        $fy = FiscalYear::where('code', '2083/84')->firstOrFail();

        $client = Client::create([
            'code' => 'CL-IRD-01',
            'name' => 'Nepal Telecom Ltd',
            'client_type' => 'domestic_b2b',
            'pan_number' => '600123456',
            'vat_number' => '600123456',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $vendor = Vendor::create([
            'code' => 'VN-IRD-01',
            'name' => 'WorldLink ISP',
            'vendor_type' => 'local_vat',
            'is_vat_registered' => true,
            'pan_number' => '300123456',
            'vat_number' => '300123456',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        // Sale 100,000 + 13,000 VAT = 113,000 in 2083-08
        $inv = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $client->id,
            'invoice_date' => '2026-12-01',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Cloud Architecture', 'quantity' => 1, 'unit_price' => 100000]],
        ])->assertStatus(201);

        // Printable Tax Invoice endpoint
        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/sales-invoices/{$inv->json('data.id')}")
            ->assertOk()
            ->assertJsonPath('data.invoice.invoice_number', $inv->json('data.invoice_number'))
            ->assertJsonPath('data.company.legal_name', 'Enova Tech Solution Pvt. Ltd.');

        // Purchase 40,000 + 5,200 VAT = 45,200 in 2083-08
        $bill = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/purchase-invoices', [
            'vendor_id' => $vendor->id,
            'vendor_invoice_number' => 'WL-0091',
            'bill_date' => '2026-12-01',
            'purchase_type' => 'local',
            'post_immediately' => true,
            'items' => [['description' => 'Dedicated Fiber', 'quantity' => 1, 'unit_price' => 40000]],
        ])->assertStatus(201);

        // Cash payment > 25,000 triggers IRD Sec 21 warning
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/payments/disbursements', [
            'vendor_id' => $vendor->id,
            'bank_account_id' => $pettyCash->id,
            'payment_date' => '2026-12-01',
            'payment_method' => 'cash',
            'allocations' => [['purchase_invoice_id' => $bill->json('data.id'), 'cash_amount' => 30000]],
        ])->assertStatus(201)
            ->assertJsonPath('compliance_warning', 'IRD Sec 21 Warning: Single cash payments above NPR 25,000 may be disallowed for income tax deduction. Prefer Bank Transfer, Cheque, or ConnectIPS.');

        // Dashboard alerts detect negative petty cash bank balance & pending VAT
        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.compliance_alerts.vat_period', '2083-08')
            ->assertJsonPath('data.compliance_alerts.vat_payable_npr', '7800.00')
            ->assertJsonPath('data.compliance_alerts.negative_bank_accounts.0.balance_npr', '-30000.00');

        // Finalize & Settle VAT Return (Dr 2200 13,000 / Cr 1200 5,200 / Cr Bank 7,800)
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/vat-reports/finalize', [
            'vat_period' => '2083-08',
            'ird_submission_no' => 'IRD-VAT-2083-088',
        ])->assertStatus(201);

        $settled = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/vat-reports/settle', [
            'vat_period' => '2083-08',
            'payment_date' => '2026-12-02',
            'bank_account_id' => $bankNpr->id,
            'ird_submission_no' => 'IRD-VAT-2083-088',
            'payment_voucher_no' => 'RBB-VAT-9921',
        ])->assertOk();

        $this->assertEquals('settled', $settled->json('data.settlement_status'));
        $this->actingAs($accountant, 'sanctum')->patchJson('/api/v1/vat-reports/reference', [
            'vat_period' => '2083-08',
            'ird_submission_no' => 'IRD-VAT-2083-088-REV',
            'payment_voucher_no' => 'RBB-VAT-9921-A',
        ])->assertOk()
            ->assertJsonPath('data.ird_submission_no', 'IRD-VAT-2083-088-REV')
            ->assertJsonPath('data.payment_voucher_no', 'RBB-VAT-9921-A');
        $jeId = $settled->json('data.settlement_journal_entry_id');
        $je = JournalEntry::with('lines')->findOrFail($jeId);
        $this->assertEquals('13000.0000', $je->total_debit_npr);
        $this->assertEquals('13000.0000', $je->total_credit_npr);

        // Attach receipt to VAT return
        $this->actingAs($accountant, 'sanctum')->post('/api/v1/attachments', [
            'type' => 'vat_return',
            'id' => $settled->json('data.id'),
            'file' => UploadedFile::fake()->create('vat_voucher.pdf', 100, 'application/pdf'),
        ])->assertStatus(201);

        // Verify Annex 13 flags customer >= 100,000 (113,000) and vendor < 100,000 (45,200)
        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/reports/annex-13?fiscal_year_id={$fy->id}&threshold=100000")
            ->assertOk()
            ->assertJsonPath('data.customers.0.exceeds_threshold', true)
            ->assertJsonPath('data.suppliers.0.exceeds_threshold', false);

        // Verify Sec 94 Advance Tax (1,000,000 profit @ 25% -> 40% = 100,000, 70% = 175,000, 100% = 250,000)
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/advance-tax-installments/estimate', [
            'fiscal_year_id' => $fy->id,
            'estimated_annual_profit_npr' => 1000000,
            'tax_rate_percent' => 25,
        ])->assertOk()
            ->assertJsonPath('data.0.cumulative_target_amount_npr', '100000.0000')
            ->assertJsonPath('data.1.cumulative_target_amount_npr', '175000.0000')
            ->assertJsonPath('data.2.cumulative_target_amount_npr', '250000.0000');

        $adv = $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/advance-tax-installments?fiscal_year_id={$fy->id}")
            ->assertOk();

        $inst1Id = $adv->json('data.installments.0.id');
        $this->actingAs($accountant, 'sanctum')->postJson("/api/v1/advance-tax-installments/{$inst1Id}/pay", [
            'bank_account_id' => $bankNpr->id,
            'payment_date' => '2026-12-02',
            'amount_npr' => 100000,
            'voucher_no' => 'IRD-ADV-01',
        ])->assertOk()->assertJsonPath('data.status', 'paid');

        $this->assertTrue(Account::where('code', '1250')->exists());
    }

    public function test_vat_settlement_clears_reverse_charge_vat_from_its_own_liability_account(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();

        // Output VAT 13,000 (2200); self-assessed VAT 8,807.50 (2210), fully claimable (1200)
        $this->postDomesticSale($accountant, '2026-12-01');
        $this->postReverseChargeBill($accountant, '2026-12-01');

        $this->assertEquals([
            '2200' => ['debit' => '13000.0000', 'credit' => '0.0000'],
            '2210' => ['debit' => '8807.5000', 'credit' => '0.0000'],
            '1200' => ['debit' => '0.0000', 'credit' => '8807.5000'],
            '1020' => ['debit' => '0.0000', 'credit' => '13000.0000'],
        ], $this->settleVatPeriod($accountant, $bankNpr->id));
    }

    public function test_vat_settlement_balances_when_credit_notes_exceed_sales_in_a_reverse_charge_period(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        // Sale in 2083-07, partly credited in 2083-08, so 2083-08 output VAT is -1,300
        $invoiceId = $this->postDomesticSale($accountant, '2026-11-01');
        $this->postSalesCreditNote($accountant, $invoiceId, '2026-12-01');
        $this->postReverseChargeBill($accountant, '2026-12-01');

        $this->assertEquals([
            '2200' => ['debit' => '0.0000', 'credit' => '1300.0000'],
            '2210' => ['debit' => '8807.5000', 'credit' => '0.0000'],
            '1200' => ['debit' => '0.0000', 'credit' => '7507.5000'],
        ], $this->settleVatPeriod($accountant));
    }

    public function test_debit_note_on_reverse_charge_bill_reduces_self_assessed_vat_in_return_and_settlement(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        // Self-assessed VAT 8,807.50 less 3,523 = 5,284.50, fully claimable, so nothing is payable
        $billId = $this->postReverseChargeBill($accountant, '2026-12-01');
        $this->postReverseChargeDebitNote($accountant, $billId, '2026-12-01');

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/vat-reports/schedule-7-10?vat_period=2083-08')
            ->assertOk()
            ->assertJsonPath('data.schedule_7.reverse_charge_output_vat_npr', '5284.50')
            ->assertJsonPath('data.schedule_7.claimable_input_vat_npr', '5284.50')
            ->assertJsonPath('data.schedule_7.net_vat_payable_npr', '0.00');

        $this->assertEquals([
            '2210' => ['debit' => '5284.5000', 'credit' => '0.0000'],
            '1200' => ['debit' => '0.0000', 'credit' => '5284.5000'],
        ], $this->settleVatPeriod($accountant));
    }

    public function test_reverse_charge_debit_note_in_a_later_period_settles_alongside_domestic_sales(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();

        $billId = $this->postReverseChargeBill($accountant, '2026-11-01');
        $this->postReverseChargeDebitNote($accountant, $billId, '2026-12-01');
        $this->postDomesticSale($accountant, '2026-12-01');

        $this->assertEquals([
            '2200' => ['debit' => '13000.0000', 'credit' => '0.0000'],
            '2210' => ['debit' => '0.0000', 'credit' => '3523.0000'],
            '1200' => ['debit' => '3523.0000', 'credit' => '0.0000'],
            '1020' => ['debit' => '0.0000', 'credit' => '13000.0000'],
        ], $this->settleVatPeriod($accountant, $bankNpr->id));
    }

    public function test_period_with_only_a_reverse_charge_debit_note_posts_a_settlement_entry(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        $billId = $this->postReverseChargeBill($accountant, '2026-11-01');
        $this->postReverseChargeDebitNote($accountant, $billId, '2026-12-01');

        $this->assertEquals([
            '2210' => ['debit' => '0.0000', 'credit' => '3523.0000'],
            '1200' => ['debit' => '3523.0000', 'credit' => '0.0000'],
        ], $this->settleVatPeriod($accountant));
    }

    public function test_period_with_only_a_sales_credit_note_moves_its_vat_credit_to_input_vat_receivable(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        $invoiceId = $this->postDomesticSale($accountant, '2026-11-01');
        $this->postSalesCreditNote($accountant, $invoiceId, '2026-12-01');

        $this->assertEquals([
            '2200' => ['debit' => '0.0000', 'credit' => '1300.0000'],
            '1200' => ['debit' => '1300.0000', 'credit' => '0.0000'],
        ], $this->settleVatPeriod($accountant));
    }

    public function test_attachment_endpoints_enforce_module_permissions(): void
    {
        Storage::fake('local');
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        $client = Client::create([
            'code' => 'CL-ATT-01',
            'name' => 'Attachment Test Client',
            'client_type' => 'domestic_b2b',
            'pan_number' => '600999888',
            'vat_number' => '600999888',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        // Sales invoice created by accountant
        $inv = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $client->id,
            'invoice_date' => '2026-12-01',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 10000]],
        ])->assertStatus(201);

        // Finalize a VAT return + attach VAT receipt as accountant
        $vat = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/vat-reports/finalize', [
            'vat_period' => '2083-08',
            'ird_submission_no' => 'IRD-ATT-01',
        ])->assertStatus(201);

        $vatAtt = $this->actingAs($accountant, 'sanctum')->post('/api/v1/attachments', [
            'type' => 'vat_return',
            'id' => $vat->json('data.id'),
            'file' => UploadedFile::fake()->create('vat_filing.pdf', 50, 'application/pdf'),
        ])->assertStatus(201);

        // Create a user who ONLY has sales.view + sales.create permissions
        $salesRole = Role::create(['slug' => 'sales_only_test', 'name' => 'Sales Only Test']);
        $salesPermIds = Permission::whereIn('slug', ['sales.view', 'sales.create'])->pluck('id');
        $salesRole->permissions()->sync($salesPermIds);

        $salesUser = User::factory()->create(['is_active' => true]);
        $salesUser->roles()->sync([$salesRole->id]);

        // Sales user CAN upload & download sales_invoice attachment
        $salesAtt = $this->actingAs($salesUser, 'sanctum')->post('/api/v1/attachments', [
            'type' => 'sales_invoice',
            'id' => $inv->json('data.id'),
            'file' => UploadedFile::fake()->create('signed_invoice.pdf', 40, 'application/pdf'),
        ])->assertStatus(201);

        $this->actingAs($salesUser, 'sanctum')
            ->get('/api/v1/attachments/'.$salesAtt->json('data.id').'/download')
            ->assertOk();

        // Sales user CANNOT list, upload, or download vat_return attachments (requires vat_reports.view / vat_reports.finalize)
        $this->actingAs($salesUser, 'sanctum')
            ->getJson('/api/v1/attachments?type=vat_return&id='.$vat->json('data.id'))
            ->assertStatus(403);

        $this->actingAs($salesUser, 'sanctum')->postJson('/api/v1/attachments', [
            'type' => 'vat_return',
            'id' => $vat->json('data.id'),
            'file' => UploadedFile::fake()->create('unauthorized.pdf', 40, 'application/pdf'),
        ])->assertStatus(403);

        $this->actingAs($salesUser, 'sanctum')
            ->getJson('/api/v1/attachments/'.$vatAtt->json('data.id').'/download')
            ->assertStatus(403);

        // Sales user CANNOT delete a vat_return attachment (see AttachmentDeletionTest for ownership and draft rules)
        $this->actingAs($salesUser, 'sanctum')
            ->deleteJson('/api/v1/attachments/'.$vatAtt->json('data.id'))
            ->assertStatus(403);
    }

    private function postDomesticSale(User $user, string $date): int
    {
        $client = Client::create([
            'code' => 'CL-VAT-01',
            'name' => 'Nepal Telecom Ltd',
            'client_type' => 'domestic_b2b',
            'pan_number' => '600123456',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $client->id,
            'invoice_date' => $date,
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Cloud Architecture', 'quantity' => 1, 'unit_price' => 100000]],
        ])->assertStatus(201)->json('data.id');
    }

    /** USD 500 @ 135.50 = NPR 67,750; self-assessed VAT 13% = NPR 8,807.50. */
    private function postReverseChargeBill(User $user, string $date): int
    {
        $vendor = Vendor::create([
            'code' => 'VN-VAT-AWS',
            'name' => 'Amazon Web Services',
            'vendor_type' => 'non_resident',
            'is_non_resident' => true,
            'country' => 'United States',
            'currency_code' => 'USD',
        ]);

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/purchase-invoices', [
            'vendor_id' => $vendor->id,
            'vendor_invoice_number' => 'AWS-VAT-1',
            'bill_date' => $date,
            'purchase_type' => 'reverse_charge_service',
            'is_reverse_charge' => true,
            'currency_code' => 'USD',
            'exchange_rate' => 135.50,
            'post_immediately' => true,
            'items' => [['description' => 'AWS Hosting', 'quantity' => 1, 'unit_price' => 500, 'vat_claimability' => 'full']],
        ])->assertStatus(201)->json('data.id');
    }

    /** USD 200 @ 135.50 = NPR 27,100; self-assessed VAT 13% = NPR 3,523. */
    private function postReverseChargeDebitNote(User $user, int $billId, string $date): void
    {
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/debit-notes', [
            'purchase_invoice_id' => $billId,
            'note_date' => $date,
            'reason' => 'Service credit',
            'items' => [['description' => 'AWS Hosting', 'quantity' => 1, 'unit_price' => 200, 'vat_claimability' => 'full']],
        ])->assertStatus(201);
    }

    /** NPR 10,000 + 13% VAT = NPR 1,300 output VAT reduction. */
    private function postSalesCreditNote(User $user, int $invoiceId, string $date): void
    {
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/credit-notes', [
            'sales_invoice_id' => $invoiceId,
            'note_date' => $date,
            'reason' => 'Scope reduction',
            'items' => [['description' => 'Cloud Architecture', 'quantity' => 1, 'unit_price' => 10000]],
        ])->assertStatus(201);
    }

    /**
     * Settle 2083-08 and return the settlement journal lines keyed by account code.
     *
     * @return array<string, array{debit: string, credit: string}>
     */
    private function settleVatPeriod(User $user, ?int $bankAccountId = null): array
    {
        $journalEntryId = $this->actingAs($user, 'sanctum')->postJson('/api/v1/vat-reports/settle', [
            'vat_period' => '2083-08',
            'payment_date' => '2026-12-02',
            'bank_account_id' => $bankAccountId,
        ])->assertOk()->json('data.settlement_journal_entry_id');

        $this->assertNotNull($journalEntryId, 'Settlement posted no journal entry.');

        return JournalEntry::with('lines.account')->findOrFail($journalEntryId)->lines
            ->mapWithKeys(fn ($line): array => [
                $line->account->code => ['debit' => $line->debit_npr, 'credit' => $line->credit_npr],
            ])->all();
    }
}

<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\ExpenseClaim;
use App\Models\FiscalPeriod;
use App\Models\TaxRate;
use App\Models\TdsCategory;
use App\Models\TdsEntry;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExpenseReimbursementAndDirectorPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_employee_reimbursement_enforces_vat_invoice_rules_vendor_tds_and_schedule_8_sync(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $vat13 = TaxRate::where('code', 'VAT-13')->firstOrFail();
        $tdsSvcVat = TdsCategory::where('code', 'TDS-SVC-VAT-1.5')->firstOrFail();
        $expAcc = Account::where('code', '5120')->firstOrFail();
        $bank = BankAccount::where('is_cash', false)->where('currency_code', 'NPR')->firstOrFail();

        $employee = Employee::create([
            'employee_code' => 'EMP-001',
            'full_name' => 'Sita Sharma',
            'pan_number' => '102030405',
            'is_pan_registered' => true,
        ]);

        $vendor = Vendor::create([
            'code' => 'VN-REIMB-1',
            'name' => 'Himalayan Cloud Services Pvt. Ltd.',
            'vendor_type' => 'local_vat',
            'is_vat_registered' => true,
            'pan_number' => '601222333',
            'vat_number' => '601222333',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $res = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/expense-claims', [
                'claim_type' => 'employee_reimbursement',
                'employee_id' => $employee->id,
                'claim_date' => '2026-08-10', // Shrawan 2083 (2083-04)
                'title' => 'Cloud & Office Supplies Out-of-Pocket',
                'approve_immediately' => true,
                'items' => [
                    [
                        // Full Tax Invoice in Company PAN + 1.5% Vendor TDS:
                        // Subtotal 10,000 + 1,300 VAT = 11,300; TDS 150 -> Net reimbursable 11,150
                        'expense_date' => '2026-08-09',
                        'expense_account_id' => $expAcc->id,
                        'vendor_id' => $vendor->id,
                        'vendor_name' => $vendor->name,
                        'vendor_pan' => $vendor->pan_number,
                        'vendor_invoice_no' => 'TI-2083-099',
                        'invoice_type' => 'full_tax_invoice',
                        'buyer_pan_matches_company' => true,
                        'payment_method_by_claimant' => 'bank_transfer',
                        'description' => 'Emergency Cloud Hosting Renewal',
                        'subtotal_npr' => 10000,
                        'tax_rate_id' => $vat13->id,
                        'vat_claimability' => 'full',
                        'tds_category_id' => $tdsSvcVat->id,
                    ],
                    [
                        // Abbreviated Tax Invoice: 5,000 + 650 VAT = 5,650 -> Input VAT disallowed & capitalized!
                        'expense_date' => '2026-08-10',
                        'expense_account_id' => $expAcc->id,
                        'vendor_name' => 'Kathmandu Stationery Mart',
                        'vendor_pan' => '609888777',
                        'vendor_invoice_no' => 'ABBR-441',
                        'invoice_type' => 'abbreviated_tax_invoice',
                        'payment_method_by_claimant' => 'card_wallet',
                        'description' => 'Printer Toner & Paper',
                        'subtotal_npr' => 5000,
                        'tax_rate_id' => $vat13->id,
                    ],
                ],
            ]);

        $res->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.claimable_vat_amount_npr', '1300.0000')
            ->assertJsonPath('data.non_claimable_vat_amount_npr', '650.0000')
            ->assertJsonPath('data.tds_amount_npr', '150.0000')
            ->assertJsonPath('data.net_reimbursable_npr', '16800.0000');

        $claimId = (int) $res->json('data.id');

        // Vendor TDS entry must belong to the actual vendor (601222333), NOT the employee
        $tds = TdsEntry::where('source_type', ExpenseClaim::class)
            ->where('source_id', $claimId)
            ->firstOrFail();
        $this->assertSame('150.0000', $tds->tds_amount_npr);
        $this->assertSame('601222333', $tds->party->pan_number);

        // Schedule 8 Purchase Register & Schedule 10 must include the Full Tax Invoice line
        $schedule8 = $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/vat-reports/schedule-8?vat_period=2083-04')
            ->assertOk();
        $this->assertSame('1300.00', $schedule8->json('data.totals.claimable_input_vat_npr'));

        // Settle reimbursement via NPR Bank Account
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/expense-claims/{$claimId}/settle", [
                'bank_account_id' => $bank->id,
                'settlement_date' => '2026-08-12',
                'payment_method' => 'bank_transfer',
                'reference_no' => 'TXN-REIMB-881',
                'amount_npr' => 16800,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('compliance_warning', null);

        $this->assertSame('settled', ExpenseClaim::findOrFail($claimId)->status);
    }

    public function test_pvt_ltd_blocks_personal_expenses_and_flags_sec21_cash_and_pan_violations_on_director_payment(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $vat13 = TaxRate::where('code', 'VAT-13')->firstOrFail();
        $expAcc = Account::where('code', '5110')->firstOrFail();
        $cashBox = BankAccount::where('is_cash', true)->firstOrFail();

        // 1. Personal / domestic expense MUST be blocked for Pvt. Ltd. (Companies Act Sec 101 & ITA Sec 21(1)(a))
        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/expense-claims', [
                'claim_type' => 'director_personal_payment',
                'claimant_name' => 'Ramesh Adhikari',
                'claim_date' => '2026-08-10',
                'title' => 'Personal Expense Test',
                'items' => [
                    [
                        'expense_account_id' => $expAcc->id,
                        'vendor_name' => 'Home Groceries',
                        'invoice_type' => 'pan_bill',
                        'payment_method_by_claimant' => 'cash',
                        'is_personal_expense' => true,
                        'description' => 'Personal household item',
                        'subtotal_npr' => 4500,
                    ],
                ],
            ])
            ->assertStatus(422);

        // 2. Director personal payment with > 25,000 cash, missing vendor PAN > 2,000, and buyer PAN mismatch
        $dirRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/expense-claims', [
                'claim_type' => 'director_personal_payment',
                'claimant_name' => 'Ramesh Adhikari',
                'claimant_pan' => '111222333',
                'claim_date' => '2026-08-11',
                'title' => 'Urgent Office Repair Paid Personally by Director',
                'director_fund_source' => 'personal_cash',
                'approve_immediately' => true,
                'items' => [
                    [
                        // > 25,000 cash + missing vendor PAN -> flagged non-deductible add-back
                        'expense_account_id' => $expAcc->id,
                        'vendor_name' => 'Unregistered Contractor',
                        'invoice_type' => 'no_bill',
                        'payment_method_by_claimant' => 'cash',
                        'description' => 'Partition & Cabling Work',
                        'subtotal_npr' => 30000,
                    ],
                    [
                        // Full tax invoice NOT in Company PAN -> Input VAT disallowed (capitalized into expense)
                        'expense_account_id' => $expAcc->id,
                        'vendor_name' => 'Hardware Plaza',
                        'vendor_pan' => '605444333',
                        'vendor_invoice_no' => 'INV-909',
                        'invoice_type' => 'full_tax_invoice',
                        'buyer_pan_matches_company' => false,
                        'payment_method_by_claimant' => 'bank_transfer',
                        'description' => 'Router & Switch',
                        'subtotal_npr' => 10000,
                        'tax_rate_id' => $vat13->id,
                    ],
                ],
            ]);

        $dirRes->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.has_ird_warnings', true)
            ->assertJsonPath('data.claimable_vat_amount_npr', '0.0000')
            ->assertJsonPath('data.non_claimable_vat_amount_npr', '1300.0000')
            ->assertJsonPath('data.ird_compliance_summary.non_deductible_add_back_npr', '30000.00');

        $claimId = (int) $dirRes->json('data.id');

        // Cash settlement > 25,000 for Due to Director should return an IRD Sec 21(2) warning
        $settleRes = $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/expense-claims/{$claimId}/settle", [
                'bank_account_id' => $cashBox->id,
                'settlement_date' => '2026-08-12',
                'payment_method' => 'cash',
                'amount_npr' => 41300,
            ]);

        $settleRes->assertCreated();
        $this->assertNotNull($settleRes->json('compliance_warning'));
    }

    public function test_non_vat_director_claim_can_post_in_vat_locked_period_while_vat_claim_is_blocked(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $hostingAccount = Account::where('code', '5010')->firstOrFail();
        $vat13 = TaxRate::where('code', 'VAT-13')->firstOrFail();

        FiscalPeriod::where('period_code', '2083-05')->update(['is_vat_locked' => true]);

        // Non-VAT claim in VAT-locked (but open) period 2083-05 must succeed
        $nonVatRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/expense-claims', [
                'claim_type' => 'director_personal_payment',
                'claimant_name' => 'Maya Rai',
                'claim_date' => '2026-08-25',
                'title' => 'Personal Webhosting Without VAT',
                'director_fund_source' => 'personal_bank_transfer',
                'approve_immediately' => true,
                'items' => [
                    [
                        'expense_date' => '2026-08-25',
                        'expense_account_id' => $hostingAccount->id,
                        'vendor_name' => 'Hosting Provider',
                        'invoice_type' => 'no_bill',
                        'payment_method_by_claimant' => 'bank_transfer',
                        'description' => 'Webhosting Purchase',
                        'subtotal_npr' => 6680,
                        'vat_claimability' => 'none',
                    ],
                ],
            ]);

        $nonVatRes->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.net_reimbursable_npr', '6680.0000');

        // VAT-bearing claim in VAT-locked period 2083-05 must still be rejected
        $vatRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/expense-claims', [
                'claim_type' => 'director_personal_payment',
                'claimant_name' => 'Maya Rai',
                'claim_date' => '2026-08-25',
                'title' => 'VAT Bill in Locked VAT Period',
                'director_fund_source' => 'personal_bank_transfer',
                'approve_immediately' => true,
                'items' => [
                    [
                        'expense_date' => '2026-08-25',
                        'expense_account_id' => $hostingAccount->id,
                        'vendor_name' => 'VAT Hosting Provider',
                        'vendor_pan' => '600999888',
                        'vendor_invoice_no' => 'INV-99',
                        'invoice_type' => 'full_tax_invoice',
                        'payment_method_by_claimant' => 'bank_transfer',
                        'description' => 'VAT Webhosting Purchase',
                        'subtotal_npr' => 6680,
                        'tax_rate_id' => $vat13->id,
                        'vat_claimability' => 'full',
                    ],
                ],
            ]);

        $vatRes->assertStatus(422);
    }

    public function test_a_partial_vat_claim_claims_its_share_and_adds_the_rest_to_the_expense(): void
    {
        $claim = $this->postTaxInvoiceClaim(['vat_claimability' => 'partial', 'claimable_ratio' => 0.4])
            ->assertCreated()
            ->assertJsonPath('data.claimable_vat_amount_npr', '520.0000')
            ->assertJsonPath('data.non_claimable_vat_amount_npr', '780.0000');

        $debits = ExpenseClaim::findOrFail($claim->json('data.id'))->journalEntry->lines
            ->where('debit_npr', '>', 0)
            ->mapWithKeys(fn ($line) => [$line->account->code => $line->debit_npr])
            ->all();

        $this->assertEquals(['5110' => '10780.0000', '1200' => '520.0000'], $debits);
    }

    /**
     * @return array<string, array{array<string, int|float>}>
     */
    public static function partialClaimsWithoutAShare(): array
    {
        return [
            'share not entered' => [[]],
            'all of the VAT' => [['claimable_ratio' => 1]],
            'nothing of the VAT' => [['claimable_ratio' => 0]],
            'more than all of the VAT' => [['claimable_ratio' => 1.5]],
            'less than nothing of the VAT' => [['claimable_ratio' => -0.05]],
        ];
    }

    /**
     * @param  array<string, int|float>  $share
     */
    #[DataProvider('partialClaimsWithoutAShare')]
    public function test_a_partial_vat_claim_is_refused_without_a_share_between_nothing_and_all(array $share): void
    {
        $response = $this->postTaxInvoiceClaim(['vat_claimability' => 'partial', ...$share])->assertUnprocessable();

        $this->assertStringContainsString('share of the VAT', $response->json('message'));
        $this->assertSame(0, ExpenseClaim::count());
    }

    /**
     * An approved claim for a full tax invoice of 10,000 + 1,300 VAT.
     *
     * @param  array<string, mixed>  $vatClaim
     */
    private function postTaxInvoiceClaim(array $vatClaim): TestResponse
    {
        return $this->actingAs(User::where('email', 'accounts@example.test')->firstOrFail(), 'sanctum')
            ->postJson('/api/v1/expense-claims', [
                'claim_type' => 'director_personal_payment',
                'claimant_name' => 'Maya Rai',
                'claim_date' => '2026-08-25',
                'title' => 'Car Service',
                'director_fund_source' => 'personal_bank_transfer',
                'approve_immediately' => true,
                'items' => [[
                    'expense_account_id' => Account::where('code', '5110')->firstOrFail()->id,
                    'vendor_name' => 'Auto Works',
                    'vendor_pan' => '600999888',
                    'vendor_invoice_no' => 'INV-12',
                    'invoice_type' => 'full_tax_invoice',
                    'payment_method_by_claimant' => 'bank_transfer',
                    'description' => 'Car service',
                    'subtotal_npr' => 10000,
                    'tax_rate_id' => TaxRate::where('code', 'VAT-13')->firstOrFail()->id,
                    ...$vatClaim,
                ]],
            ]);
    }
}

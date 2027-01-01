<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\FiscalPeriod;
use App\Models\TdsCategory;
use App\Models\User;
use App\Models\Vendor;
use App\Services\FinancialReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase7ReportsAndComplianceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_end_to_end_nepal_vat_schedules_financial_statements_and_attachments(): void
    {
        Storage::fake('local');
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        $bankNpr = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->firstOrFail();
        $equityAcc = Account::where('code', '3010')->firstOrFail();
        $cloudAcc = Account::where('code', '5010')->firstOrFail();
        $swExpenseAcc = Account::where('code', '5120')->firstOrFail();
        $hospAcc = Account::where('code', '5140')->firstOrFail();
        $foreignTds = TdsCategory::where('code', 'TDS-FOREIGN-SAAS-15')->firstOrFail();

        // 1. Capital Injection: NPR 500,000
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-11-30',
            'description' => 'Capital investment',
            'post_immediately' => true,
            'lines' => [
                ['account_id' => $bankNpr->coa_account_id, 'debit_npr' => 500000, 'credit_npr' => 0],
                ['account_id' => $equityAcc->id, 'debit_npr' => 0, 'credit_npr' => 500000],
            ],
        ])->assertStatus(201);

        // 2. Domestic 13% VAT Sale (100,000 + 13,000 VAT) + Credit Note (10,000 + 1,300 VAT)
        $domClient = Client::create([
            'code' => 'CL-P7-DOM',
            'name' => 'Himalayan Bank Ltd.',
            'client_type' => 'domestic_b2b',
            'pan_number' => '600112233',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $domInv = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $domClient->id,
            'invoice_date' => '2026-11-30',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Platform Implementation', 'quantity' => 1, 'unit_price' => 100000]],
        ])->assertStatus(201);

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/credit-notes', [
            'sales_invoice_id' => $domInv->json('data.id'),
            'note_date' => '2026-11-30',
            'reason' => 'Discount adjustment',
            'items' => [['description' => 'Adjustment', 'quantity' => 1, 'unit_price' => 10000]],
        ])->assertStatus(201);

        // 3. Export Zero-Rated USD Sale ($1,000 @ 135.50 = 135,500)
        $expClient = Client::create([
            'code' => 'CL-P7-EXP',
            'name' => 'Nordic Tech AB',
            'client_type' => 'foreign_export',
            'country' => 'Sweden',
            'currency_code' => 'USD',
        ]);

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $expClient->id,
            'invoice_date' => '2026-11-30',
            'supply_type' => 'export_zero_rated',
            'currency_code' => 'USD',
            'exchange_rate' => 135.50,
            'post_immediately' => true,
            'items' => [['description' => 'SaaS Engineering', 'quantity' => 1, 'unit_price' => 1000]],
        ])->assertStatus(201);

        // 4. Local Purchases: 20,000 (claimable VAT 2,600) + 5,000 hospitality (non-claimable VAT 650)
        $localVendor = Vendor::create([
            'code' => 'VN-P7-LOC',
            'name' => 'Kathmandu IT Traders',
            'vendor_type' => 'local_vat',
            'is_vat_registered' => true,
            'pan_number' => '600223344',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/purchase-invoices', [
            'vendor_id' => $localVendor->id,
            'vendor_invoice_number' => 'KIT-901',
            'bill_date' => '2026-11-30',
            'purchase_type' => 'local',
            'post_immediately' => true,
            'items' => [
                ['description' => 'JetBrains Licenses', 'quantity' => 1, 'unit_price' => 20000, 'vat_claimability' => 'full', 'expense_account_id' => $swExpenseAcc->id],
                ['description' => 'Client Coffee & Snacks', 'quantity' => 1, 'unit_price' => 5000, 'vat_claimability' => 'none', 'expense_account_id' => $hospAcc->id],
            ],
        ])->assertStatus(201);

        // 5. Foreign AWS Reverse Charge ($500 @ 135.50 = 67,750, Reverse Charge VAT = 8,807.50)
        $aws = Vendor::create([
            'code' => 'VN-P7-AWS',
            'name' => 'Amazon Web Services',
            'vendor_type' => 'non_resident',
            'is_vat_registered' => false,
            'is_non_resident' => true,
            'default_tds_category_id' => $foreignTds->id,
            'country' => 'United States',
            'currency_code' => 'USD',
        ]);

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/purchase-invoices', [
            'vendor_id' => $aws->id,
            'vendor_invoice_number' => 'AWS-990',
            'bill_date' => '2026-11-30',
            'purchase_type' => 'reverse_charge_service',
            'is_reverse_charge' => true,
            'currency_code' => 'USD',
            'exchange_rate' => 135.50,
            'post_immediately' => true,
            'items' => [
                ['description' => 'AWS Hosting', 'quantity' => 1, 'unit_price' => 500, 'vat_claimability' => 'full', 'expense_account_id' => $cloudAcc->id],
            ],
        ])->assertStatus(201);

        // 6. Client Receipt with 1.5% TDS on 90,000 (= 1,350) + Cash 100,350
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/payments/receipts', [
            'client_id' => $domClient->id,
            'bank_account_id' => $bankNpr->id,
            'payment_date' => '2026-11-30',
            'allocations' => [
                ['sales_invoice_id' => $domInv->json('data.id'), 'cash_amount' => 100350, 'tds_amount' => 1350],
            ],
        ])->assertStatus(201);

        // Verify Schedule 9 (Sales Register)
        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/vat-reports/schedule-9?vat_period=2083-08')
            ->assertOk()
            ->assertJsonPath('data.totals.taxable_sales_npr', '90000.00')
            ->assertJsonPath('data.totals.zero_rated_export_npr', '135500.00')
            ->assertJsonPath('data.totals.output_vat_npr', '11700.00');

        // Verify Schedule 8 (Purchase Register)
        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/vat-reports/schedule-8?vat_period=2083-08')
            ->assertOk()
            ->assertJsonPath('data.totals.claimable_input_vat_npr', '11407.50')
            ->assertJsonPath('data.totals.non_claimable_input_vat_npr', '650.00');

        // Verify Schedule 7 & Schedule 10 (Total Output = 11,700 + 8,807.50 = 20,507.50; Net Payable = 9,100.00)
        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/vat-reports/schedule-7-10?vat_period=2083-08')
            ->assertOk()
            ->assertJsonPath('data.schedule_7.total_output_vat_npr', '20507.50')
            ->assertJsonPath('data.schedule_7.claimable_input_vat_npr', '11407.50')
            ->assertJsonPath('data.schedule_7.net_vat_payable_npr', '9100.00');

        // Finalize Schedule 10 -> locks VAT period 2083-08
        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/vat-reports/finalize', ['vat_period' => '2083-08'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'finalized');

        $this->assertTrue((bool) FiscalPeriod::where('period_code', '2083-08')->value('is_vat_locked'));

        // Posting another invoice into locked VAT period 2083-08 must fail
        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $domClient->id,
            'invoice_date' => '2026-11-30',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => true,
            'items' => [['description' => 'Blocked after lock', 'quantity' => 1, 'unit_price' => 1000]],
        ])->assertStatus(422);

        // Verify Trial Balance, P&L, Balance Sheet, Cash Flow
        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/reports/trial-balance')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true);

        // Revenue = 90,000 + 135,500 = 225,500; Expenses = 20,000 + 5,650 + 67,750 = 93,400; Net Profit = 132,100
        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/reports/profit-and-loss?from_date=2026-07-01&to_date=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.total_revenue_npr', '225500.00')
            ->assertJsonPath('data.total_expense_npr', '93400.00')
            ->assertJsonPath('data.net_profit_npr', '132100.00');

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/reports/balance-sheet?as_of_date=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true);

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/reports/cash-flow?from_date=2026-07-01&to_date=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.closing_cash_npr', '600350.00');

        // Verify Document Attachment Upload
        $file = UploadedFile::fake()->create('signed-invoice.pdf', 120, 'application/pdf');
        $att = $this->actingAs($accountant, 'sanctum')
            ->post('/api/v1/attachments', [
                'type' => 'sales_invoice',
                'id' => $domInv->json('data.id'),
                'file' => $file,
            ])
            ->assertStatus(201);

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/attachments?type=sales_invoice&id='.$domInv->json('data.id'))
            ->assertOk()
            ->assertJsonFragment(['file_name' => 'signed-invoice.pdf']);

        $this->actingAs($accountant, 'sanctum')
            ->get('/api/v1/attachments/'.$att->json('data.id').'/download')
            ->assertOk();
    }

    public function test_custom_accounts_with_null_subtype_appear_in_trial_balance_and_balance_sheet(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        $clearing = Account::create([
            'code' => '1030',
            'name' => 'Undeposited Funds (Null Sub-Type)',
            'type' => 'asset',
            'sub_type' => null,
            'normal_balance' => 'debit',
            'is_system' => false,
            'is_control_account' => false,
        ]);

        $advance = Account::where('code', '3010')->firstOrFail();

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-09-05',
            'description' => 'Receipt into null sub_type clearing account',
            'post_immediately' => true,
            'lines' => [
                ['account_id' => $clearing->id, 'debit_npr' => 3000, 'credit_npr' => 0],
                ['account_id' => $advance->id, 'debit_npr' => 0, 'credit_npr' => 3000],
            ],
        ])->assertStatus(201);

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/reports/trial-balance')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.total_closing_debit_npr', '3000.00')
            ->assertJsonFragment(['code' => '1030']);

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/reports/balance-sheet?as_of_date=2026-09-30')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.total_assets_npr', '3000.00');
    }

    public function test_the_cash_flow_statement_sorts_entries_without_a_query_for_each(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $bankId = BankAccount::where('currency_code', 'NPR')->where('is_cash', false)->value('coa_account_id');
        $report = app(FinancialReportService::class);
        $queries = [];

        foreach (range(1, 3) as $round) {
            foreach (['3010' => 500, '1500' => -200, '5110' => -30] as $code => $cash) {
                $accountId = Account::where('code', $code)->value('id');
                $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/journal-entries', [
                    'entry_date' => '2026-11-30',
                    'description' => "Entry {$round} for {$code}",
                    'post_immediately' => true,
                    'lines' => [
                        ['account_id' => $cash > 0 ? $bankId : $accountId, 'debit_npr' => abs($cash), 'credit_npr' => 0],
                        ['account_id' => $cash > 0 ? $accountId : $bankId, 'debit_npr' => 0, 'credit_npr' => abs($cash)],
                    ],
                ])->assertCreated();
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $cashFlow = $report->cashFlowStatement('2026-11-30', '2026-11-30');
            $queries[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        $this->assertSame(['-90.00', '-600.00', '1500.00'], [
            $cashFlow['operating_cash_flow_npr'], $cashFlow['investing_cash_flow_npr'], $cashFlow['financing_cash_flow_npr'],
        ]);
        $this->assertSame(['financing', 'investing', 'operating', 'financing'], array_slice(array_column($cashFlow['movements'], 'category'), 0, 4));
        $this->assertSame($queries[0], $queries[2]);
    }
}

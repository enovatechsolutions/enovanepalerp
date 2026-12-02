<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_dashboard_summary_returns_kpis_vat_and_period_series(): void
    {
        $admin = User::where('email', 'admin@enovatech.com.np')->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'today_ad',
                    'today_bs' => ['formatted', 'vat_period', 'month_name'],
                    'kpis' => [
                        'cash_balance_npr',
                        'accounts_receivable_npr',
                        'accounts_payable_npr',
                        'fy_revenue_npr',
                        'fy_expense_npr',
                        'fy_net_profit_npr',
                        'pending_tds_payable_npr',
                        'pending_tds_receivable_npr',
                    ],
                    'vat' => [
                        'period_code',
                        'output_vat_npr',
                        'claimable_input_vat_npr',
                        'net_vat_payable_npr',
                    ],
                    'period_series',
                    'recent_invoices',
                    'recent_bills',
                ],
            ]);
    }
}

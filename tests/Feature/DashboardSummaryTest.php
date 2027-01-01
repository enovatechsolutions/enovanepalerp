<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardSummaryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var array<string, list<string>>
     */
    private const FIELDS_BY_PERMISSION = [
        'reports.view' => [
            'kpis.cash_balance_npr', 'kpis.fy_revenue_npr', 'kpis.fy_expense_npr',
            'kpis.fy_net_profit_npr', 'kpis.total_assets_npr', 'period_series',
        ],
        'sales.view' => ['kpis.accounts_receivable_npr', 'recent_invoices'],
        'purchases.view' => ['kpis.accounts_payable_npr', 'recent_bills'],
        'tds.view' => [
            'kpis.pending_tds_payable_npr', 'kpis.pending_tds_receivable_npr', 'compliance_alerts.pending_vendor_tds_npr',
        ],
        'payroll.view' => ['kpis.pending_salary_etds_npr', 'compliance_alerts.pending_salary_etds_npr'],
        'vat_reports.view' => [
            'vat', 'compliance_alerts.days_to_vat_due', 'compliance_alerts.vat_status',
            'compliance_alerts.vat_settlement_status', 'compliance_alerts.vat_payable_npr',
        ],
        'accounts.view' => ['compliance_alerts.negative_bank_accounts'],
        'clients.view' => ['kpis.client_count'],
        'vendors.view' => ['kpis.vendor_count'],
        'journals.view' => ['kpis.posted_je_count'],
        'settings.view' => ['company'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_dashboard_summary_returns_kpis_vat_and_period_series(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();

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

    public function test_each_figure_needs_the_permission_of_the_page_it_comes_from(): void
    {
        $role = Role::create(['name' => 'Probe', 'slug' => 'probe', 'is_system' => false]);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->sync([$role->id]);

        $allFields = array_merge(...array_values(self::FIELDS_BY_PERMISSION));

        foreach ([null, ...array_keys(self::FIELDS_BY_PERMISSION)] as $slug) {
            $role->permissions()->sync($slug ? [Permission::where('slug', $slug)->value('id')] : []);

            $data = $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/dashboard')->assertOk()->json('data');

            $visible = array_values(array_filter($allFields, fn (string $field): bool => data_get($data, $field) !== null));
            $this->assertEqualsCanonicalizing(
                self::FIELDS_BY_PERMISSION[$slug] ?? [],
                $visible,
                'Fields shown with only the permission '.($slug ?? '(none)'),
            );
        }
    }

    public function test_sales_staff_do_not_get_profit_cash_or_tax_figures_but_viewers_do(): void
    {
        $protected = ['kpis.fy_net_profit_npr', 'kpis.cash_balance_npr', 'kpis.total_assets_npr', 'kpis.pending_salary_etds_npr', 'vat', 'period_series'];

        foreach (['sales_ops' => false, 'viewer' => true, 'accountant' => true, 'admin' => true] as $roleSlug => $shown) {
            $user = User::factory()->create(['is_active' => true]);
            $user->roles()->sync([Role::where('slug', $roleSlug)->value('id')]);

            $data = $this->actingAs($user, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()->json('data');

            foreach ($protected as $field) {
                $this->assertSame($shown, data_get($data, $field) !== null, "{$roleSlug}: {$field}");
            }
            $this->assertNotNull($data['kpis']['accounts_receivable_npr'], $roleSlug);
            $this->assertNotNull($data['recent_invoices'], $roleSlug);
        }
    }
}

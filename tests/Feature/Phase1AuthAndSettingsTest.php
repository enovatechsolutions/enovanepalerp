<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase1AuthAndSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemSeeder::class);
    }

    public function test_login_and_me_endpoint_return_user_roles_and_permissions(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@enovatech.com.np',
            'password' => env('SEED_ADMIN_PASSWORD'),
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'roles', 'permissions']]);

        $token = $response->json('token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'admin@enovatech.com.np');
    }

    public function test_deactivated_user_cannot_login(): void
    {
        User::where('email', 'accounts@enovatech.com.np')->update(['is_active' => false]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'accounts@enovatech.com.np',
            'password' => env('SEED_ACCOUNTS_PASSWORD'),
        ])->assertStatus(403);
    }

    public function test_rbac_blocks_unauthorized_user_management_and_settings_update(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/users', [
                'name' => 'Test User',
                'email' => 'test@enovatech.com.np',
                'password' => 'Secret@123',
                'role_ids' => [1],
            ])
            ->assertStatus(403);

        $viewerRole = Role::where('slug', 'viewer')->firstOrFail();
        $viewer = User::create([
            'name' => 'Auditor',
            'email' => 'auditor@enovatech.com.np',
            'password' => Hash::make('Viewer@123'),
            'is_active' => true,
        ]);
        $viewer->roles()->sync([$viewerRole->id]);

        $this->actingAs($viewer, 'sanctum')
            ->putJson('/api/v1/company-settings', [
                'company_name' => 'Modified Name',
            ])
            ->assertStatus(403);
    }

    public function test_admin_can_update_company_settings_and_create_fiscal_year_with_12_periods(): void
    {
        $admin = User::where('email', 'admin@enovatech.com.np')->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/company-settings', [
                'company_name' => 'Enova Tech Solution',
                'legal_name' => 'Enova Tech Solution Pvt. Ltd.',
                'pan_number' => '601234567',
                'vat_number' => '601234567',
                'city' => 'Lalitpur',
                'province' => 'Bagmati',
                'country' => 'Nepal',
                'vat_filing_frequency' => 'monthly',
                'default_vat_rate' => 13,
                'quotation_prefix' => 'QTN',
                'sales_invoice_prefix' => 'INV',
                'purchase_invoice_prefix' => 'BILL',
                'credit_note_prefix' => 'CN',
                'debit_note_prefix' => 'DN',
                'payment_prefix' => 'PAY',
                'journal_entry_prefix' => 'JE',
            ])
            ->assertOk()
            ->assertJsonPath('data.pan_number', '601234567');

        $fyResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/fiscal-years', [
                'start_bs_year' => 2084,
                'activate' => false,
            ]);

        $fyResponse->assertStatus(201)
            ->assertJsonPath('data.code', '2084/85');

        $this->assertCount(12, $fyResponse->json('data.periods'));

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'company_settings.updated',
        ]);
    }

    public function test_tax_rates_and_tds_categories_filter_by_effective_date(): void
    {
        $admin = User::where('email', 'admin@enovatech.com.np')->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/tax-rates?effective_date=2026-11-30')
            ->assertOk()
            ->assertJsonFragment(['code' => 'VAT-13']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/tds-categories?effective_date=2026-11-30')
            ->assertOk()
            ->assertJsonFragment(['code' => 'TDS-FOREIGN-SAAS-15']);
    }

    public function test_user_can_change_own_password_and_logs_audit_event(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('OldPassword123!'),
            'is_active' => true,
        ]);

        // Wrong current password returns 422
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'WrongPassword!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])
            ->assertStatus(422);

        // Valid change succeeds and writes audit log
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'OldPassword123!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Password updated successfully.');

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'event' => 'auth.password_changed',
            'auditable_id' => $user->id,
        ]);

        // New password works for login; old password fails
        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'OldPassword123!',
        ])->assertStatus(422);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'NewPassword123!',
        ])->assertOk();
    }

    public function test_admin_can_reset_another_users_password(): void
    {
        $admin = User::where('email', 'admin@enovatech.com.np')->firstOrFail();
        $target = User::factory()->create([
            'password' => Hash::make('InitialPass123!'),
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/users/{$target->id}", [
                'password' => 'ResetByAdmin99!',
            ])
            ->assertOk();

        $this->postJson('/api/v1/auth/login', [
            'email' => $target->email,
            'password' => 'ResetByAdmin99!',
        ])->assertOk();
    }

    public function test_login_endpoint_is_rate_limited_after_ten_attempts(): void
    {
        $email = 'ratelimit-'.uniqid().'@enovatech.com.np';
        $server = ['REMOTE_ADDR' => '10.99.99.42'];

        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables($server)
                ->postJson('/api/v1/auth/login', [
                    'email' => $email,
                    'password' => 'wrong-password',
                ])->assertStatus(422);
        }

        $this->withServerVariables($server)
            ->postJson('/api/v1/auth/login', [
                'email' => $email,
                'password' => 'wrong-password',
            ])->assertStatus(429);
    }
}

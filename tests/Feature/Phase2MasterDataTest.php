<?php

namespace Tests\Feature;

use App\Models\TdsCategory;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase2MasterDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_can_create_domestic_and_export_clients_with_pan_validation(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/clients', [
                'name' => 'Himalayan Fintech Pvt. Ltd.',
                'client_type' => 'domestic_b2b',
                'pan_number' => 'INVALID',
                'country' => 'Nepal',
                'currency_code' => 'NPR',
            ])
            ->assertStatus(422);

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/clients', [
                'name' => 'Himalayan Fintech Pvt. Ltd.',
                'client_type' => 'domestic_b2b',
                'pan_number' => '601112223',
                'vat_number' => '601112223',
                'city' => 'Kathmandu',
                'country' => 'Nepal',
                'currency_code' => 'NPR',
                'payment_terms_days' => 15,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'CL-0001');

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/clients', [
                'name' => 'Acme Cloud Inc.',
                'client_type' => 'foreign_export',
                'city' => 'Austin',
                'country' => 'United States',
                'currency_code' => 'USD',
                'payment_terms_days' => 30,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'CL-0002');
    }

    public function test_can_create_local_and_non_resident_vendors_and_items(): void
    {
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();
        $foreignTds = TdsCategory::where('code', 'TDS-FOREIGN-SAAS-15')->firstOrFail();

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/vendors', [
                'name' => 'Amazon Web Services Inc.',
                'vendor_type' => 'non_resident',
                'is_vat_registered' => false,
                'is_non_resident' => true,
                'default_tds_category_id' => $foreignTds->id,
                'country' => 'United States',
                'currency_code' => 'USD',
                'payment_terms_days' => 0,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.is_non_resident', true);

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/accounts')
            ->assertOk()
            ->assertJsonFragment(['code' => '1100'])
            ->assertJsonFragment(['code' => '2200'])
            ->assertJsonFragment(['code' => '2210']);

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/bank-accounts')
            ->assertOk()
            ->assertJsonFragment(['account_name' => 'Nabil Bank — NPR Operating']);
    }
}

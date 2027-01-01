<?php

namespace Tests\Feature;

use App\Mail\ClientBillOtpMail;
use App\Mail\ClientBillShareMail;
use App\Models\Attachment;
use App\Models\BillShare;
use App\Models\Client;
use App\Models\PurchaseInvoice;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientBillShareTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY_FIELDS = ['company_name', 'company_legal_name', 'pan_number', 'address', 'phone'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
    }

    public function test_standalone_bill_upload_share_with_random_password_and_public_unlock_stream(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        Sanctum::actingAs($accountant);

        $file = UploadedFile::fake()->create('client-bill.pdf', 120, 'application/pdf');

        $createRes = $this->post('/api/v1/shared-bills', [
            'title' => 'Mangsir Retainer Bill',
            'reference_no' => 'SB-2083-01',
            'bill_date' => '2026-12-01',
            'recipient_name' => 'Example Client',
            'recipient_email' => 'client@example.test',
            'amount_npr' => '25000',
            'file' => $file,
            'share_immediately' => true,
            'expires_in_days' => 15,
        ]);

        $createRes->assertStatus(201);
        $plainPassword = $createRes->json('data.plain_password');
        $token = $createRes->json('data.share.share_token');

        $this->assertNotEmpty($plainPassword);
        $this->assertNotEmpty($token);

        $share = BillShare::where('share_token', $token)->firstOrFail();
        $this->assertNotSame($plainPassword, $share->password_hash);
        $this->assertTrue(Hash::check($plainPassword, $share->password_hash));

        // Clear Sanctum user so public requests run unauthenticated
        $this->app['auth']->forgetGuards();

        $metaRes = $this->getJson("/api/v1/public/bill-shares/{$token}");
        $metaRes->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.require_email_otp', false);
        $this->assertOnlyPublicFields($metaRes, [...self::COMPANY_FIELDS, 'status', 'expires_at', 'require_email_otp', 'masked_email']);
        $this->assertNull($metaRes->json('data.masked_email'));

        // Wrong password fails
        $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", [
            'password' => 'WRONG999',
        ])->assertStatus(422);

        // Valid random password unlocks signed URLs
        $unlockRes = $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", [
            'password' => $plainPassword,
        ]);
        $unlockRes->assertOk()
            ->assertJsonPath('data.title', 'Mangsir Retainer Bill')
            ->assertJsonPath('data.reference_no', 'SB-2083-01')
            ->assertJsonPath('data.bill_date', '2026-12-01')
            ->assertJsonPath('data.amount_npr', '25000.00')
            ->assertJsonPath('data.recipient_name', 'Example Client')
            ->assertJsonPath('data.file_name', 'client-bill.pdf');

        $viewUrl = $unlockRes->json('data.view_url');
        $downloadUrl = $unlockRes->json('data.download_url');
        $this->assertNotEmpty($viewUrl);
        $this->assertNotEmpty($downloadUrl);

        $viewRes = $this->get($viewUrl);
        $viewRes->assertOk();
        $this->assertStringContainsString('inline', (string) $viewRes->headers->get('Content-Disposition'));

        $dlRes = $this->get($downloadUrl);
        $dlRes->assertOk();
        $this->assertStringContainsString('attachment', (string) $dlRes->headers->get('Content-Disposition'));

        $share->refresh();
        $this->assertSame(1, $share->view_count);
        $this->assertSame(1, $share->download_count);
        $this->assertNotNull($share->last_viewed_at);
    }

    public function test_rotating_password_invalidates_old_password_and_can_email_new_password(): void
    {
        Mail::fake();

        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        Sanctum::actingAs($admin);

        $client = Client::create([
            'code' => 'CL-TEST-01',
            'name' => 'Test Client Pvt. Ltd.',
            'client_type' => 'domestic_b2b',
            'email' => 'billing@testclient.com.np',
            'currency_code' => 'NPR',
        ]);

        $invoice = SalesInvoice::create([
            'invoice_number' => 'INV-TEST-0001',
            'client_id' => $client->id,
            'invoice_date' => '2026-12-01',
            'bs_date' => '2083-08-15',
            'vat_period' => '2083-08',
            'supply_type' => 'domestic_taxable',
            'currency_code' => 'NPR',
            'exchange_rate' => '1.00000000',
            'subtotal' => '10000.0000',
            'discount_total' => '0.0000',
            'taxable_amount' => '10000.0000',
            'zero_rated_amount' => '0.0000',
            'exempt_amount' => '0.0000',
            'vat_amount' => '1300.0000',
            'grand_total' => '11300.0000',
            'base_grand_total' => '11300.0000',
            'status' => 'posted',
            'payment_status' => 'unpaid',
            'created_by' => $admin->id,
        ]);

        $uploadRes = $this->post('/api/v1/attachments', [
            'type' => 'sales_invoice',
            'id' => $invoice->id,
            'file' => UploadedFile::fake()->create('invoice-copy.pdf', 80, 'application/pdf'),
        ]);
        $uploadRes->assertStatus(201);
        $attachmentId = $uploadRes->json('data.id');

        $shareRes = $this->postJson('/api/v1/bill-shares', [
            'attachment_id' => $attachmentId,
            'recipient_name' => $client->name,
            'recipient_email' => $client->email,
            'expires_in_days' => 10,
            'send_email' => true,
        ]);
        $shareRes->assertStatus(201);
        $shareId = $shareRes->json('data.share.id');
        $token = $shareRes->json('data.share.share_token');
        $firstPassword = $shareRes->json('data.plain_password');

        Mail::assertSent(ClientBillShareMail::class, 1);

        $rotateRes = $this->postJson("/api/v1/bill-shares/{$shareId}/rotate-password", [
            'send_email' => true,
        ]);
        $rotateRes->assertOk();
        $secondPassword = $rotateRes->json('data.plain_password');

        $this->assertNotSame($firstPassword, $secondPassword);
        Mail::assertSent(ClientBillShareMail::class, 2);

        $this->app['auth']->forgetGuards();

        // First password is now rejected
        $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", [
            'password' => $firstPassword,
        ])->assertStatus(422);

        // New password works
        $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", [
            'password' => $secondPassword,
        ])->assertOk();
    }

    public function test_email_otp_mode_issues_single_use_otp_every_time(): void
    {
        Mail::fake();

        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        Sanctum::actingAs($admin);

        $res = $this->post('/api/v1/shared-bills', [
            'title' => 'OTP Protected Bill',
            'recipient_name' => 'OTP Client',
            'recipient_email' => 'otp@client.com.np',
            'file' => UploadedFile::fake()->create('otp-bill.pdf', 50, 'application/pdf'),
            'share_immediately' => true,
            'require_email_otp' => true,
        ]);
        $res->assertStatus(201);
        $this->assertNull($res->json('data.plain_password'));

        $token = $res->json('data.share.share_token');
        $this->app['auth']->forgetGuards();

        $metaRes = $this->getJson("/api/v1/public/bill-shares/{$token}")
            ->assertOk()
            ->assertJsonPath('data.require_email_otp', true);
        $this->assertOnlyPublicFields($metaRes, [...self::COMPANY_FIELDS, 'status', 'expires_at', 'require_email_otp', 'masked_email']);
        $this->assertNotEmpty($metaRes->json('data.masked_email'));
        $this->assertStringNotContainsString('otp@client.com.np', $metaRes->getContent());

        $capturedOtp = null;
        $this->postJson("/api/v1/public/bill-shares/{$token}/request-otp")->assertOk();

        Mail::assertSent(ClientBillOtpMail::class, function (ClientBillOtpMail $mail) use (&$capturedOtp): bool {
            $capturedOtp = $mail->payload['otp_code'] ?? null;

            return ! empty($capturedOtp);
        });

        // First unlock succeeds
        $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", [
            'password' => $capturedOtp,
        ])->assertOk();

        // Reusing the same OTP fails
        $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", [
            'password' => $capturedOtp,
        ])->assertStatus(422);
    }

    public function test_revoked_and_expired_shares_block_public_access(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        Sanctum::actingAs($admin);

        $res = $this->post('/api/v1/shared-bills', [
            'title' => 'Expiring Bill',
            'recipient_name' => 'Client X',
            'file' => UploadedFile::fake()->create('bill.pdf', 40, 'application/pdf'),
            'share_immediately' => true,
        ]);
        $res->assertStatus(201);
        $shareId = $res->json('data.share.id');
        $token = $res->json('data.share.share_token');
        $password = $res->json('data.plain_password');

        $this->postJson("/api/v1/bill-shares/{$shareId}/revoke")->assertOk();

        $this->app['auth']->forgetGuards();

        $revokedRes = $this->getJson("/api/v1/public/bill-shares/{$token}")
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked');
        $this->assertOnlyPublicFields($revokedRes, [...self::COMPANY_FIELDS, 'status']);

        $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", [
            'password' => $password,
        ])->assertStatus(410);

        // Also verify expired state
        $share = BillShare::findOrFail($shareId);
        $share->update([
            'revoked_at' => null,
            'expires_at' => now()->subMinute(),
        ]);

        $expiredRes = $this->getJson("/api/v1/public/bill-shares/{$token}")
            ->assertOk()
            ->assertJsonPath('data.status', 'expired');
        $this->assertOnlyPublicFields($expiredRes, [...self::COMPANY_FIELDS, 'status']);

        $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", [
            'password' => $password,
        ])->assertStatus(410);
    }

    public function test_purchase_bill_cannot_be_shared_and_archive_restricted_to_admin_and_accountant(): void
    {
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        Sanctum::actingAs($accountant);

        $vendor = Vendor::create([
            'code' => 'VN-TEST-01',
            'name' => 'Vendor Nepal Pvt. Ltd.',
            'vendor_type' => 'local_vat',
            'is_vat_registered' => true,
            'currency_code' => 'NPR',
        ]);

        $purchase = PurchaseInvoice::create([
            'bill_number' => 'BILL-TEST-0001',
            'vendor_id' => $vendor->id,
            'vendor_invoice_number' => 'VINV-88',
            'bill_date' => '2026-12-01',
            'bs_date' => '2083-08-15',
            'vat_period' => '2083-08',
            'purchase_type' => 'local_taxable',
            'currency_code' => 'NPR',
            'exchange_rate' => '1.00000000',
            'subtotal' => '5000.0000',
            'taxable_amount' => '5000.0000',
            'exempt_amount' => '0.0000',
            'total_vat_amount' => '650.0000',
            'claimable_vat_amount' => '650.0000',
            'non_claimable_vat_amount' => '0.0000',
            'tds_amount' => '0.0000',
            'grand_total' => '5650.0000',
            'base_grand_total' => '5650.0000',
            'net_payable_amount' => '5650.0000',
            'status' => 'posted',
            'payment_status' => 'unpaid',
            'created_by' => $accountant->id,
        ]);

        $uploadPurchase = $this->post('/api/v1/attachments', [
            'type' => 'purchase_invoice',
            'id' => $purchase->id,
            'file' => UploadedFile::fake()->create('vendor-bill.pdf', 80, 'application/pdf'),
        ]);
        $uploadPurchase->assertStatus(201);
        $purchaseAttId = $uploadPurchase->json('data.id');

        // Strictly blocked from sharing Purchase Bills externally
        $this->postJson('/api/v1/bill-shares', [
            'attachment_id' => $purchaseAttId,
            'recipient_name' => 'Anyone',
        ])->assertStatus(422);

        // Accountant can view Bills Archive and inline preview purchase attachment
        $archiveRes = $this->getJson('/api/v1/bills-archive');
        $archiveRes->assertOk();
        $rows = $archiveRes->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertSame('purchase_invoice', $rows[0]['source_type']);
        $this->assertSame('VINV-88', $rows[0]['reference_no']);
        $this->assertFalse($rows[0]['can_share']);

        // Also test SalesInvoice + SharedBill appear in archive for Admin & Accountant
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        Sanctum::actingAs($admin);
        $this->post('/api/v1/shared-bills', [
            'title' => 'Archive Standalone Bill',
            'recipient_name' => 'Archive Client',
            'file' => UploadedFile::fake()->create('standalone.pdf', 30, 'application/pdf'),
            'share_immediately' => true,
        ])->assertStatus(201);

        $allArchive = $this->getJson('/api/v1/bills-archive');
        $allArchive->assertOk()
            ->assertJsonPath('data.summary.purchase_count', 1)
            ->assertJsonPath('data.summary.shared_count', 1);

        $this->get("/api/v1/attachments/{$purchaseAttId}/view")
            ->assertOk();

        // Sales Ops / Viewer users are blocked from archive & sharing
        $viewerUser = User::create([
            'name' => 'Read Only Viewer',
            'email' => 'viewer@example.test',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $viewerRole = Role::where('slug', 'viewer')->firstOrFail();
        $viewerUser->roles()->attach($viewerRole->id);
        $this->joinCompany($viewerUser);

        Sanctum::actingAs($viewerUser);
        $this->getJson('/api/v1/bills-archive')->assertStatus(403);
        $this->postJson('/api/v1/bill-shares', [
            'attachment_id' => $purchaseAttId,
            'recipient_name' => 'Anyone',
        ])->assertStatus(403);
    }

    /**
     * The link alone proves nothing about the visitor, so any extra field here is a disclosure.
     *
     * @param  array<int, string>  $fields
     */
    private function assertOnlyPublicFields(TestResponse $response, array $fields): void
    {
        $this->assertEqualsCanonicalizing($fields, array_keys($response->json('data')));
    }
}

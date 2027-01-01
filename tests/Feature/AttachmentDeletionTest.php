<?php

namespace Tests\Feature;

use App\Models\AdvanceTaxInstallment;
use App\Models\Attachment;
use App\Models\Client;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttachmentDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $accountant;

    private User $otherAccountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $this->admin = User::where('email', 'admin@example.test')->firstOrFail();
        $this->accountant = User::where('email', 'accounts@example.test')->firstOrFail();
        $this->otherAccountant = User::factory()->create(['is_active' => true]);
        $this->otherAccountant->roles()->sync([Role::where('slug', 'accountant')->firstOrFail()->id]);
    }

    public function test_uploader_can_delete_own_attachment_on_a_draft_invoice(): void
    {
        $attachment = $this->upload($this->accountant, 'sales_invoice', $this->createInvoice(post: false));

        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$attachment->id}")
            ->assertOk();

        $this->assertModelMissing($attachment);
        Storage::disk('local')->assertMissing($attachment->path);
    }

    public function test_uploader_cannot_delete_own_attachment_once_the_invoice_is_posted(): void
    {
        $attachment = $this->upload($this->accountant, 'sales_invoice', $this->createInvoice(post: true));

        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$attachment->id}")
            ->assertStatus(422);

        $this->assertAttachmentKept($attachment);
    }

    public function test_accountant_cannot_delete_an_attachment_uploaded_by_another_user(): void
    {
        $attachment = $this->upload($this->otherAccountant, 'sales_invoice', $this->createInvoice(post: false));

        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$attachment->id}")
            ->assertStatus(403);

        $this->assertAttachmentKept($attachment);
    }

    public function test_admin_can_delete_another_users_attachment_on_a_posted_invoice(): void
    {
        $attachment = $this->upload($this->accountant, 'sales_invoice', $this->createInvoice(post: true));

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$attachment->id}")
            ->assertOk();

        $this->assertModelMissing($attachment);
    }

    public function test_nobody_can_delete_an_attachment_on_a_finalized_vat_return(): void
    {
        $vatReturnId = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/vat-reports/finalize', [
            'vat_period' => '2083-08',
            'ird_submission_no' => 'IRD-DEL-01',
        ])->assertStatus(201)->json('data.id');
        $attachment = $this->upload($this->accountant, 'vat_return', $vatReturnId);

        foreach ([$this->accountant, $this->admin] as $user) {
            $this->actingAs($user, 'sanctum')
                ->deleteJson("/api/v1/attachments/{$attachment->id}")
                ->assertStatus(422);
        }

        $this->assertAttachmentKept($attachment);
    }

    public function test_pending_advance_tax_counts_as_draft_until_it_is_paid(): void
    {
        $installment = AdvanceTaxInstallment::create([
            'fiscal_year_id' => FiscalYear::where('code', '2083/84')->firstOrFail()->id,
            'installment_number' => 1,
            'installment_label' => 'First installment',
            'due_bs_period' => '2083-09',
            'due_date' => '2027-01-14',
            'tax_rate_percent' => '25',
            'cumulative_target_percent' => '40',
            'status' => 'pending',
        ]);
        $removable = $this->upload($this->accountant, 'advance_tax_installment', $installment->id);
        $locked = $this->upload($this->accountant, 'advance_tax_installment', $installment->id);

        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$removable->id}")
            ->assertOk();

        $installment->update(['status' => 'paid']);

        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$locked->id}")
            ->assertStatus(422);
        $this->assertAttachmentKept($locked);
    }

    public function test_employee_documents_have_no_draft_stage_so_only_ownership_applies(): void
    {
        $employeeId = Employee::create([
            'employee_code' => 'EMP-DEL-01',
            'full_name' => 'Prakash Adhikari',
            'gender' => 'male',
            'marital_status' => 'single',
            'pan_number' => '987654321',
            'is_pan_registered' => true,
            'ssf_registration_status' => 'not_registered',
        ])->id;
        $own = $this->upload($this->accountant, 'employee', $employeeId);
        $foreign = $this->upload($this->otherAccountant, 'employee', $employeeId);

        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$own->id}")
            ->assertOk();
        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$foreign->id}")
            ->assertStatus(403);

        $this->assertAttachmentKept($foreign);
    }

    public function test_shared_bill_can_be_deleted_by_its_creator_or_an_admin_but_not_by_another_accountant(): void
    {
        $ownBillId = $this->createSharedBill($this->accountant);
        $foreignBillId = $this->createSharedBill($this->otherAccountant);

        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/shared-bills/{$ownBillId}")
            ->assertOk();
        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/shared-bills/{$foreignBillId}")
            ->assertStatus(403);
        $this->assertDatabaseMissing('shared_bills', ['id' => $ownBillId]);
        $this->assertDatabaseHas('shared_bills', ['id' => $foreignBillId]);

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/shared-bills/{$foreignBillId}")
            ->assertOk();
        $this->assertDatabaseMissing('shared_bills', ['id' => $foreignBillId]);
    }

    public function test_creator_cannot_delete_a_shared_bill_that_holds_another_users_attachment(): void
    {
        $billId = $this->createSharedBill($this->accountant);
        $adminAttachment = $this->upload($this->admin, 'shared_bill', $billId);

        $this->actingAs($this->accountant, 'sanctum')
            ->deleteJson("/api/v1/shared-bills/{$billId}")
            ->assertStatus(403);

        $this->assertDatabaseHas('shared_bills', ['id' => $billId]);
        $this->assertAttachmentKept($adminAttachment);
    }

    public function test_shared_bill_lists_tell_each_user_which_bills_they_can_delete(): void
    {
        $ownBillId = $this->createSharedBill($this->accountant);
        $foreignBillId = $this->createSharedBill($this->otherAccountant);

        $this->assertSame(
            [$ownBillId => true, $foreignBillId => false],
            $this->deletableFlags($this->accountant, '/api/v1/shared-bills', 'data', 'id')
        );
        $this->assertSame(
            [$ownBillId => true, $foreignBillId => false],
            $this->deletableFlags($this->accountant, '/api/v1/bills-archive', 'data.rows', 'entity_id')
        );
        $this->assertSame(
            [$ownBillId => true, $foreignBillId => true],
            $this->deletableFlags($this->admin, '/api/v1/shared-bills', 'data', 'id')
        );
        $this->assertSame(
            [$ownBillId => true, $foreignBillId => true],
            $this->deletableFlags($this->admin, '/api/v1/bills-archive', 'data.rows', 'entity_id')
        );
    }

    /**
     * @return array<int, bool>
     */
    private function deletableFlags(User $user, string $url, string $listPath, string $idKey): array
    {
        return collect($this->actingAs($user, 'sanctum')->getJson($url)->assertOk()->json($listPath))
            ->pluck('can_delete', $idKey)
            ->sortKeys()
            ->all();
    }

    private function createInvoice(bool $post): int
    {
        $client = Client::create([
            'code' => 'CL-DEL-01',
            'name' => 'Attachment Deletion Client',
            'client_type' => 'domestic_b2b',
            'pan_number' => '600999777',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ]);

        return $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/sales-invoices', [
            'client_id' => $client->id,
            'invoice_date' => '2026-12-01',
            'supply_type' => 'domestic_taxable',
            'post_immediately' => $post,
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 10000]],
        ])->assertStatus(201)->json('data.id');
    }

    private function createSharedBill(User $user): int
    {
        return $this->actingAs($user, 'sanctum')->post('/api/v1/shared-bills', [
            'title' => "Bill by {$user->name}",
            'recipient_name' => 'Bill Recipient',
            'file' => UploadedFile::fake()->create('shared-bill.pdf', 40, 'application/pdf'),
        ])->assertStatus(201)->json('data.shared_bill.id');
    }

    private function upload(User $user, string $type, int $recordId): Attachment
    {
        $attachmentId = $this->actingAs($user, 'sanctum')->post('/api/v1/attachments', [
            'type' => $type,
            'id' => $recordId,
            'file' => UploadedFile::fake()->create('document.pdf', 40, 'application/pdf'),
        ])->assertStatus(201)->json('data.id');

        return Attachment::findOrFail($attachmentId);
    }

    private function assertAttachmentKept(Attachment $attachment): void
    {
        $this->assertModelExists($attachment);
        Storage::disk('local')->assertExists($attachment->path);
    }
}

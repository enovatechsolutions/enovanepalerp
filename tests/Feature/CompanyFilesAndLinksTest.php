<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\AttachmentController;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BillShare;
use App\Models\BillShareLink;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\SharedBill;
use App\Models\User;
use App\Services\AttachmentStorage;
use App\Support\CompanyContext;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class CompanyFilesAndLinksTest extends TestCase
{
    use RefreshDatabase;

    private User $firstAdmin;

    private User $secondAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->firstAdmin = $this->createMember($this->firstCompany);
        $this->secondAdmin = $this->createMember($this->secondCompany);
    }

    public function test_new_files_are_kept_in_the_folder_of_their_company_whatever_the_request_says(): void
    {
        $injected = ['path' => 'companies/other/secret.pdf', 'disk' => 'public', 'attachable_type' => User::class];

        foreach ([[$this->firstCompany, $this->firstAdmin], [$this->secondCompany, $this->secondAdmin]] as [$company, $admin]) {
            $shared = $this->shareBill($admin, $injected);
            $uploaded = $this->actingAs($admin, 'sanctum')->post('/api/v1/attachments', [
                ...$injected,
                'type' => 'shared_bill',
                'id' => $shared['shared_bill']['id'],
                'file' => $this->pdf('second page'),
            ])->assertCreated()->json('data.id');

            foreach ([$shared['attachment']['id'], $uploaded] as $attachmentId) {
                $attachment = $this->inCompany($company, fn () => Attachment::findOrFail($attachmentId));

                $this->assertStringStartsWith("companies/{$company->ulid}/attachments/shared_bill/{$shared['shared_bill']['id']}/", $attachment->path);
                $this->assertSame('local', $attachment->disk);
                $this->assertSame(SharedBill::class, $attachment->attachable_type);
                Storage::disk('local')->assertExists($attachment->path);
            }
        }
    }

    public function test_files_stored_before_companies_existed_still_open(): void
    {
        Storage::disk('local')->put('attachments/employee/7/old.pdf', 'an old contract');
        $attachmentId = $this->attachmentOf('employee', 7, 'attachments/employee/7/old.pdf');

        $response = $this->actingAs($this->firstAdmin, 'sanctum')->get("/api/v1/attachments/{$attachmentId}/view")->assertOk();

        $this->assertSame('an old contract', $response->streamedContent());
    }

    /**
     * An attachment names its record by type and number without a foreign key, so each type is tried.
     */
    #[DataProvider('attachableTypes')]
    public function test_files_of_another_company_cannot_be_reached(string $type, string $modelClass): void
    {
        Storage::disk('local')->put('foreign.pdf', 'foreign books');
        [$recordId, $attachmentId] = $this->inCompany($this->secondCompany, function () use ($type, $modelClass): array {
            $recordId = $this->recordOf($modelClass);

            return [$recordId, $this->attachmentOf($type, $recordId, 'foreign.pdf')];
        });

        $inFirst = fn () => $this->actingAs($this->firstAdmin, 'sanctum')->forCompany($this->firstCompany);
        $inFirst()->getJson("/api/v1/attachments?type={$type}&id={$recordId}")->assertOk()->assertExactJson(['data' => []]);
        $inFirst()->getJson("/api/v1/attachments/{$attachmentId}/view")->assertNotFound();
        $inFirst()->getJson("/api/v1/attachments/{$attachmentId}/download?company={$this->secondCompany->ulid}")->assertNotFound();
        $inFirst()->deleteJson("/api/v1/attachments/{$attachmentId}")->assertNotFound();
        $inFirst()->postJson('/api/v1/bill-shares', ['attachment_id' => $attachmentId])->assertUnprocessable();
        $inFirst()->post('/api/v1/attachments', ['type' => $type, 'id' => $recordId, 'file' => $this->pdf()])->assertNotFound();

        $this->actingAs($this->firstAdmin, 'sanctum')->forCompany($this->secondCompany)
            ->getJson("/api/v1/attachments/{$attachmentId}/view")
            ->assertForbidden();

        $this->assertSame(['foreign.pdf'], Storage::disk('local')->allFiles());
        $this->assertSame(0, Attachment::count());

        $response = $this->actingAs($this->secondAdmin, 'sanctum')->forCompany($this->secondCompany)
            ->get("/api/v1/attachments/{$attachmentId}/view")
            ->assertOk();
        $this->assertSame('foreign books', $response->streamedContent());
    }

    /**
     * @return array<string, array{string, class-string}>
     */
    public static function attachableTypes(): array
    {
        $types = (new ReflectionClassConstant(AttachmentController::class, 'ALLOWED_TYPES'))->getValue();

        return collect($types)->map(fn (string $class, string $type): array => [$type, $class])->all();
    }

    public function test_a_share_and_its_public_link_are_saved_and_deleted_together(): void
    {
        $shared = $this->shareBill($this->firstAdmin);
        $link = BillShareLink::findOrFail(BillShareLink::hashToken($shared['share']['share_token']));
        $this->assertSame($this->firstCompany->id, $link->company_id);

        // A bill that cannot be reached from its link must not count as shared.
        BillShareLink::creating(fn () => throw new RuntimeException('The link cannot be saved.'));
        $this->actingAs($this->firstAdmin, 'sanctum')
            ->postJson('/api/v1/bill-shares', ['attachment_id' => $shared['attachment']['id']])
            ->assertServerError();
        $this->assertSame([null], BillShare::pluck('revoked_at')->all());
        BillShareLink::flushEventListeners();

        // A deletion that fails must leave the file, because only the records can be brought back.
        Attachment::deleting(fn () => throw new RuntimeException('The record cannot be deleted.'));
        $this->actingAs($this->firstAdmin, 'sanctum')->deleteJson("/api/v1/attachments/{$shared['attachment']['id']}")->assertServerError();
        $this->assertModelExists($link);
        Storage::disk('local')->assertExists($shared['attachment']['path']);
        Attachment::flushEventListeners();

        $this->inCompany($this->firstCompany, fn () => rescue(fn () => DB::transaction(function () use ($shared): void {
            app(AttachmentStorage::class)->delete(Attachment::findOrFail($shared['attachment']['id']));

            throw new RuntimeException('Something after the deletion fails.');
        }), report: false));
        $this->assertModelExists($link);
        Storage::disk('local')->assertExists($shared['attachment']['path']);

        $inSecond = $this->shareBill($this->secondAdmin);
        $this->actingAs($this->firstAdmin, 'sanctum')->deleteJson("/api/v1/attachments/{$shared['attachment']['id']}")->assertOk();
        $this->assertSame([$this->secondCompany->id], BillShareLink::pluck('company_id')->all());

        $this->actingAs($this->secondAdmin, 'sanctum')->deleteJson("/api/v1/shared-bills/{$inSecond['shared_bill']['id']}")->assertOk();
        $this->assertSame(0, BillShareLink::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_public_link_opens_the_company_that_shared_the_bill_and_no_other(): void
    {
        $this->settings($this->firstCompany, ['company_name' => 'First Traders']);
        $this->settings($this->secondCompany, ['company_name' => 'Second Traders', 'legal_name' => 'Second Traders Pvt. Ltd.']);
        $shared = $this->shareBill($this->secondAdmin, content: 'the second bill');
        $url = "/api/v1/public/bill-shares/{$shared['share']['share_token']}";

        $this->visitAsStranger()->forCompany($this->firstCompany);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.company_name', 'Second Traders')
            ->assertJsonPath('data.company_legal_name', 'Second Traders Pvt. Ltd.');
        $unlocked = $this->postJson("{$url}/unlock", ['password' => $shared['plain_password']])->assertOk();
        $this->assertNull($this->context()->current());

        foreach (["{$url}/stream", "{$url}/stream?signature=x", $unlocked->json('data.view_url').'&download=1'] as $withoutSignature) {
            $this->get($withoutSignature)->assertForbidden();
        }

        foreach (['view_url', 'download_url'] as $link) {
            $this->assertSame('the second bill', $this->get($unlocked->json("data.{$link}"))->assertOk()->streamedContent());
        }

        $this->inCompany($this->secondCompany, function (): void {
            $this->assertSame([1, 1], [BillShare::value('view_count'), BillShare::value('download_count')]);
            $this->assertTrue(AuditLog::where('event', 'bill_share.viewed')->exists());
        });
        $this->inCompany($this->firstCompany, fn () => $this->assertFalse(AuditLog::where('event', 'bill_share.viewed')->exists()));
    }

    /**
     * A streamed file is sent after the request was handled, when no company is selected any more.
     */
    public function test_sending_a_file_needs_neither_a_company_nor_the_database(): void
    {
        $shared = $this->shareBill($this->firstAdmin, content: 'all pages of the bill');
        $this->context()->forget();
        $signedIn = fn (string $action) => $this->actingAs($this->firstAdmin, 'sanctum')->get("/api/v1/attachments/{$shared['attachment']['id']}/{$action}");
        $responses = [$signedIn('view'), $signedIn('download')];

        $this->visitAsStranger();
        $unlocked = $this->postJson("/api/v1/public/bill-shares/{$shared['share']['share_token']}/unlock", ['password' => $shared['plain_password']]);
        $responses[] = $this->get($unlocked->json('data.view_url'));
        $responses[] = $this->get($unlocked->json('data.download_url'));

        $this->assertNull($this->context()->current());
        DB::enableQueryLog();

        foreach ($responses as $response) {
            $this->assertSame('all pages of the bill', $response->assertOk()->streamedContent());
        }

        $this->assertSame([], DB::getQueryLog());
    }

    public function test_links_of_an_inactive_company_answer_exactly_like_unknown_ones(): void
    {
        config(['app.debug' => false]);
        $shared = $this->shareBill($this->secondAdmin);
        $token = $shared['share']['share_token'];
        $signed = fn (string $token): string => URL::temporarySignedRoute('public.bill-shares.stream', now()->addMinutes(15), ['token' => $token]);
        $answers = fn (string $token): array => array_map(
            fn (TestResponse $response): array => [$response->getStatusCode(), $response->getContent()],
            [
                $this->getJson("/api/v1/public/bill-shares/{$token}"),
                $this->postJson("/api/v1/public/bill-shares/{$token}/request-otp"),
                $this->postJson("/api/v1/public/bill-shares/{$token}/unlock", ['password' => $shared['plain_password']]),
                $this->getJson($signed($token)),
            ],
        );

        $this->visitAsStranger();
        $this->assertSame([200, 422, 200, 200], array_column($answers($token), 0));

        $this->secondCompany->update(['is_active' => false]);

        $unknown = $answers(Str::random(40));
        $this->assertSame([404, 404, 404, 404], array_column($unknown, 0));
        $this->assertSame($unknown, $answers($token));
        $this->assertSame($unknown, $answers(Str::upper($token)));

        // Links that do not exist share one limit. A limit of its own would give the inactive company away.
        foreach (range(1, 27) as $ignored) {
            $this->getJson('/api/v1/public/bill-shares/'.Str::random(40));
        }
        $this->getJson("/api/v1/public/bill-shares/{$token}")->assertTooManyRequests();
    }

    public function test_opening_one_link_often_does_not_block_other_links_or_other_visitors(): void
    {
        $this->assertFalse($this->app->resolved(RateLimiter::class), 'Starting the application must not open the database.');
        config(['cache.default' => 'database']);
        [$busy, $other] = [$this->shareBill($this->firstAdmin), $this->shareBill($this->secondAdmin)];
        $askForCode = fn (array $shared, string $address) => $this->withServerVariables(['REMOTE_ADDR' => $address])
            ->postJson("/api/v1/public/bill-shares/{$shared['share']['share_token']}/request-otp");

        $this->visitAsStranger();

        foreach (range(1, 5) as $ignored) {
            $askForCode($busy, '203.0.113.5')->assertUnprocessable();
        }

        $askForCode($busy, '203.0.113.5')->assertTooManyRequests();
        $askForCode($busy, '203.0.113.6')->assertUnprocessable();
        $askForCode($other, '203.0.113.5')->assertUnprocessable();
        $this->getJson("/api/v1/public/bill-shares/{$busy['share']['share_token']}")->assertOk();

        $signed = URL::temporarySignedRoute('public.bill-shares.stream', now()->addMinutes(15), ['token' => $busy['share']['share_token']]);

        foreach (range(1, 30) as $ignored) {
            $this->get($signed)->assertOk();
        }

        $this->get($signed)->assertTooManyRequests();
    }

    public function test_the_address_of_a_visitor_is_taken_from_a_proxy_only_when_that_proxy_is_trusted(): void
    {
        $shared = $this->shareBill($this->firstAdmin);
        $addressBehind = function (string $trusted) use ($shared): ?string {
            $_SERVER['TRUSTED_PROXIES'] = $trusted;
            config(['trustedproxy' => require config_path('trustedproxy.php')]);
            unset($_SERVER['TRUSTED_PROXIES']);

            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.7'])
                ->postJson("/api/v1/public/bill-shares/{$shared['share']['share_token']}/unlock", ['password' => $shared['plain_password']], ['X-Forwarded-For' => '203.0.113.9'])
                ->assertOk();

            return $this->inCompany($this->firstCompany, fn () => BillShare::value('last_viewed_ip'));
        };

        $this->visitAsStranger();
        $this->assertSame('10.0.0.7', $addressBehind(''));
        $this->assertSame('10.0.0.7', $addressBehind('10.9.9.9'));
        $this->assertSame('203.0.113.9', $addressBehind('10.9.9.9, 10.0.0.7'));
        $this->assertSame('203.0.113.9', $addressBehind('*'));
    }

    public function test_private_files_have_no_address_of_their_own(): void
    {
        $this->assertFalse(Route::has('storage.local'));
        $this->assertFalse(Route::has('storage.local.upload'));
    }

    public function test_bill_emails_come_from_the_company_and_leave_at_once(): void
    {
        config(['mail.from' => ['address' => 'server@example.com', 'name' => 'Server name'], 'queue.default' => 'database']);
        $this->settings($this->firstCompany, ['company_name' => 'First Traders', 'email' => 'office@first.example']);
        $this->secondCompany->update(['name' => 'Second Without Settings']);

        $this->shareBill($this->firstAdmin, ['recipient_email' => 'client@example.com', 'send_email' => true]);
        $withCode = $this->shareBill($this->secondAdmin, ['recipient_email' => 'client@example.com', 'send_email' => true, 'require_email_otp' => true]);
        $this->visitAsStranger()->postJson("/api/v1/public/bill-shares/{$withCode['share']['share_token']}/request-otp")->assertOk();

        $emails = $this->sentEmails();
        $this->assertSame(
            ['"First Traders" <server@example.com>', '"Second Without Settings" <server@example.com>', '"Second Without Settings" <server@example.com>'],
            array_map(fn (Email $email): string => $email->getFrom()[0]->toString(), $emails),
        );
        $this->assertSame(
            [['office@first.example'], [], []],
            array_map(fn (Email $email): array => array_map(fn ($address): string => $address->getAddress(), $email->getReplyTo()), $emails),
        );

        foreach ($emails as $email) {
            $this->assertStringNotContainsStringIgnoringCase('enova', $email->toString().$email->getHtmlBody());
        }

        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_pages_for_visitors_do_not_name_a_company_this_server_was_written_for(): void
    {
        config(['app.name' => 'Our Books']);
        $shared = $this->shareBill($this->firstAdmin);

        $this->visitAsStranger()->withoutVite()->get("/shared-bill/{$shared['share']['share_token']}")
            ->assertOk()
            ->assertSee('<title>Our Books</title>', false);
        $this->getJson("/api/v1/public/bill-shares/{$shared['share']['share_token']}")
            ->assertJsonPath('data.company_name', $this->firstCompany->name)
            ->assertJsonPath('data.company_legal_name', $this->firstCompany->name);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function shareBill(User $admin, array $data = [], string $content = 'a bill'): array
    {
        $response = $this->actingAs($admin, 'sanctum')->post('/api/v1/shared-bills', [
            'title' => 'Yearly support',
            'recipient_name' => 'A client',
            'share_immediately' => true,
            'file' => $this->pdf($content),
            ...$data,
        ])->assertCreated();

        return $response->json('data');
    }

    private function pdf(string $content = 'a page'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('bill.pdf', $content)->mimeType('application/pdf');
    }

    private function visitAsStranger(): static
    {
        $this->app['auth']->forgetGuards();
        $this->context()->forget();

        return $this;
    }

    private function context(): CompanyContext
    {
        return $this->app->make(CompanyContext::class);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function settings(Company $company, array $settings): void
    {
        $this->inCompany($company, fn () => CompanySetting::create(['legal_name' => $settings['company_name'], ...$settings]));
    }

    /**
     * @return list<Email>
     */
    private function sentEmails(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn ($sent): Email => $sent->getOriginalMessage())
            ->values()
            ->all();
    }

    private function attachmentOf(string $type, int $recordId, string $path): int
    {
        return Attachment::create([
            'attachable_type' => self::attachableTypes()[$type][1],
            'attachable_id' => $recordId,
            'file_name' => 'document.pdf',
            'disk' => 'local',
            'path' => $path,
            'mime_type' => 'application/pdf',
            'size_bytes' => 10,
            'created_at' => now(),
        ])->id;
    }

    /**
     * Any record of the kind will do, so only the columns without a default are filled.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function recordOf(string $modelClass): int
    {
        $table = (new $modelClass)->getTable();
        $values = collect(Schema::getColumns($table))
            ->reject(fn (array $column): bool => $column['nullable'] || $column['default'] !== null || $column['auto_increment'] || $column['name'] === 'company_id')
            ->mapWithKeys(fn (array $column): array => [$column['name'] => match ($column['type_name']) {
                'date', 'datetime', 'timestamp' => '2026-12-01',
                'json', 'longtext' => '[]',
                'char', 'varchar', 'text' => 'x',
                default => 1,
            }]);

        return Schema::withoutForeignKeyConstraints(fn (): int => DB::table($table)->insertGetId($values->all()));
    }
}

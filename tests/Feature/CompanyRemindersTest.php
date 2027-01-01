<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\IrdReminderLog;
use App\Models\User;
use App\Services\FiscalYearService;
use App\Support\BikramSambatCalendar;
use App\Support\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\PendingCommand;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class CompanyRemindersTest extends TestCase
{
    use RefreshDatabase;

    private string $reminderDay;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://books.example', 'mail.from' => ['address' => 'server@example.com', 'name' => 'Server name']]);

        $this->reminderDay = BikramSambatCalendar::bsToAd(2083, 8, 15);
        $this->prepareBooks($this->firstCompany, ['company_name' => 'First Traders', 'email' => 'office@first.example']);
        $this->prepareBooks($this->secondCompany, ['company_name' => 'Second Traders']);
        $this->createMember($this->firstCompany, 'admin', ['email' => 'admin@first.example']);
        $this->createMember($this->secondCompany, 'accountant', ['email' => 'accountant@second.example']);

        // Scheduled work starts without a company.
        $this->app->make(CompanyContext::class)->forget();
    }

    public function test_each_active_company_is_reminded_once_about_its_own_books(): void
    {
        $inactive = Company::factory()->inactive()->create();
        $this->prepareBooks($inactive, ['company_name' => 'Closed Traders']);
        $this->createMember($inactive, 'admin', ['email' => 'admin@closed.example']);

        $this->sendReminders()->assertExitCode(Command::SUCCESS);

        $emails = $this->sentEmails();
        $this->assertSame([['admin@first.example'], ['accountant@second.example']], array_column($emails, 'to'));
        $this->assertSame(['"First Traders" <server@example.com>', '"Second Traders" <server@example.com>'], array_column($emails, 'from'));
        $this->assertSame([['office@first.example'], []], array_column($emails, 'replyTo'));

        foreach ([$this->firstCompany, $this->secondCompany] as $index => $company) {
            $this->assertStringContainsString("https://books.example/ird-filing?company={$company->ulid}\"", $emails[$index]['body']);
            $this->assertStringNotContainsStringIgnoringCase('enova', $emails[$index]['body']);
        }

        $this->sendReminders()->assertExitCode(Command::SUCCESS);

        $this->assertCount(2, $this->sentEmails());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNull($this->app->make(CompanyContext::class)->current());
    }

    public function test_only_active_members_with_the_right_role_in_that_company_are_reminded(): void
    {
        $this->createMember($this->firstCompany, 'viewer', ['email' => 'viewer@first.example']);
        $this->createMember($this->firstCompany, 'admin', ['email' => 'switched-off@first.example', 'is_active' => false]);

        $former = $this->createMember($this->firstCompany, 'admin', ['email' => 'former@first.example']);
        $former->memberships()->update(['is_active' => false]);
        $this->joinCompany($former, $this->secondCompany);

        $withoutMembership = User::factory()->create(['email' => 'stranger@example.com']);
        $this->inCompany($this->firstCompany, fn () => $withoutMembership->roles()->attach(DB::table('roles')->where('slug', 'admin')->value('id')));

        $this->sendReminders()->assertExitCode(Command::SUCCESS);

        $this->assertSame([['admin@first.example'], ['accountant@second.example']], array_column($this->sentEmails(), 'to'));
    }

    public function test_a_failure_in_one_company_does_not_stop_the_others(): void
    {
        Exceptions::fake();
        $context = $this->app->make(CompanyContext::class);
        IrdReminderLog::creating(fn () => $context->current()->is($this->firstCompany) ? throw new RuntimeException('The disk is full.') : null);

        $this->sendReminders()
            ->expectsOutputToContain("First Test Company ({$this->firstCompany->ulid}): [failed] The disk is full.")
            ->expectsOutputToContain("Second Test Company ({$this->secondCompany->ulid}): [sent]")
            ->assertExitCode(Command::FAILURE);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The disk is full.');
        $this->assertSame(['sent'], $this->inCompany($this->secondCompany, fn () => IrdReminderLog::pluck('status')->all()));
    }

    public function test_the_only_scheduled_work_runs_inside_the_cron_request(): void
    {
        config(['cache.default' => 'database']);
        $this->travelTo(CarbonImmutable::parse("{$this->reminderDay} 08:30", 'Asia/Kathmandu'));
        $this->artisan('schedule:run')->assertExitCode(Command::SUCCESS);

        $this->assertCount(2, $this->sentEmails());

        // Shared hosts often switch off proc_open, which every other kind of scheduled event needs.
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $this->assertInstanceOf(CallbackEvent::class, $event);
            $this->assertLessThanOrEqual(60, $event->expiresAt);
        }
    }

    private function sendReminders(): PendingCommand
    {
        return $this->artisan('ird:send-filing-reminders', ['--date' => $this->reminderDay]);
    }

    /**
     * Opens the fiscal year, so the VAT return of the previous month is due.
     *
     * @param  array<string, mixed>  $settings
     */
    private function prepareBooks(Company $company, array $settings): void
    {
        $this->inCompany($company, function () use ($settings): void {
            CompanySetting::create(['legal_name' => $settings['company_name'], ...$settings]);
            $this->app->make(FiscalYearService::class)->createFiscalYear(2083, true);
        });
    }

    /**
     * @return list<array{to: list<string>, from: string, replyTo: list<string>, body: string}>
     */
    private function sentEmails(): array
    {
        $addresses = fn (array $list): array => array_map(fn (Address $address): string => $address->getAddress(), $list);

        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn ($sent): Email => $sent->getOriginalMessage())
            ->map(fn (Email $email): array => [
                'to' => $addresses($email->getTo()),
                'from' => $email->getFrom()[0]->toString(),
                'replyTo' => $addresses($email->getReplyTo()),
                'body' => $email->getHtmlBody(),
            ])
            ->values()
            ->all();
    }
}

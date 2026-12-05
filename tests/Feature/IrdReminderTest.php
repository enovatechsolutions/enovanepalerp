<?php

namespace Tests\Feature;

use App\Mail\IrdFilingReminderMail;
use App\Models\CompanySetting;
use App\Models\IrdReminderLog;
use App\Models\User;
use App\Services\IrdReminderService;
use App\Support\BikramSambatCalendar;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class IrdReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_scheduled_reminders_fire_only_on_bs_15th_and_20th_with_deduplication(): void
    {
        Mail::fake();

        $admin = User::where('email', 'admin@enovatech.com.np')->firstOrFail();
        $accountant = User::where('email', 'accounts@enovatech.com.np')->firstOrFail();

        $settings = CompanySetting::current();
        $settings->update([
            'ird_reminders_enabled' => true,
            'ird_reminder_bs_days' => [15, 20],
            'ird_reminder_notify_roles' => true,
            'ird_reminder_emails' => "ca@firm.com.np\n{$accountant->email}",
        ]);

        $service = app(IrdReminderService::class);

        $mangsir19Ad = BikramSambatCalendar::bsToAd(2083, 8, 19);
        $mangsir15Ad = BikramSambatCalendar::bsToAd(2083, 8, 15);
        $mangsir20Ad = BikramSambatCalendar::bsToAd(2083, 8, 20);

        // Day 19 should skip without sending mail
        $res19 = $service->processReminders($mangsir19Ad);
        $this->assertSame('skipped', $res19['action']);
        Mail::assertNothingSent();

        // Mangsir 15 (2083-08-15) -> reminds for Kartik (2083-07) due Mangsir 25 (10 days left)
        $res15 = $service->processReminders($mangsir15Ad);
        $this->assertSame('sent', $res15['action']);
        $this->assertSame('2083-07', $res15['summary']['due_period_code']);
        $this->assertSame('2083-08-25', $res15['summary']['due_date_bs']);
        $this->assertSame(10, $res15['summary']['days_remaining']);

        Mail::assertSent(IrdFilingReminderMail::class, function (IrdFilingReminderMail $mail) use ($admin, $accountant) {
            return $mail->hasTo($admin->email)
                && $mail->hasTo($accountant->email)
                && $mail->hasTo('ca@firm.com.np');
        });

        // Running again on Mangsir 15 must NOT send duplicate mail
        $res15Again = $service->processReminders($mangsir15Ad);
        $this->assertSame('skipped', $res15Again['action']);
        Mail::assertSentCount(1);

        // Mangsir 20 (2083-08-20) -> sends 2nd reminder (5 days left)
        $res20 = $service->processReminders($mangsir20Ad);
        $this->assertSame('sent', $res20['action']);
        $this->assertSame(5, $res20['summary']['days_remaining']);
        Mail::assertSentCount(2);

        // Verify recipients list was deduplicated (3 unique emails, not 4)
        $log = IrdReminderLog::orderByDesc('id')->firstOrFail();
        $this->assertCount(3, $log->recipient_emails);
    }

    public function test_manual_send_and_company_settings_endpoints_work(): void
    {
        Mail::fake();
        $admin = User::where('email', 'admin@enovatech.com.np')->firstOrFail();
        $settings = CompanySetting::current();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/company-settings', [
                'company_name' => $settings->company_name,
                'legal_name' => $settings->legal_name,
                'city' => $settings->city,
                'province' => $settings->province,
                'country' => $settings->country,
                'vat_filing_frequency' => $settings->vat_filing_frequency,
                'default_vat_rate' => $settings->default_vat_rate,
                'quotation_prefix' => $settings->quotation_prefix,
                'sales_invoice_prefix' => $settings->sales_invoice_prefix,
                'purchase_invoice_prefix' => $settings->purchase_invoice_prefix,
                'credit_note_prefix' => $settings->credit_note_prefix,
                'debit_note_prefix' => $settings->debit_note_prefix,
                'payment_prefix' => $settings->payment_prefix,
                'journal_entry_prefix' => $settings->journal_entry_prefix,
                'ird_reminders_enabled' => true,
                'ird_reminder_bs_days' => [15, 20],
                'ird_reminder_notify_roles' => true,
                'ird_reminder_emails' => 'tax@auditfirm.com.np',
            ])
            ->assertOk()
            ->assertJsonPath('data.ird_reminder_emails', 'tax@auditfirm.com.np');

        $mangsir19Ad = BikramSambatCalendar::bsToAd(2083, 8, 19);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/ird-reminders?date={$mangsir19Ad}")
            ->assertOk()
            ->assertJsonPath('data.preview_summary.due_period_code', '2083-07')
            ->assertJsonCount(3, 'data.resolved_recipients');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/ird-reminders/send-now', [
                'date' => $mangsir19Ad,
                'override_emails' => 'owner@enovatech.com.np',
            ])
            ->assertOk()
            ->assertJsonPath('action', 'sent');

        Mail::assertSent(IrdFilingReminderMail::class, fn (IrdFilingReminderMail $m) => $m->hasTo('owner@enovatech.com.np'));
    }
}

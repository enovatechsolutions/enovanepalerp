<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_settings', function (Blueprint $table) {
            $table->boolean('ird_reminders_enabled')->default(true)->after('ird_compliance_disclaimer');
            $table->json('ird_reminder_bs_days')->nullable()->after('ird_reminders_enabled');
            $table->boolean('ird_reminder_notify_roles')->default(true)->after('ird_reminder_bs_days');
            $table->text('ird_reminder_emails')->nullable()->after('ird_reminder_notify_roles');
        });

        Schema::create('ird_reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->string('reminder_type', 40)->default('monthly_25th')->index(); // monthly_25th, manual_test
            $table->string('bs_period', 10)->index(); // Return period e.g. 2083-07 (Kartik) due on Mangsir 25
            $table->string('bs_trigger_date', 10)->index(); // BS date when sent e.g. 2083-08-15 or 2083-08-20
            $table->unsignedTinyInteger('bs_day')->index(); // 15, 20, etc.
            $table->date('sent_date')->index();
            $table->json('recipient_emails');
            $table->json('summary_snapshot')->nullable();
            $table->string('status', 20)->default('sent')->index(); // sent, skipped, failed
            $table->text('error_message')->nullable();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ird_reminder_logs');

        Schema::table('company_settings', function (Blueprint $table) {
            $table->dropColumn([
                'ird_reminders_enabled',
                'ird_reminder_bs_days',
                'ird_reminder_notify_roles',
                'ird_reminder_emails',
            ]);
        });
    }
};

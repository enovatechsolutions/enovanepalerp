<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_bills', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 255);
            $table->string('reference_no', 80)->nullable();
            $table->date('bill_date')->nullable();
            $table->string('bs_date', 20)->nullable();
            $table->string('bs_period', 10)->nullable()->index();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->string('recipient_name', 255);
            $table->string('recipient_email', 255)->nullable();
            $table->decimal('amount_npr', 18, 4)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('bill_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attachment_id')->constrained('attachments')->cascadeOnDelete();
            $table->foreignId('sales_invoice_id')->nullable()->constrained('sales_invoices')->nullOnDelete();
            $table->foreignId('shared_bill_id')->nullable()->constrained('shared_bills')->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->string('recipient_name', 255)->nullable();
            $table->string('recipient_email', 255)->nullable();
            $table->string('share_token', 64)->unique();
            $table->string('password_hash', 255);
            $table->boolean('require_email_otp')->default(false);
            $table->string('otp_code_hash', 255)->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->unsignedInteger('view_count')->default(0);
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('last_viewed_at')->nullable();
            $table->string('last_viewed_ip', 45)->nullable();
            $table->foreignId('shared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_shares');
        Schema::dropIfExists('shared_bills');
    }
};

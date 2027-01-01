<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vat_returns', function (Blueprint $table) {
            $table->string('ird_submission_no', 80)->nullable()->after('notes');
            $table->string('payment_voucher_no', 80)->nullable()->after('ird_submission_no');
            $table->date('payment_date')->nullable()->after('payment_voucher_no');
            $table->foreignId('bank_account_id')->nullable()->after('payment_date')->constrained('bank_accounts')->nullOnDelete();
            $table->foreignId('settlement_journal_entry_id')->nullable()->after('bank_account_id')->constrained('journal_entries')->nullOnDelete();
            $table->string('settlement_status', 20)->default('unpaid')->after('settlement_journal_entry_id')->index();
        });

        Schema::create('advance_tax_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->cascadeOnDelete();
            $table->unsignedTinyInteger('installment_number'); // 1, 2, 3
            $table->string('installment_label', 80); // 1st (Poush End - 40%), etc.
            $table->string('due_bs_period', 10);
            $table->date('due_date')->nullable();
            $table->decimal('estimated_annual_profit_npr', 18, 4)->default(0);
            $table->decimal('tax_rate_percent', 8, 4)->default(25.0000);
            $table->decimal('estimated_annual_tax_npr', 18, 4)->default(0);
            $table->decimal('cumulative_target_percent', 8, 4); // 40, 70, 100
            $table->decimal('cumulative_target_amount_npr', 18, 4)->default(0);
            $table->decimal('paid_amount_npr', 18, 4)->default(0);
            $table->date('payment_date')->nullable();
            $table->string('voucher_no', 80)->nullable();
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('status', 20)->default('pending')->index(); // pending, paid
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'installment_number'], 'advance_tax_installments_year_number_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advance_tax_installments');

        Schema::table('vat_returns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('settlement_journal_entry_id');
            $table->dropConstrainedForeignId('bank_account_id');
            $table->dropColumn([
                'ird_submission_no',
                'payment_voucher_no',
                'payment_date',
                'settlement_status',
            ]);
        });
    }
};

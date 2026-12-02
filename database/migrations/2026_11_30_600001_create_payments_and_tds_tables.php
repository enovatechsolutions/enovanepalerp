<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('payment_number', 40)->unique();
            $table->string('direction', 20)->index(); // receipt, disbursement
            $table->foreignId('client_id')->nullable()->constrained('clients')->restrictOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->date('payment_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('vat_period', 10)->index();
            $table->string('payment_method', 30)->default('bank_transfer'); // bank_transfer, cheque, cash, connectips, wire
            $table->string('reference_no', 100)->nullable();
            $table->string('currency_code', 3)->default('NPR');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('gross_settled_amount', 18, 4)->default(0);
            $table->decimal('tds_amount', 18, 4)->default(0);
            $table->decimal('net_cash_amount', 18, 4)->default(0);
            $table->decimal('base_net_cash_npr', 18, 4)->default(0);
            $table->decimal('base_tds_npr', 18, 4)->default(0);
            $table->decimal('fx_gain_loss_npr', 18, 4)->default(0);
            $table->string('status', 20)->default('posted')->index(); // posted, reversed
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->string('allocatable_type', 120);
            $table->unsignedBigInteger('allocatable_id');
            $table->decimal('cash_allocated_amount', 18, 4)->default(0);
            $table->decimal('tds_allocated_amount', 18, 4)->default(0);
            $table->decimal('total_settled_amount', 18, 4)->default(0);
            $table->decimal('base_settled_at_doc_rate_npr', 18, 4)->default(0);
            $table->decimal('fx_gain_loss_npr', 18, 4)->default(0);
            $table->timestamps();

            $table->index(['allocatable_type', 'allocatable_id']);
        });

        Schema::create('tds_entries', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 20)->index(); // payable, receivable
            $table->string('party_type', 120);
            $table->unsignedBigInteger('party_id');
            $table->string('source_type', 120);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('tds_category_id')->nullable()->constrained('tds_categories')->nullOnDelete();
            $table->decimal('tds_rate_snapshot', 8, 4)->default(0);
            $table->decimal('taxable_base_npr', 18, 4)->default(0);
            $table->decimal('tds_amount_npr', 18, 4)->default(0);
            $table->date('transaction_date')->index();
            $table->string('bs_date', 10);
            $table->string('bs_period', 10)->index();
            $table->string('status', 20)->default('pending')->index(); // pending, settled, verified, reversed
            $table->string('certificate_or_voucher_no', 100)->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('settlement_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamps();

            $table->index(['party_type', 'party_id']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tds_entries');
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
    }
};

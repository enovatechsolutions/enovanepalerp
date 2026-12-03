<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->string('statement_number', 40)->unique();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->nullable()->constrained('fiscal_periods')->nullOnDelete();
            $table->date('from_date')->index();
            $table->date('to_date')->index();
            $table->string('from_bs_date', 10);
            $table->string('to_bs_date', 10);
            $table->decimal('opening_balance', 18, 4)->default(0);
            $table->decimal('closing_balance', 18, 4)->default(0);
            $table->string('status', 20)->default('open')->index(); // open, reconciled
            $table->timestamp('reconciled_at')->nullable();
            $table->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_statement_id')->constrained('bank_statements')->cascadeOnDelete();
            $table->unsignedInteger('line_number');
            $table->date('transaction_date')->index();
            $table->string('bs_date', 10);
            $table->string('reference_no', 100)->nullable();
            $table->string('description', 300);
            $table->decimal('debit_amount', 18, 4)->default(0); // Bank withdrawal / money out
            $table->decimal('credit_amount', 18, 4)->default(0); // Bank deposit / money in
            $table->decimal('running_balance', 18, 4)->nullable();
            $table->string('match_status', 20)->default('unmatched')->index(); // unmatched, matched, adjusted, ignored
            $table->foreignId('matched_journal_line_id')->nullable()->constrained('journal_entry_lines')->nullOnDelete();
            $table->timestamp('matched_at')->nullable();
            $table->foreignId('matched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('explanation', 300)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
    }
};

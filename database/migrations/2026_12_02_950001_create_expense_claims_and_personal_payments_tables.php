<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_claims', function (Blueprint $table) {
            $table->id();
            $table->string('claim_number', 40)->unique();
            $table->string('claim_type', 40)->index(); // employee_reimbursement, director_personal_payment
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('claimant_name', 150);
            $table->string('claimant_pan', 30)->nullable();
            $table->date('claim_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('vat_period', 10)->index();
            $table->string('title', 250);

            // For director_personal_payment IRD source-of-funds audit trail
            $table->string('director_fund_source', 40)->nullable(); // personal_bank_transfer, personal_card_or_wallet, personal_cash
            $table->string('director_payment_ref', 100)->nullable();

            $table->decimal('taxable_amount_npr', 18, 4)->default(0);
            $table->decimal('exempt_amount_npr', 18, 4)->default(0);
            $table->decimal('input_vat_total_npr', 18, 4)->default(0);
            $table->decimal('claimable_vat_amount_npr', 18, 4)->default(0);
            $table->decimal('non_claimable_vat_amount_npr', 18, 4)->default(0);
            $table->decimal('tds_amount_npr', 18, 4)->default(0);
            $table->decimal('gross_amount_npr', 18, 4)->default(0);
            $table->decimal('net_reimbursable_npr', 18, 4)->default(0);
            $table->decimal('settled_amount_npr', 18, 4)->default(0);

            $table->string('status', 30)->default('draft')->index(); // draft, approved, partially_settled, settled, reversed
            $table->boolean('has_ird_warnings')->default(false)->index();
            $table->json('ird_compliance_summary')->nullable();

            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('expense_claim_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_claim_id')->constrained('expense_claims')->cascadeOnDelete();
            $table->date('expense_date')->index();
            $table->string('bs_date', 10);
            $table->string('vat_period', 10)->index();
            $table->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('vendor_name', 150);
            $table->string('vendor_pan', 30)->nullable();
            $table->string('vendor_invoice_no', 80)->nullable();
            $table->string('invoice_type', 30)->default('pan_bill'); // full_tax_invoice, abbreviated_tax_invoice, pan_bill, no_bill
            $table->boolean('buyer_pan_matches_company')->default(true);
            $table->string('payment_method_by_claimant', 30)->default('bank_transfer'); // bank_transfer, card_wallet, cheque, cash
            $table->string('cash_exception_reason', 60)->nullable();
            $table->boolean('is_personal_expense')->default(false);
            $table->string('description', 300);

            $table->decimal('subtotal_npr', 18, 4)->default(0);
            $table->foreignId('tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->decimal('tax_rate_snapshot', 8, 4)->default(0);
            $table->decimal('vat_amount_npr', 18, 4)->default(0);
            $table->string('vat_claimability', 20)->default('none'); // full, partial, none
            $table->decimal('claimable_ratio_snapshot', 5, 4)->default('0.0000');
            $table->decimal('claimable_vat_npr', 18, 4)->default(0);
            $table->decimal('non_claimable_vat_npr', 18, 4)->default(0);

            $table->foreignId('tds_category_id')->nullable()->constrained('tds_categories')->nullOnDelete();
            $table->decimal('tds_rate_snapshot', 8, 4)->default(0);
            $table->decimal('tds_amount_npr', 18, 4)->default(0);

            $table->decimal('gross_amount_npr', 18, 4)->default(0);
            $table->decimal('net_reimbursable_npr', 18, 4)->default(0);
            $table->boolean('is_tax_deductible')->default(true)->index();
            $table->json('ird_flags')->nullable();
            $table->timestamps();
        });

        Schema::create('expense_claim_settlements', function (Blueprint $table) {
            $table->id();
            $table->string('settlement_number', 40)->unique();
            $table->foreignId('expense_claim_id')->constrained('expense_claims')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->date('settlement_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('vat_period', 10)->index();
            $table->string('payment_method', 30)->default('bank_transfer'); // bank_transfer, cheque, connectips, cash
            $table->string('reference_no', 100)->nullable();
            $table->decimal('amount_npr', 18, 4)->default(0);
            $table->string('status', 20)->default('posted')->index(); // posted, reversed
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_claim_settlements');
        Schema::dropIfExists('expense_claim_items');
        Schema::dropIfExists('expense_claims');
    }
};

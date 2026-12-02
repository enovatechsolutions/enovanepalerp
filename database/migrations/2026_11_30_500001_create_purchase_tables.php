<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('bill_number', 40)->unique();
            $table->string('vendor_invoice_number', 80);
            $table->foreignId('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->date('bill_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('vat_period', 10)->index();
            $table->date('due_date')->nullable();
            $table->string('purchase_type', 30)->default('local'); // local, import, expense, reverse_charge_service
            $table->boolean('is_reverse_charge')->default(false);
            $table->string('customs_declaration_no', 80)->nullable();
            $table->string('currency_code', 3)->default('NPR');
            $table->decimal('exchange_rate', 18, 8)->default(1);

            $table->decimal('taxable_amount', 18, 4)->default(0);
            $table->decimal('exempt_amount', 18, 4)->default(0);
            $table->decimal('input_vat_total', 18, 4)->default(0);
            $table->decimal('claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('non_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('reverse_charge_vat_amount', 18, 4)->default(0);

            $table->foreignId('tds_category_id')->nullable()->constrained('tds_categories')->nullOnDelete();
            $table->decimal('tds_rate_snapshot', 8, 4)->default(0);
            $table->decimal('tds_amount', 18, 4)->default(0);

            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('net_payable_amount', 18, 4)->default(0);

            $table->decimal('base_taxable_amount', 18, 4)->default(0);
            $table->decimal('base_exempt_amount', 18, 4)->default(0);
            $table->decimal('base_input_vat_total', 18, 4)->default(0);
            $table->decimal('base_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('base_non_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('base_reverse_charge_vat_amount', 18, 4)->default(0);
            $table->decimal('base_tds_amount', 18, 4)->default(0);
            $table->decimal('base_grand_total', 18, 4)->default(0);
            $table->decimal('base_net_payable_amount', 18, 4)->default(0);

            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->decimal('debited_amount', 18, 4)->default(0);

            $table->string('status', 20)->default('draft')->index(); // draft, posted, reversed
            $table->string('payment_status', 20)->default('unpaid')->index(); // unpaid, partially_paid, paid
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_invoice_id')->constrained('purchase_invoices')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('description', 300);
            $table->decimal('quantity', 18, 4)->default(1);
            $table->string('unit', 40)->default('Unit');
            $table->decimal('unit_price', 18, 4);
            $table->foreignId('tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->string('tax_name_snapshot', 120);
            $table->decimal('tax_rate_snapshot', 8, 4)->default(0);
            $table->string('tax_type_snapshot', 30);

            $table->string('vat_claimability', 20)->default('full'); // full, partial, none
            $table->decimal('claimable_ratio_snapshot', 5, 4)->default('1.0000');

            $table->decimal('line_subtotal', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('non_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);

            $table->decimal('base_line_subtotal', 18, 4)->default(0);
            $table->decimal('base_tax_amount', 18, 4)->default(0);
            $table->decimal('base_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('base_non_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('base_line_total', 18, 4)->default(0);

            $table->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('debit_notes', function (Blueprint $table) {
            $table->id();
            $table->string('debit_note_number', 40)->unique();
            $table->foreignId('purchase_invoice_id')->constrained('purchase_invoices')->restrictOnDelete();
            $table->foreignId('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->date('note_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('vat_period', 10)->index();
            $table->string('reason', 300);
            $table->string('currency_code', 3)->default('NPR');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('taxable_amount', 18, 4)->default(0);
            $table->decimal('exempt_amount', 18, 4)->default(0);
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->decimal('claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('non_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('base_taxable_amount', 18, 4)->default(0);
            $table->decimal('base_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('base_non_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('base_grand_total', 18, 4)->default(0);
            $table->string('status', 20)->default('draft')->index();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('debit_note_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debit_note_id')->constrained('debit_notes')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('description', 300);
            $table->decimal('quantity', 18, 4)->default(1);
            $table->decimal('unit_price', 18, 4);
            $table->foreignId('tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->string('tax_name_snapshot', 120);
            $table->decimal('tax_rate_snapshot', 8, 4)->default(0);
            $table->string('tax_type_snapshot', 30);
            $table->string('vat_claimability', 20)->default('full');
            $table->decimal('claimable_ratio_snapshot', 5, 4)->default('1.0000');
            $table->decimal('line_subtotal', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('non_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->decimal('base_line_subtotal', 18, 4)->default(0);
            $table->decimal('base_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('base_non_claimable_vat_amount', 18, 4)->default(0);
            $table->decimal('base_line_total', 18, 4)->default(0);
            $table->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('debit_note_items');
        Schema::dropIfExists('debit_notes');
        Schema::dropIfExists('purchase_invoice_items');
        Schema::dropIfExists('purchase_invoices');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number', 40)->unique();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->date('quotation_date');
            $table->string('bs_date', 10);
            $table->date('valid_until')->nullable();
            $table->string('supply_type', 30)->default('domestic_taxable');
            $table->string('currency_code', 3)->default('NPR');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('discount_total', 18, 4)->default(0);
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('base_grand_total', 18, 4)->default(0);
            $table->string('status', 20)->default('draft')->index(); // draft, sent, accepted, rejected, converted
            $table->unsignedBigInteger('converted_invoice_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('quotation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('description', 300);
            $table->decimal('quantity', 18, 4)->default(1);
            $table->string('unit', 40)->default('Project');
            $table->decimal('unit_price', 18, 4);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->foreignId('tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->decimal('tax_rate_snapshot', 8, 4)->default(0);
            $table->string('tax_type_snapshot', 30)->default('vat_standard');
            $table->decimal('line_subtotal', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->foreignId('revenue_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 40)->unique();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('quotation_id')->nullable()->constrained('quotations')->nullOnDelete();
            $table->date('invoice_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('vat_period', 10)->index();
            $table->date('due_date')->nullable();
            $table->string('supply_type', 30)->default('domestic_taxable'); // domestic_taxable, export_zero_rated, exempt
            $table->string('currency_code', 3)->default('NPR');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('discount_total', 18, 4)->default(0);
            $table->decimal('taxable_amount', 18, 4)->default(0);
            $table->decimal('zero_rated_amount', 18, 4)->default(0);
            $table->decimal('exempt_amount', 18, 4)->default(0);
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('base_taxable_amount', 18, 4)->default(0);
            $table->decimal('base_zero_rated_amount', 18, 4)->default(0);
            $table->decimal('base_exempt_amount', 18, 4)->default(0);
            $table->decimal('base_vat_amount', 18, 4)->default(0);
            $table->decimal('base_grand_total', 18, 4)->default(0);
            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->decimal('credited_amount', 18, 4)->default(0);
            $table->decimal('tds_withheld_amount', 18, 4)->default(0);
            $table->string('status', 20)->default('draft')->index(); // draft, posted, reversed
            $table->string('payment_status', 20)->default('unpaid')->index(); // unpaid, partially_paid, paid
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('description', 300);
            $table->decimal('quantity', 18, 4)->default(1);
            $table->string('unit', 40)->default('Project');
            $table->decimal('unit_price', 18, 4);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->foreignId('tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->string('tax_name_snapshot', 120);
            $table->decimal('tax_rate_snapshot', 8, 4)->default(0);
            $table->string('tax_type_snapshot', 30);
            $table->decimal('line_subtotal', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->decimal('base_line_subtotal', 18, 4)->default(0);
            $table->decimal('base_tax_amount', 18, 4)->default(0);
            $table->decimal('base_line_total', 18, 4)->default(0);
            $table->foreignId('revenue_account_id')->constrained('accounts')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('credit_notes', function (Blueprint $table) {
            $table->id();
            $table->string('credit_note_number', 40)->unique();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices')->restrictOnDelete();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->date('note_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('vat_period', 10)->index();
            $table->string('reason', 300);
            $table->string('currency_code', 3)->default('NPR');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('taxable_amount', 18, 4)->default(0);
            $table->decimal('zero_rated_amount', 18, 4)->default(0);
            $table->decimal('exempt_amount', 18, 4)->default(0);
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('base_taxable_amount', 18, 4)->default(0);
            $table->decimal('base_vat_amount', 18, 4)->default(0);
            $table->decimal('base_grand_total', 18, 4)->default(0);
            $table->string('status', 20)->default('draft')->index(); // draft, posted, reversed
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('credit_note_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credit_note_id')->constrained('credit_notes')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('description', 300);
            $table->decimal('quantity', 18, 4)->default(1);
            $table->decimal('unit_price', 18, 4);
            $table->foreignId('tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->string('tax_name_snapshot', 120);
            $table->decimal('tax_rate_snapshot', 8, 4)->default(0);
            $table->string('tax_type_snapshot', 30);
            $table->decimal('line_subtotal', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->decimal('base_line_subtotal', 18, 4)->default(0);
            $table->decimal('base_tax_amount', 18, 4)->default(0);
            $table->decimal('base_line_total', 18, 4)->default(0);
            $table->foreignId('revenue_account_id')->constrained('accounts')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_note_items');
        Schema::dropIfExists('credit_notes');
        Schema::dropIfExists('sales_invoice_items');
        Schema::dropIfExists('sales_invoices');
        Schema::dropIfExists('quotation_items');
        Schema::dropIfExists('quotations');
    }
};

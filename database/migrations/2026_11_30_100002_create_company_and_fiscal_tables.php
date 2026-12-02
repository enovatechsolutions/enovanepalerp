<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_years', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique(); // e.g. 2083/84
            $table->string('name', 100);
            $table->unsignedSmallInteger('start_bs_year');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('start_bs_date', 10);
            $table->string('end_bs_date', 10);
            $table->boolean('is_active')->default(false);
            $table->boolean('is_closed')->default(false);
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('fiscal_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->unsignedSmallInteger('bs_year');
            $table->unsignedSmallInteger('bs_month');
            $table->string('month_name', 30);
            $table->string('period_code', 10)->unique(); // e.g. 2083-08
            $table->date('start_date');
            $table->date('end_date');
            $table->date('vat_due_date');
            $table->boolean('is_closed')->default(false);
            $table->boolean('is_vat_locked')->default(false);
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'sequence']);
        });

        Schema::create('company_settings', function (Blueprint $table) {
            $table->id();
            $table->string('company_name', 200);
            $table->string('legal_name', 200);
            $table->string('pan_number', 30)->nullable();
            $table->string('vat_number', 30)->nullable();
            $table->string('registration_number', 60)->nullable();
            $table->string('ird_office_name', 150)->nullable();
            $table->string('address_line_1', 200)->nullable();
            $table->string('address_line_2', 200)->nullable();
            $table->string('city', 100)->default('Kathmandu');
            $table->string('province', 100)->default('Bagmati');
            $table->string('country', 100)->default('Nepal');
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('website', 150)->nullable();
            $table->string('base_currency_code', 3)->default('NPR');
            $table->string('vat_filing_frequency', 30)->default('monthly'); // monthly or trimester
            $table->decimal('default_vat_rate', 8, 4)->default(13.0000);
            $table->foreignId('active_fiscal_year_id')->nullable()->constrained('fiscal_years')->nullOnDelete();
            $table->string('quotation_prefix', 20)->default('QTN');
            $table->string('sales_invoice_prefix', 20)->default('INV');
            $table->string('purchase_invoice_prefix', 20)->default('BILL');
            $table->string('credit_note_prefix', 20)->default('CN');
            $table->string('debit_note_prefix', 20)->default('DN');
            $table->string('payment_prefix', 20)->default('PAY');
            $table->string('journal_entry_prefix', 20)->default('JE');
            $table->unsignedBigInteger('ar_account_id')->nullable();
            $table->unsignedBigInteger('ap_account_id')->nullable();
            $table->unsignedBigInteger('output_vat_account_id')->nullable();
            $table->unsignedBigInteger('input_vat_account_id')->nullable();
            $table->unsignedBigInteger('reverse_charge_vat_account_id')->nullable();
            $table->unsignedBigInteger('tds_payable_account_id')->nullable();
            $table->unsignedBigInteger('tds_receivable_account_id')->nullable();
            $table->unsignedBigInteger('fx_gain_loss_account_id')->nullable();
            $table->unsignedBigInteger('retained_earnings_account_id')->nullable();
            $table->text('ird_compliance_disclaimer')->nullable();
            $table->timestamps();
        });

        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->string('code', 3)->unique();
            $table->string('name', 80);
            $table->string('symbol', 12);
            $table->unsignedSmallInteger('decimal_places')->default(2);
            $table->boolean('is_base')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->string('from_currency', 3);
            $table->string('to_currency', 3)->default('NPR');
            $table->decimal('rate', 18, 8);
            $table->date('effective_date');
            $table->string('source', 60)->default('NRB');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['from_currency', 'to_currency', 'effective_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('currencies');
        Schema::dropIfExists('company_settings');
        Schema::dropIfExists('fiscal_periods');
        Schema::dropIfExists('fiscal_years');
    }
};

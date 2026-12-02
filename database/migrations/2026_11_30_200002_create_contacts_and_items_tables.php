<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 200);
            $table->string('client_type', 30)->default('domestic_b2b'); // domestic_b2b, domestic_b2c, foreign_export
            $table->string('pan_number', 30)->nullable()->index();
            $table->string('vat_number', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('contact_person', 120)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('country', 100)->default('Nepal');
            $table->string('currency_code', 3)->default('NPR');
            $table->unsignedSmallInteger('payment_terms_days')->default(15);
            $table->foreignId('ar_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 200);
            $table->string('vendor_type', 30)->default('local_vat'); // local_vat, local_pan, non_resident, government
            $table->boolean('is_vat_registered')->default(true);
            $table->boolean('is_non_resident')->default(false);
            $table->string('pan_number', 30)->nullable()->index();
            $table->string('vat_number', 30)->nullable();
            $table->foreignId('default_tds_category_id')->nullable()->constrained('tds_categories')->nullOnDelete();
            $table->string('email', 150)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('contact_person', 120)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('country', 100)->default('Nepal');
            $table->string('currency_code', 3)->default('NPR');
            $table->unsignedSmallInteger('payment_terms_days')->default(15);
            $table->foreignId('ap_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 40)->unique();
            $table->string('name', 200);
            $table->string('item_type', 20)->default('service'); // service, product
            $table->string('unit', 40)->default('Project');
            $table->decimal('default_sale_price', 18, 4)->default(0);
            $table->decimal('default_purchase_price', 18, 4)->default(0);
            $table->foreignId('default_sales_tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->foreignId('default_purchase_tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->string('default_vat_claimability', 20)->default('full'); // full, partial, none
            $table->decimal('default_claimable_ratio', 5, 4)->default('1.0000');
            $table->foreignId('revenue_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('expense_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('items');
        Schema::dropIfExists('vendors');
        Schema::dropIfExists('clients');
    }
};

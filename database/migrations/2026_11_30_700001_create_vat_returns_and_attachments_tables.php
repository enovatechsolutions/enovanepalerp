<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vat_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->restrictOnDelete();
            $table->string('bs_period', 10)->unique();
            $table->decimal('opening_credit_npr', 18, 4)->default(0);
            $table->decimal('local_taxable_sales_npr', 18, 4)->default(0);
            $table->decimal('export_sales_npr', 18, 4)->default(0);
            $table->decimal('exempt_sales_npr', 18, 4)->default(0);
            $table->decimal('output_vat_npr', 18, 4)->default(0);
            $table->decimal('reverse_charge_output_vat_npr', 18, 4)->default(0);
            $table->decimal('sales_adjustment_vat_npr', 18, 4)->default(0);
            $table->decimal('taxable_purchases_npr', 18, 4)->default(0);
            $table->decimal('import_purchases_npr', 18, 4)->default(0);
            $table->decimal('exempt_purchases_npr', 18, 4)->default(0);
            $table->decimal('claimable_input_vat_npr', 18, 4)->default(0);
            $table->decimal('non_claimable_input_vat_npr', 18, 4)->default(0);
            $table->decimal('purchase_adjustment_vat_npr', 18, 4)->default(0);
            $table->decimal('net_vat_npr', 18, 4)->default(0); // positive = payable, negative = excess credit
            $table->decimal('closing_credit_npr', 18, 4)->default(0);
            $table->string('status', 20)->default('draft'); // draft, finalized
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalized_at')->nullable();
            $table->json('snapshot_payload')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->string('attachable_type', 150);
            $table->unsignedBigInteger('attachable_id');
            $table->string('file_name', 255);
            $table->string('disk', 40)->default('local');
            $table->string('path', 500);
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['attachable_type', 'attachable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('vat_returns');
    }
};

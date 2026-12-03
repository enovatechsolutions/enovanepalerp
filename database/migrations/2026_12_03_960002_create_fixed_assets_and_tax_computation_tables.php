<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->id();
            $table->string('asset_code', 40)->unique();
            $table->string('name', 200);
            $table->string('tax_pool', 2)->index(); // A, B, C, D, E
            $table->foreignId('asset_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('accumulated_dep_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->foreignId('purchase_invoice_id')->nullable()->constrained('purchase_invoices')->nullOnDelete();
            $table->date('acquisition_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('vat_period', 10)->index();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->decimal('cost_npr', 18, 4);
            $table->decimal('salvage_value_npr', 18, 4)->default(0);
            $table->decimal('useful_life_years', 8, 2)->default(5.00);
            $table->unsignedTinyInteger('absorption_thirds')->default(3); // 3 = 100%, 2 = 2/3, 1 = 1/3
            $table->decimal('accumulated_accounting_dep_npr', 18, 4)->default(0);
            $table->date('disposal_date')->nullable();
            $table->string('disposal_bs_date', 10)->nullable();
            $table->foreignId('disposal_fiscal_year_id')->nullable()->constrained('fiscal_years')->nullOnDelete();
            $table->decimal('disposal_proceeds_npr', 18, 4)->default(0);
            $table->string('status', 20)->default('active')->index(); // active, disposed
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('tax_pool_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->cascadeOnDelete();
            $table->string('tax_pool', 2); // A, B, C, D, E
            $table->decimal('opening_wdv_npr', 18, 4)->default(0);
            $table->decimal('unabsorbed_prior_additions_npr', 18, 4)->default(0);
            $table->decimal('repair_expense_npr', 18, 4)->default(0);
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'tax_pool']);
        });

        Schema::create('fixed_asset_depreciation_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->nullable()->constrained('fiscal_periods')->nullOnDelete();
            $table->date('entry_date');
            $table->string('bs_date', 10);
            $table->decimal('total_accounting_dep_npr', 18, 4)->default(0);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('status', 20)->default('posted'); // posted, reversed
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('corporate_tax_computations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->unique()->constrained('fiscal_years')->cascadeOnDelete();
            $table->decimal('corporate_tax_rate_percent', 8, 4)->default(25.0000);
            $table->decimal('it_export_concession_percent', 8, 4)->default(50.0000);
            $table->boolean('accelerated_depreciation_eligible')->default(false);
            $table->decimal('brought_forward_loss_npr', 18, 4)->default(0);
            $table->decimal('other_disallowed_expenses_npr', 18, 4)->default(0);
            $table->decimal('tax_exempt_income_npr', 18, 4)->default(0);
            $table->decimal('pollution_control_expense_npr', 18, 4)->default(0);
            $table->decimal('rd_expense_npr', 18, 4)->default(0);
            $table->decimal('donation_amount_npr', 18, 4)->default(0);
            $table->json('computation_snapshot')->nullable();
            $table->string('status', 20)->default('draft'); // draft, finalized
            $table->foreignId('provision_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corporate_tax_computations');
        Schema::dropIfExists('fixed_asset_depreciation_entries');
        Schema::dropIfExists('tax_pool_balances');
        Schema::dropIfExists('fixed_assets');
    }
};

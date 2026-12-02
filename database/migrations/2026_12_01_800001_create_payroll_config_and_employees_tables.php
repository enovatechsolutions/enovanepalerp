<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_tax_slabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->cascadeOnDelete();
            $table->unsignedSmallInteger('slab_order');
            $table->string('slab_name', 120);
            $table->decimal('min_amount', 18, 4)->default(0);
            $table->decimal('max_amount', 18, 4)->nullable();
            $table->decimal('rate_percent', 8, 4);
            $table->boolean('is_sst_slab')->default(false);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'slab_order']);
        });

        Schema::create('payroll_statutory_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->cascadeOnDelete();
            $table->string('code', 40);
            $table->decimal('ssf_employee_rate', 8, 4)->default(11.0000);
            $table->decimal('ssf_employer_rate', 8, 4)->default(20.0000);
            $table->decimal('pf_employee_rate', 8, 4)->default(10.0000);
            $table->decimal('pf_employer_rate', 8, 4)->default(10.0000);
            $table->decimal('gratuity_rate', 8, 4)->default(8.3300);
            $table->decimal('festival_allowance_months', 8, 4)->default(1.0000);
            $table->decimal('overtime_multiplier', 8, 4)->default(1.5000);
            $table->decimal('female_tax_rebate_percent', 8, 4)->default(10.0000);
            $table->decimal('part_time_hours_threshold_weekly', 8, 2)->default(35.00);
            $table->decimal('min_monthly_basic_npr', 18, 4)->default(12170.0000);
            $table->decimal('min_monthly_allowance_npr', 18, 4)->default(7380.0000);
            $table->decimal('min_hourly_part_time_npr', 18, 4)->default(107.0000);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'code']);
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('employee_code', 30)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('full_name', 200);
            $table->string('gender', 20)->default('male'); // male, female, other
            $table->string('marital_status', 20)->default('single'); // single, married
            $table->string('email', 150)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('permanent_address', 255)->nullable();
            $table->string('temporary_address', 255)->nullable();
            $table->string('national_id_number', 60)->nullable();
            $table->string('pan_number', 30)->nullable()->index();
            $table->boolean('is_pan_registered')->default(false);
            $table->boolean('is_vat_registered')->default(false);
            $table->string('ssf_number', 60)->nullable();
            $table->string('ssf_registration_status', 40)->default('not_registered'); // not_registered, enrolled_enova, enrolled_other_employer, exempt_pending_review
            $table->boolean('ssf_enrolled_other_employer')->default(false);
            $table->string('bank_name', 150)->nullable();
            $table->string('bank_account_number', 80)->nullable();
            $table->string('bank_branch', 120)->nullable();
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_relation', 80)->nullable();
            $table->string('emergency_contact_phone', 40)->nullable();
            $table->string('employment_status', 30)->default('active')->index(); // active, on_leave, completed, terminated
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('employment_contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number', 40)->unique();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('employment_type', 30); // full_time, part_time, time_based, contract_based, work_based
            $table->string('employment_basis', 30)->default('monthly_salary'); // monthly_salary, time_based, hourly, work_based
            $table->string('job_title', 150);
            $table->string('department', 100)->nullable();
            $table->text('responsibilities')->nullable();
            $table->date('start_date')->index();
            $table->string('start_bs_date', 10);
            $table->date('end_date')->nullable()->index();
            $table->string('end_bs_date', 10)->nullable();
            $table->decimal('working_hours_per_week', 6, 2)->default(40.00);
            $table->unsignedSmallInteger('working_days_per_week')->default(5);
            $table->string('payment_frequency', 30)->default('monthly'); // monthly, biweekly, milestone
            $table->decimal('monthly_gross_salary', 18, 4)->default(0);
            $table->decimal('basic_salary', 18, 4)->default(0);
            $table->decimal('allowance_amount', 18, 4)->default(0);
            $table->decimal('hourly_rate', 18, 4)->default(0);
            $table->decimal('total_contract_value', 18, 4)->nullable();
            $table->boolean('apply_ssf')->default(false);
            $table->boolean('apply_pf_gratuity')->default(false);
            $table->boolean('festival_allowance_eligible')->default(true);
            $table->foreignId('salary_expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->text('terms_summary')->nullable();
            $table->string('status', 30)->default('active')->index(); // draft, active, completed, terminated
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_tax_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->cascadeOnDelete();
            $table->decimal('other_employer_annual_income_npr', 18, 4)->default(0);
            $table->decimal('other_employer_tax_deducted_npr', 18, 4)->default(0);
            $table->decimal('approved_retirement_deduction_npr', 18, 4)->default(0);
            $table->decimal('life_insurance_deduction_npr', 18, 4)->default(0);
            $table->boolean('claim_female_rebate')->default(false);
            $table->date('declaration_date');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'fiscal_year_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_tax_declarations');
        Schema::dropIfExists('employment_contracts');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('payroll_statutory_configs');
        Schema::dropIfExists('payroll_tax_slabs');
    }
};

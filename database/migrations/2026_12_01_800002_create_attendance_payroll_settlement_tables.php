<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('employment_contract_id')->constrained('employment_contracts')->cascadeOnDelete();
            $table->date('work_date')->index();
            $table->string('bs_date', 10)->index();
            $table->string('bs_period', 10)->index();
            $table->decimal('hours_worked', 6, 2)->default(0);
            $table->decimal('overtime_hours', 6, 2)->default(0);
            $table->string('status', 30)->default('present'); // present, leave_annual, leave_sick, leave_unpaid, absent, holiday
            $table->string('task_notes', 400)->nullable();
            $table->string('approval_status', 20)->default('pending')->index(); // pending, approved, rejected
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'work_date']);
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->string('payroll_number', 40)->unique();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->restrictOnDelete();
            $table->string('bs_period', 10)->index();
            $table->date('run_date');
            $table->string('bs_date', 10);
            $table->string('status', 30)->default('draft')->index(); // draft, approved, partially_paid, paid, reversed
            $table->decimal('total_gross_npr', 18, 4)->default(0);
            $table->decimal('total_employee_deductions_npr', 18, 4)->default(0);
            $table->decimal('total_tax_deducted_npr', 18, 4)->default(0);
            $table->decimal('total_employer_ssf_npr', 18, 4)->default(0);
            $table->decimal('total_employer_pf_gratuity_npr', 18, 4)->default(0);
            $table->decimal('total_net_payable_npr', 18, 4)->default(0);
            $table->decimal('total_paid_npr', 18, 4)->default(0);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('employment_contract_id')->constrained('employment_contracts')->restrictOnDelete();
            $table->unsignedSmallInteger('days_worked')->default(0);
            $table->decimal('regular_hours_worked', 8, 2)->default(0);
            $table->decimal('overtime_hours_worked', 8, 2)->default(0);
            $table->decimal('basic_salary_npr', 18, 4)->default(0);
            $table->decimal('allowance_npr', 18, 4)->default(0);
            $table->decimal('overtime_pay_npr', 18, 4)->default(0);
            $table->decimal('festival_allowance_npr', 18, 4)->default(0);
            $table->decimal('gross_salary_npr', 18, 4)->default(0);
            $table->decimal('employee_ssf_npr', 18, 4)->default(0);
            $table->decimal('employer_ssf_npr', 18, 4)->default(0);
            $table->decimal('employee_pf_npr', 18, 4)->default(0);
            $table->decimal('employer_pf_gratuity_npr', 18, 4)->default(0);
            $table->decimal('other_deductions_npr', 18, 4)->default(0);
            $table->decimal('annualized_taxable_income_npr', 18, 4)->default(0);
            $table->decimal('other_employer_income_snapshot_npr', 18, 4)->default(0);
            $table->json('tax_calculation_snapshot')->nullable();
            $table->decimal('income_tax_tds_npr', 18, 4)->default(0);
            $table->decimal('net_salary_payable_npr', 18, 4)->default(0);
            $table->decimal('paid_amount_npr', 18, 4)->default(0);
            $table->decimal('outstanding_amount_npr', 18, 4)->default(0);
            $table->string('payment_status', 20)->default('unpaid')->index(); // unpaid, partially_paid, paid
            $table->timestamps();
        });

        Schema::create('payroll_payments', function (Blueprint $table) {
            $table->id();
            $table->string('payment_number', 40)->unique();
            $table->foreignId('payroll_item_id')->constrained('payroll_items')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->date('payment_date')->index();
            $table->string('bs_date', 10);
            $table->decimal('amount_npr', 18, 4);
            $table->string('payment_method', 30)->default('bank_transfer');
            $table->string('reference_no', 100)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('payroll_statutory_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->string('bs_period', 10)->index();
            $table->string('deposit_type', 30)->index(); // income_tax_tds, ssf, pf_gratuity
            $table->decimal('amount_npr', 18, 4);
            $table->date('deposit_date');
            $table->string('bs_date', 10);
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->string('voucher_or_etds_ref', 120);
            $table->string('filing_reference', 120)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('final_settlements', function (Blueprint $table) {
            $table->id();
            $table->string('settlement_number', 40)->unique();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('employment_contract_id')->constrained('employment_contracts')->restrictOnDelete();
            $table->date('settlement_date');
            $table->string('bs_date', 10);
            $table->decimal('total_salary_earned_npr', 18, 4)->default(0);
            $table->decimal('total_salary_paid_npr', 18, 4)->default(0);
            $table->decimal('outstanding_salary_npr', 18, 4)->default(0);
            $table->decimal('total_tax_deducted_npr', 18, 4)->default(0);
            $table->decimal('total_employee_ssf_npr', 18, 4)->default(0);
            $table->decimal('total_employer_ssf_npr', 18, 4)->default(0);
            $table->decimal('festival_allowance_due_npr', 18, 4)->default(0);
            $table->decimal('leave_encashment_npr', 18, 4)->default(0);
            $table->decimal('other_statutory_dues_npr', 18, 4)->default(0);
            $table->decimal('final_payable_amount_npr', 18, 4)->default(0);
            $table->date('final_payment_date')->nullable();
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('payment_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('status', 20)->default('approved'); // approved, paid
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('final_settlements');
        Schema::dropIfExists('payroll_statutory_deposits');
        Schema::dropIfExists('payroll_payments');
        Schema::dropIfExists('payroll_items');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('attendance_logs');
    }
};

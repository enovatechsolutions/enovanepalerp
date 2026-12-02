<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employment_contracts', function (Blueprint $table) {
            $table->boolean('employer_bears_tax')->default(false)->after('festival_allowance_eligible');
        });

        Schema::table('payroll_items', function (Blueprint $table) {
            $table->boolean('employer_bears_tax')->default(false)->after('other_deductions_npr');
            $table->decimal('target_net_npr', 18, 4)->nullable()->after('employer_bears_tax');
        });

        Schema::table('payroll_payments', function (Blueprint $table) {
            $table->string('status', 20)->default('posted')->after('reference_no')->index();
            $table->foreignId('reversal_journal_entry_id')->nullable()->after('journal_entry_id')->constrained('journal_entries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reversal_journal_entry_id');
            $table->dropColumn('status');
        });

        Schema::table('payroll_items', function (Blueprint $table) {
            $table->dropColumn(['employer_bears_tax', 'target_net_npr']);
        });

        Schema::table('employment_contracts', function (Blueprint $table) {
            $table->dropColumn('employer_bears_tax');
        });
    }
};

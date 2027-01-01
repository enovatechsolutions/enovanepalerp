<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('cheque_number', 60)->nullable()->index()->after('reference_no');
            $table->string('cheque_bank_name', 120)->nullable()->after('cheque_number');
            $table->date('cheque_date')->nullable()->index()->after('cheque_bank_name');
            $table->string('cheque_bs_date', 10)->nullable()->after('cheque_date');
            $table->date('cheque_received_date')->nullable()->index()->after('cheque_bs_date');
            $table->string('cheque_received_bs_date', 10)->nullable()->after('cheque_received_date');
            $table->date('cheque_cleared_date')->nullable()->index()->after('cheque_received_bs_date');
            $table->string('cheque_cleared_bs_date', 10)->nullable()->after('cheque_cleared_date');
            $table->string('cheque_status', 20)->nullable()->index()->after('cheque_cleared_bs_date');
            $table->string('cheque_bounce_reason', 255)->nullable()->after('cheque_status');
        });

        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->foreignId('tds_category_id')->nullable()->after('tds_allocated_amount')
                ->constrained('tds_categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tds_category_id');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn([
                'cheque_number',
                'cheque_bank_name',
                'cheque_date',
                'cheque_bs_date',
                'cheque_received_date',
                'cheque_received_bs_date',
                'cheque_cleared_date',
                'cheque_cleared_bs_date',
                'cheque_status',
                'cheque_bounce_reason',
            ]);
        });
    }
};

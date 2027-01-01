<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL keeps the tables of a run that stopped halfway, so this starts over when they are still empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['company_plans', 'plan_payments'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("The table {$table} already holds records. Nothing was changed.");
            }
        }

        $this->down();

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_operator')->default(false);
        });

        // A company without a row here has no end date and waits for nobody.
        Schema::create('company_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->restrictOnDelete();
            $table->string('status', 20);
            $table->date('ends_on')->nullable();
            $table->text('refusal_reason')->nullable();
            $table->unsignedTinyInteger('reminded_days_before')->nullable();
            $table->foreignId('terms_accepted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'ends_on']);
        });

        Schema::create('plan_payments', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('period', 20);
            $table->decimal('amount', 12, 2);
            $table->string('status', 20);
            $table->string('slip_path');
            $table->text('refusal_reason')->nullable();
            $table->date('paid_until')->nullable();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['status', 'id']);
        });

        // One row for the whole server.
        Schema::create('cloud_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('operator_name', 200)->nullable();
            $table->string('contact_email', 150)->nullable();
            $table->decimal('monthly_price', 12, 2)->nullable();
            $table->decimal('yearly_price', 12, 2)->nullable();
            $table->string('bank_name', 150)->nullable();
            $table->string('bank_branch', 150)->nullable();
            $table->string('account_name', 150)->nullable();
            $table->string('account_number', 50)->nullable();
            $table->string('qr_path')->nullable();
            $table->timestamps();
        });

        DB::table('cloud_settings')->insert(['created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_settings');
        Schema::dropIfExists('plan_payments');
        Schema::dropIfExists('company_plans');

        if (Schema::hasColumn('users', 'is_operator')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_operator'));
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 150);
            $table->string('type', 20)->index(); // asset, liability, equity, revenue, expense
            $table->string('sub_type', 40)->nullable();
            $table->string('normal_balance', 10); // debit, credit
            $table->foreignId('parent_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_control_account')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('account_name', 150);
            $table->string('bank_name', 150)->nullable();
            $table->string('account_number', 80)->nullable();
            $table->string('branch', 100)->nullable();
            $table->string('swift_code', 30)->nullable();
            $table->string('currency_code', 3)->default('NPR');
            $table->foreignId('coa_account_id')->constrained('accounts')->restrictOnDelete();
            $table->boolean('is_cash')->default(false);
            $table->decimal('opening_balance', 18, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('accounts');
    }
};

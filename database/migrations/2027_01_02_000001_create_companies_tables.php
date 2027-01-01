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
        if (Schema::hasTable('companies') && DB::table('companies')->exists()) {
            throw new RuntimeException('The table companies already holds records. Nothing was changed.');
        }

        $this->down();

        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('name', 200);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Companies and people are only ever deactivated. Deleting one would strand its books.
        Schema::create('company_user', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('designation', 100)->nullable();
            $table->string('phone', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'user_id']);
        });

        // One row per person and company: inviting again replaces the earlier link.
        Schema::create('company_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('email');
            $table->json('role_ids');
            $table->string('designation', 100)->nullable();
            $table->string('phone', 30)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('invited_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'user_id']);
        });

        Schema::create('bill_share_links', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_share_links');
        Schema::dropIfExists('company_invitations');
        Schema::dropIfExists('company_user');
        Schema::dropIfExists('companies');
    }
};

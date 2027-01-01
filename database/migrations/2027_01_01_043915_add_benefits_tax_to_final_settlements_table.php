<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('final_settlements', function (Blueprint $table) {
            $table->decimal('benefits_tax_npr', 18, 4)->default(0)->after('other_statutory_dues_npr');
            $table->json('tax_calculation_snapshot')->nullable()->after('benefits_tax_npr');
        });
    }

    public function down(): void
    {
        Schema::table('final_settlements', function (Blueprint $table) {
            $table->dropColumn(['benefits_tax_npr', 'tax_calculation_snapshot']);
        });
    }
};

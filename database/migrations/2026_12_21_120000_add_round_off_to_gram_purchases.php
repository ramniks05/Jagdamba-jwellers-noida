<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            // Null follows the shop's round-to-rupee setting.
            $table->boolean('rounds_off')->nullable()->after('is_active');
        });

        Schema::table('metal_stock_movements', function (Blueprint $table) {
            $table->decimal('round_off', 14, 2)->default(0)->after('tax_amount');
            $table->boolean('rounds_off')->nullable()->after('round_off');
        });
    }

    public function down(): void
    {
        Schema::table('metal_stock_movements', function (Blueprint $table) {
            $table->dropColumn(['round_off', 'rounds_off']);
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('rounds_off');
        });
    }
};

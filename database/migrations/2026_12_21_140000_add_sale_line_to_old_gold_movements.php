<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('old_gold_movements', function (Blueprint $table) {
            $table->foreignId('sale_line_id')->nullable()->after('item_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('old_gold_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sale_line_id');
        });
    }
};

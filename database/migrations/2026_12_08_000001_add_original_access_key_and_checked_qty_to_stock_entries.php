<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_entries', function (Blueprint $table) {
            $table->string('original_access_key', 44)->nullable()->after('access_key');
        });

        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->decimal('checked_quantity', 14, 3)->default(0)->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->dropColumn('checked_quantity');
        });

        Schema::table('stock_entries', function (Blueprint $table) {
            $table->dropColumn('original_access_key');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_marketplace_settlements', function (Blueprint $table) {
            $table->char('csv_row_hash', 64)->nullable();
            $table->unique(['company_id', 'channel', 'csv_row_hash'], 'finance_settlement_csv_row_unique');
        });
    }

    public function down(): void
    {
        Schema::table('finance_marketplace_settlements', function (Blueprint $table) {
            $table->dropUnique('finance_settlement_csv_row_unique');
            $table->dropColumn('csv_row_hash');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pdv_table_charge_allocations', function (Blueprint $table) {
            $table->json('tab_item_allocations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pdv_table_charge_allocations', function (Blueprint $table) {
            $table->dropColumn('tab_item_allocations');
        });
    }
};

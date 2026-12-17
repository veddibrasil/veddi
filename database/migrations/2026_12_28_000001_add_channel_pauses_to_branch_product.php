<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_product', function (Blueprint $table) {
            $table->timestamp('system_paused_at')->nullable();
            $table->timestamp('ifood_paused_at')->nullable();
            $table->timestamp('food99_paused_at')->nullable();
            $table->timestamp('keeta_paused_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('branch_product', function (Blueprint $table) {
            $table->dropColumn(['system_paused_at', 'ifood_paused_at', 'food99_paused_at', 'keeta_paused_at']);
        });
    }
};

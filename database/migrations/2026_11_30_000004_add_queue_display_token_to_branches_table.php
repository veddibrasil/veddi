<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Link do painel de senhas (TV): o token identifica a filial, nunca vem da URL como id.
        Schema::table('branches', function (Blueprint $table) {
            $table->string('queue_display_token', 64)->nullable()->unique()->after('payment_methods');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropUnique(['queue_display_token']);
            $table->dropColumn('queue_display_token');
        });
    }
};

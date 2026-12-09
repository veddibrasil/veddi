<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('card_terminal_module_enabled')->default(false)->after('waiter_module_enabled');
            // Licenças = maquininhas integradas que a empresa pode vincular (cobradas no módulo).
            $table->unsignedSmallInteger('card_terminal_licenses')->default(0)->after('card_terminal_module_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['card_terminal_module_enabled', 'card_terminal_licenses']);
        });
    }
};

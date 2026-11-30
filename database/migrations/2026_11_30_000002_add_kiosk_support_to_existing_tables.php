<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('kiosk_module_enabled')->default(false);
            // Sobrescrita por empresa do limite de totens (null = kiosk.max_per_company).
            $table->unsignedSmallInteger('kiosk_max_units')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            // Totem exige foto e nome curto bons: liberação manual, produto a produto.
            $table->boolean('available_in_totem')->default(false);
            $table->boolean('suggest_in_totem')->default(false);
        });

        Schema::table('payments', function (Blueprint $table) {
            // pdv | totem: só relatório e log.
            $table->string('origin', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('origin'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['available_in_totem', 'suggest_in_totem']));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['kiosk_module_enabled', 'kiosk_max_units']));
    }
};

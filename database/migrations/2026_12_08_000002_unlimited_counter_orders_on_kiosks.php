<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** O limite de 3 pedidos "pagar no caixa" em aberto travava o totem no pico: 0 (novo padrão) é sem limite. */
    public function up(): void
    {
        Schema::table('kiosks', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_open_counter_orders')->default(0)->change();
        });

        // Só quem está no padrão antigo; limite escolhido pela loja fica.
        DB::table('kiosks')->where('max_open_counter_orders', 3)->update(['max_open_counter_orders' => 0]);
    }

    public function down(): void
    {
        DB::table('kiosks')->where('max_open_counter_orders', 0)->update(['max_open_counter_orders' => 3]);

        Schema::table('kiosks', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_open_counter_orders')->default(3)->change();
        });
    }
};

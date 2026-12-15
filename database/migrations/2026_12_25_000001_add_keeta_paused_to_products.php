<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Pausa só na Keeta: o produto continua no cardápio publicado, como UNAVAILABLE, e segue
            // vendendo nos outros canais. "Disponível na Keeta" = false tira do cardápio de vez.
            $table->boolean('keeta_paused')->default(false)->after('available_in_keeta');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('keeta_paused');
        });
    }
};

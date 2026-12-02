<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            // Desligado nas filiais existentes: quem entrega sem frete configurado continua igual.
            // Filial nova, ou que salve a tela de Entrega, só entrega com frete configurado e ativo.
            $table->boolean('requires_delivery_config')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('requires_delivery_config'));
    }
};

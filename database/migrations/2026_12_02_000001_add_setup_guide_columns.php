<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // Só o que não dá para deduzir dos dados: redirecionar no 1º acesso, passos adiados e conclusão.
            $table->json('setup_state')->nullable();
        });

        Schema::table('branches', function (Blueprint $table) {
            // Padrão ligado: nenhuma loja existente muda de comportamento.
            $table->boolean('offers_delivery')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('setup_state'));
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('offers_delivery'));
    }
};

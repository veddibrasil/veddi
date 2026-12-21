<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Venda direta do PDV (balcão, sem comanda) sai nesta impressora? Padrão true mantém o
        // comportamento atual; a cozinha da loja que vende pronto no balcão desliga.
        Schema::table('branch_printers', function (Blueprint $table) {
            $table->boolean('print_direct_sales')->default(true)->after('auto_print');
        });
    }

    public function down(): void
    {
        Schema::table('branch_printers', function (Blueprint $table) {
            $table->dropColumn('print_direct_sales');
        });
    }
};

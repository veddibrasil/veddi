<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_printers', function (Blueprint $table) {
            // Caracteres por linha deste modelo de impressora. Null = padrão da largura da bobina
            // (58 mm = 32, 80 mm = 48): alguns modelos de 80 mm imprimem só 42 colunas.
            $table->unsignedTinyInteger('columns')->nullable()->after('paper_width');
        });
    }

    public function down(): void
    {
        Schema::table('branch_printers', function (Blueprint $table) {
            $table->dropColumn('columns');
        });
    }
};

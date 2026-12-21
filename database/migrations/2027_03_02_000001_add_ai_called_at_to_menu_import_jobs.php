<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O limite diário de importação existe por causa do custo da IA. Falha antes da chamada (link recusado,
 * página fora do ar, arquivo ilegível) não tem custo e não pode gastar a cota; `ai_called_at` marca
 * as importações que de fato chegaram ao provedor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_import_jobs', function (Blueprint $table) {
            $table->dateTime('ai_called_at')->nullable()->after('error_message');
        });

        // Histórico: tudo que não falhou, ou que falhou depois de extrair algo, já tinha usado a IA.
        DB::table('menu_import_jobs')
            ->where(fn ($q) => $q->where('status', '!=', 'failed')->orWhereNotNull('extracted_payload'))
            ->update(['ai_called_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('menu_import_jobs', function (Blueprint $table) {
            $table->dropColumn('ai_called_at');
        });
    }
};

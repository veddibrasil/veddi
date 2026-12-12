<?php

use App\Services\Finance\Tax\DefaultTaxTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** F5 do financeiro: lista de NCM monofásico e o seed das tabelas tributárias por vigência (idempotente). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tax_monophasic_ncm')) {
            Schema::create('tax_monophasic_ncm', function (Blueprint $table) {
                $table->id();
                $table->string('ncm_prefix', 8)->unique();
                $table->string('description', 160)->nullable();
                $table->timestamps();
            });
        }

        foreach (DefaultTaxTables::monophasicNcm() as $prefix => $description) {
            DB::table('tax_monophasic_ncm')->updateOrInsert(['ncm_prefix' => (string) $prefix], ['description' => $description, 'updated_at' => now(), 'created_at' => now()]);
        }

        foreach (DefaultTaxTables::all() as $row) {
            $key = ['regime' => $row['regime'], 'annex' => $row['annex'], 'valid_from' => $row['valid_from']];

            // Já existe: o super admin pode ter corrigido a tabela; não sobrescreve.
            if (DB::table('tax_tables')->where($key)->exists()) {
                continue;
            }

            DB::table('tax_tables')->insert($key + [
                'valid_to' => $row['valid_to'], 'brackets' => json_encode($row['brackets']), 'notes' => $row['notes'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_monophasic_ncm');
    }
};

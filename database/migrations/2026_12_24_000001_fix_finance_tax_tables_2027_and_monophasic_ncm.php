<?php

use App\Services\Finance\Tax\DefaultTaxTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Correções do financeiro antes do deploy (docs/financeiro-plano-liberacao.md B1 e B2), idempotente:
 *
 * - a tabela do Simples de 2027 passa a valer só até 12/2028 (a LC 214/2025, Anexo XVIII, troca a tabela em 2029);
 * - entram as tabelas de 2029 a 2033;
 * - a lista de NCM monofásico troca os prefixos 2201/2202/2203 por códigos de 8 dígitos (os prefixos pegavam suco,
 *   néctar e bebida láctea, que a Lei 13.097/2015 exclui).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Só ajusta a linha de 2027 que ainda está aberta: se o super admin já fechou a vigência, não mexe.
        DB::table('tax_tables')
            ->where(['regime' => 'simples', 'annex' => 'I', 'valid_from' => '2027-01-01'])
            ->whereNull('valid_to')
            ->update(['valid_to' => '2028-12-31', 'updated_at' => now()]);

        foreach (DefaultTaxTables::all() as $row) {
            if ($row['regime'] !== 'simples' || $row['valid_from'] < '2029-01-01') {
                continue;
            }

            $key = ['regime' => $row['regime'], 'annex' => $row['annex'], 'valid_from' => $row['valid_from']];

            if (DB::table('tax_tables')->where($key)->exists()) {
                continue;
            }

            DB::table('tax_tables')->insert($key + [
                'valid_to' => $row['valid_to'], 'brackets' => json_encode($row['brackets']), 'notes' => $row['notes'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('tax_monophasic_ncm')->whereIn('ncm_prefix', DefaultTaxTables::LEGACY_MONOPHASIC_PREFIXES)->delete();

        foreach (DefaultTaxTables::monophasicNcm() as $prefix => $description) {
            DB::table('tax_monophasic_ncm')->updateOrInsert(['ncm_prefix' => (string) $prefix], ['description' => $description, 'updated_at' => now(), 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        // Sem volta: reabrir a vigência de 2027 e os prefixos largos reintroduziria os erros que esta migration corrige.
    }
};

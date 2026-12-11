<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fim do plano Grátis: teste de 7 dias, cancelamento com acesso até o fim do ciclo e
 * conversão das empresas gratuitas para o plano único com o mesmo prazo para pagar.
 * Essencial e PRO saem de venda: ficam só com quem já pagava.
 * O aviso a elas sai pelo companies:enforce-billing-status.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dateTime('trial_ends_at')->nullable();
            $table->dateTime('cancels_at')->nullable();
            $table->json('billing_notices')->nullable();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->enum('status', ['PENDING_PAYMENT', 'ACTIVE', 'OVERDUE', 'BLOCKED', 'CANCELLED'])->default('ACTIVE')->change();
        });

        DB::table('companies')->where('pending_plan', 'free')->update(['pending_plan' => null]);

        // Quem estava no Grátis não paga taxa de ativação.
        DB::table('companies')->where('plan', 'free')->whereNull('setup_fee_paid_at')->update(['setup_fee_paid_at' => now()]);

        DB::table('companies')
            ->where('plan', 'free')
            ->whereIn('status', ['ACTIVE', 'OVERDUE'])
            ->update([
                'plan' => 'veddi',
                'trial_ends_at' => now()->addDays(7),
                'billing_notices' => json_encode(['free_ended' => null]),
            ]);

        // Bloqueadas ou pendentes não ganham prazo: continuam como estão, já no plano atual.
        DB::table('companies')->where('plan', 'free')->update(['plan' => 'veddi']);

        // Preço antigo só para quem já pagou ou tem assinatura: os demais entram no plano atual.
        DB::table('companies')
            ->whereIn('plan', ['essencial', 'pro'])
            ->whereNull('asaas_subscription_id')
            ->whereNull('setup_fee_paid_at')
            ->whereNull('asaas_setup_charge_id')
            ->update(['plan' => 'veddi']);

        $this->retargetFreeAudiences();
    }

    /**
     * Público salvo do e-mail marketing que mirava o Grátis passa a mirar quem está em teste:
     * sem isto o filtro de plano seria descartado e a campanha iria para todos os donos.
     */
    private function retargetFreeAudiences(): void
    {
        foreach (['email_segments', 'email_campaigns'] as $table) {
            foreach (DB::table($table)->whereNotNull('filters')->get(['id', 'filters']) as $row) {
                $filters = json_decode((string) $row->filters, true);

                if (! is_array($filters) || ! in_array('free', (array) ($filters['plans'] ?? []), true)) {
                    continue;
                }

                $filters['plans'] = array_values(array_diff($filters['plans'], ['free']));

                if ($filters['plans'] === []) {
                    $filters['on_trial'] = true;
                }

                DB::table($table)->where('id', $row->id)->update(['filters' => json_encode($filters)]);
            }
        }

        $segmentUpdate = ['name' => 'Em teste grátis'];
        if (Schema::hasColumn('email_segments', 'description')) {
            $segmentUpdate['description'] = 'Donos no período de teste: público da assinatura.';
        }

        DB::table('email_segments')->where('name', 'Plano Grátis ativo')->update($segmentUpdate);
    }

    public function down(): void
    {
        DB::table('companies')->where('status', 'CANCELLED')->update(['status' => 'BLOCKED']);

        Schema::table('companies', function (Blueprint $table) {
            $table->enum('status', ['PENDING_PAYMENT', 'ACTIVE', 'OVERDUE', 'BLOCKED'])->default('ACTIVE')->change();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['trial_ends_at', 'cancels_at', 'billing_notices']);
        });
    }
};

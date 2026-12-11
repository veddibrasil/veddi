<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Subscription;
use App\Services\Company\AddonModulePricing;
use Illuminate\Console\Command;

/**
 * Conferência (somente leitura) do preço por filial contra o valor registrado das assinaturas.
 * Rodar logo após o deploy: a migração não deve mudar a mensalidade de ninguém.
 */
class AuditModulePrices extends Command
{
    protected $signature = 'billing:audit-module-prices';

    protected $description = 'Lista empresas cuja mensalidade calculada difere da assinatura registrada';

    public function handle(): int
    {
        $divergent = [];

        Company::query()->whereNotNull('asaas_subscription_id')->orderBy('id')->chunkById(200, function ($companies) use (&$divergent) {
            foreach ($companies as $company) {
                $amount = Subscription::where('company_id', $company->id)
                    ->where('asaas_subscription_id', $company->asaas_subscription_id)
                    ->latest('id')
                    ->value('amount');

                if ($amount === null) {
                    continue;
                }

                $extra = AddonModulePricing::extraFor($company);
                $expected = round(($company->plan?->monthlyPrice() ?? 0.0) + $extra['amount'], 2);

                if (abs($expected - (float) $amount) >= 0.01) {
                    $divergent[] = [$company->id, number_format((float) $amount, 2, '.', ''), number_format($expected, 2, '.', ''), $extra['description']];
                }
            }
        });

        if ($divergent === []) {
            $this->info('Nenhuma divergência.');

            return self::SUCCESS;
        }

        $this->table(['Empresa', 'Assinatura', 'Calculado', 'Extras'], $divergent);

        return self::FAILURE;
    }
}

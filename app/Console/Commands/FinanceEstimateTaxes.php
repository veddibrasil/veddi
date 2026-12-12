<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\TaxProfile;
use App\Services\Finance\Tax\TaxEstimationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class FinanceEstimateTaxes extends Command
{
    protected $signature = 'finance:estimate-taxes {company? : Só esta empresa} {--month= : Mês AAAA-MM (padrão: mês anterior e o atual)}';

    protected $description = 'Estima o imposto do mês por perfil tributário e, se a empresa ligou a provisão, mantém o título a pagar.';

    public function handle(TaxEstimationService $service): int
    {
        $months = $this->option('month')
            ? [Carbon::createFromFormat('Y-m', (string) $this->option('month'))->startOfMonth()]
            : [now()->subMonthNoOverflow()->startOfMonth(), now()->startOfMonth()];

        $count = 0;

        Company::withoutGlobalScopes()->when($this->argument('company'), fn ($q, $id) => $q->whereKey((int) $id))
            ->where('finance_module_enabled', true)->each(function (Company $company) use ($service, $months, &$count) {
                if (! $company->hasFinanceModule()) {
                    return;
                }
                $provision = (bool) $company->financeSetting('tax.provision', false);

                // Só perfis que o lojista já abriu na tela de Impostos; a primeira visita cria e confirma.
                TaxProfile::withoutGlobalScopes()->where('company_id', $company->id)->each(function (TaxProfile $profile) use ($service, $company, $months, $provision, &$count) {
                    foreach ($months as $month) {
                        try {
                            $service->estimate($company, $profile, $month, $provision);
                            $count++;
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                });
            });

        $this->info("Estimativas calculadas: {$count}");

        return self::SUCCESS;
    }
}

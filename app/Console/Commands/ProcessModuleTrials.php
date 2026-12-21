<?php

namespace App\Console\Commands;

use App\Services\Company\ModuleTrialService;
use Illuminate\Console\Command;

class ProcessModuleTrials extends Command
{
    protected $signature = 'billing:process-module-trials';

    protected $description = 'Envia avisos D-3 e encerra/converte testes grátis de módulos vencidos.';

    public function handle(ModuleTrialService $service): int
    {
        if (! config('plans.module_trial_enabled', true)) {
            $this->info('Trial de módulos desabilitado.');

            return self::SUCCESS;
        }

        $stats = $service->processDueTrials();
        $this->info("Avisados: {$stats['notified']} | Expirados: {$stats['expired']} | Convertidos: {$stats['converted']}");

        return self::SUCCESS;
    }
}

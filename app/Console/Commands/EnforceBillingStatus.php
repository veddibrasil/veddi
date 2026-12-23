<?php

namespace App\Console\Commands;

use App\Services\Company\BillingLifecycleService;
use Illuminate\Console\Command;

class EnforceBillingStatus extends Command
{
    protected $signature = 'companies:enforce-billing-status';

    protected $description = 'Avisa e suspende testes vencidos e assinaturas canceladas';

    public function handle(BillingLifecycleService $lifecycle): int
    {
        $result = $lifecycle->run();

        $this->info("Avisos do fim do Grátis: {$result['announced']}; lembretes: {$result['reminded']}; testes encerrados: {$result['expired']}; cancelamentos concluídos: {$result['cancelled']}; taxas D+7 cobradas: {$result['setup_fees_charged']}.");

        return self::SUCCESS;
    }
}

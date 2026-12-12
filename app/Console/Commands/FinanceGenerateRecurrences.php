<?php

namespace App\Console\Commands;

use App\Services\Finance\RecurrenceService;
use Illuminate\Console\Command;

class FinanceGenerateRecurrences extends Command
{
    protected $signature = 'finance:generate-recurrences {--company= : Só esta empresa}';

    protected $description = 'Gera os títulos futuros das recorrências do financeiro (aluguel, salário, energia).';

    public function handle(RecurrenceService $service): int
    {
        $created = $service->generateAll($this->option('company') ? (int) $this->option('company') : null);

        $this->info("Títulos criados: {$created}");

        return self::SUCCESS;
    }
}

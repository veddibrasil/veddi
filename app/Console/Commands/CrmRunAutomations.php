<?php

namespace App\Console\Commands;

use App\Services\Crm\CrmAutomationService;
use Illuminate\Console\Command;

class CrmRunAutomations extends Command
{
    protected $signature = 'crm:run-automations';

    protected $description = 'Coloca na fila os e-mails das automações ativas do CRM (reconquista, pós-primeiro pedido).';

    public function handle(CrmAutomationService $automations): int
    {
        $this->line('Clientes na fila: '.$automations->run());

        return self::SUCCESS;
    }
}

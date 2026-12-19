<?php

namespace App\Console\Commands;

use App\Services\Crm\CrmAutomationService;
use Illuminate\Console\Command;

class CrmAttributeConversions extends Command
{
    protected $signature = 'crm:attribute-conversions';

    protected $description = 'Liga pedidos confirmados aos e-mails do CRM enviados antes deles (último toque).';

    public function handle(CrmAutomationService $automations): int
    {
        $this->line('Pedidos atribuídos: '.$automations->attributeConversions());

        return self::SUCCESS;
    }
}

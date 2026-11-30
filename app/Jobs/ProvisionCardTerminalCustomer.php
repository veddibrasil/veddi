<?php

namespace App\Jobs;

use App\Models\Company;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Cadastra gratuitamente no ConnectTEF o cliente (CNPJ) da empresa. Idempotente: com o código de
 * ativação ou o provisionamento já guardado, não chama a API de novo.
 */
class ProvisionCardTerminalCustomer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $companyId) {}

    public function handle(CardTerminalLinkService $links): void
    {
        $company = Company::query()->find($this->companyId);

        if (! $company || ! $company->pdv_module_enabled) {
            return;
        }

        $links->provisionCustomer($company);
    }
}

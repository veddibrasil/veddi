<?php

namespace App\Jobs;

use App\Models\Branch;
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

    /** Fora do construtor: job enfileirado antes desta propriedade continua desserializando. */
    public ?int $branchId = null;

    public function __construct(public readonly int $companyId, ?int $branchId = null)
    {
        $this->branchId = $branchId;
    }

    public function handle(CardTerminalLinkService $links): void
    {
        $company = Company::query()->find($this->companyId);

        if (! $company || ! $company->pdv_module_enabled) {
            return;
        }

        $branch = $this->branchId
            ? Branch::withoutGlobalScopes()->where('company_id', $company->id)->find($this->branchId)
            : null;

        if ($branch && ! $branch->hasModule('pdv')) {
            return;
        }

        // Sem documento não há o que cadastrar: a tela de maquininhas pede o CPF ou CNPJ da filial.
        if ($links->companyDocument($company) === null && $links->branchDocument($company, $branch) === null) {
            return;
        }

        $links->provisionCustomer($company, $branch);
    }
}

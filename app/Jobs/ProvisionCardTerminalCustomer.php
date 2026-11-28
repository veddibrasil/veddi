<?php

namespace App\Jobs;

use App\Contracts\CardTerminalGatewayInterface;
use App\Models\Company;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Cadastra no ConnectTEF o cliente (CNPJ) da empresa ao ativar o módulo. Idempotente: com o código de
 * ativação já guardado, não chama a API de novo.
 */
class ProvisionCardTerminalCustomer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $companyId) {}

    public function handle(CardTerminalGatewayInterface $gateway, CardTerminalLinkService $links): void
    {
        $company = Company::query()->find($this->companyId);

        if (! $company || ! $company->card_terminal_module_enabled) {
            return;
        }

        $customer = $links->ensureCustomer($company);

        if (filled($customer->activation_code)) {
            return;
        }

        $result = $gateway->createCustomer($customer->document, $customer->request_identifier, $company->name, $company->email);

        if ($result['activation_code'] !== null) {
            $customer->update(['activation_code' => $result['activation_code'], 'active' => $result['active']]);
        }

        $company->update(['card_terminal_provisioned_at' => $company->card_terminal_provisioned_at ?? now()]);

        // Só ids e contagens: nem documento, nem código de ativação, nem nome.
        Log::channel('payments')->info('Cliente da maquininha provisionado no ConnectTEF', [
            'company_id' => $company->id,
            'repeated' => $result['repeated'],
        ]);
    }
}

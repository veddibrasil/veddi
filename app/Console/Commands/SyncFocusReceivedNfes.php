<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Services\Supply\FocusReceivedNfeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncFocusReceivedNfes extends Command
{
    protected $signature = 'stock:sync-focus-nfes {--config= : ID de uma CompanyFiscalConfig específica}';

    protected $description = 'Sincroniza NF-es recebidas via Focus NFe (MD-e) como rascunhos de entrada no estoque.';

    public function handle(FocusReceivedNfeService $service): int
    {
        if (! config('stock.enabled')) {
            return self::SUCCESS;
        }

        $query = CompanyFiscalConfig::withoutGlobalScopes()
            ->where('received_nfe_enabled', true)
            ->whereNotNull('issuer_cnpj');

        if ($configId = $this->option('config')) {
            $query->whereKey((int) $configId);
        }

        $configs = $query->get();
        $totalCreated = 0;

        foreach ($configs as $config) {
            $company = Company::withoutGlobalScopes()->find($config->company_id);
            if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
                continue;
            }

            try {
                $totalCreated += $service->syncForConfig($config);
            } catch (\Throwable $e) {
                Log::channel('stock')->error('stock:sync-focus-nfes falhou para config', [
                    'company_id' => $config->company_id,
                    'fiscal_config_id' => $config->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Sincronização concluída: {$totalCreated} rascunho(s) criado(s).");

        return self::SUCCESS;
    }
}

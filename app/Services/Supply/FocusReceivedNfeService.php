<?php

namespace App\Services\Supply;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\StockEntry;
use App\Services\Fiscal\FiscalNoteService;
use App\Services\Fiscal\FocusNfeService;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Integração com o módulo de NF-es Recebidas (MD-e) da Focus NFe.
 *
 * Cada nota autorizada contra o CNPJ de uma filial habilitada entra como rascunho
 * de entrada (`source = 'focus'`) para conferência do restaurante — nunca é postada
 * automaticamente no estoque.
 */
class FocusReceivedNfeService
{
    private const MAX_SYNC_PAGES = 10;

    public function __construct(
        private NfeXmlParser $xmlParser,
        private StockEntryService $entryService,
    ) {}

    /**
     * Ativa a busca de NF-es recebidas (MD-e) na Focus NFe para o CNPJ desta configuração
     * e registra o webhook `nfe_recebida` (fora de local/testing).
     */
    public function enableForConfig(CompanyFiscalConfig $config): void
    {
        if (! $config->isRegisteredWithFocus() || blank($config->issuer_cnpj)) {
            throw new RuntimeException('Configure e registre a empresa na Focus NFe antes de ativar notas recebidas.');
        }

        $environment = $this->effectiveEnvironment($config);
        $integrator = $this->integratorClient($environment);
        $field = $environment === 'homologacao' ? 'habilita_manifestacao_homologacao' : 'habilita_manifestacao';

        $integrator->updateCompany($config->focus_nfe_company_id, [$field => true]);

        $this->ensureReceivedWebhookRegistered($config, $integrator);

        $config->update([
            'received_nfe_enabled' => true,
            'focus_nfe_received_webhook_id' => $config->focus_nfe_received_webhook_id,
            'webhook_token' => $config->webhook_token,
        ]);

        Log::channel('stock')->info('Focus NFe MD-e ativado para filial', [
            'company_id' => $config->company_id,
            'branch_id' => $config->branch_id,
            'fiscal_config_id' => $config->id,
        ]);
    }

    /**
     * Desativa a busca de NF-es recebidas na Focus NFe e remove o webhook `nfe_recebida` se cadastrado.
     */
    public function disableForConfig(CompanyFiscalConfig $config): void
    {
        $environment = $this->effectiveEnvironment($config);

        if ($config->isRegisteredWithFocus()) {
            $integrator = $this->integratorClient($environment);
            $field = $environment === 'homologacao' ? 'habilita_manifestacao_homologacao' : 'habilita_manifestacao';

            $integrator->updateCompany($config->focus_nfe_company_id, [$field => false]);

            if ($config->focus_nfe_received_webhook_id && ! app()->environment(['local', 'testing'])) {
                try {
                    $integrator->deleteWebhook($config->focus_nfe_received_webhook_id);
                } catch (\Throwable $e) {
                    Log::channel('stock')->warning('Focus NFe MD-e: falha ao remover webhook', [
                        'fiscal_config_id' => $config->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $config->update([
            'received_nfe_enabled' => false,
            'focus_nfe_received_webhook_id' => null,
        ]);

        Log::channel('stock')->info('Focus NFe MD-e desativado para filial', [
            'company_id' => $config->company_id,
            'branch_id' => $config->branch_id,
            'fiscal_config_id' => $config->id,
        ]);
    }

    /**
     * Consulta incrementalmente as NF-es recebidas na Focus NFe (`versao > received_nfe_last_version`)
     * e importa cada nota completa como rascunho de entrada.
     *
     * @return int Quantidade de rascunhos criados nesta sincronização
     */
    /** Configuração sem filial vale para a empresa inteira. */
    private function branchHasStock(CompanyFiscalConfig $config): bool
    {
        return ! $config->branch_id || app(ModuleAccess::class)->has((int) $config->branch_id, 'stock');
    }

    public function syncForConfig(CompanyFiscalConfig $config): int
    {
        if (! $config->received_nfe_enabled || blank($config->issuer_cnpj)) {
            return 0;
        }

        $company = Company::withoutGlobalScopes()->find($config->company_id);
        if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled || ! $this->branchHasStock($config)) {
            return 0;
        }

        $client = $this->companyClient($config);
        $cnpj = preg_replace('/\D/', '', (string) $config->issuer_cnpj);
        $version = (int) $config->received_nfe_last_version;
        $created = 0;

        $hadFailure = false;

        for ($page = 0; $page < self::MAX_SYNC_PAGES; $page++) {
            $result = $client->listReceivedNfes($cnpj, $version);
            $items = $result['items'];

            if ($items === []) {
                break;
            }

            foreach ($items as $item) {
                try {
                    $entry = $this->processReceivedNote($config, $item, $client);
                    if ($entry !== null) {
                        $created++;
                    }
                } catch (\Throwable $e) {
                    $hadFailure = true;
                    Log::channel('stock')->warning('Focus NFe MD-e: falha isolada ao processar nota no sync', [
                        'company_id' => $company->id,
                        'fiscal_config_id' => $config->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $nextVersion = max($version, (int) $result['max_version']);
            if ($nextVersion <= $version || count($items) < 100) {
                if (! $hadFailure) {
                    $version = $nextVersion;
                }
                break;
            }

            if (! $hadFailure) {
                $version = $nextVersion;
            } else {
                break;
            }
        }

        $config->update([
            'received_nfe_last_version' => $version,
            'received_nfe_synced_at' => now(),
        ]);

        return $created;
    }

    /**
     * Processa uma notificação ou registro de NF-e recebida.
     *
     * - Ignora notas canceladas/denegadas ou já importadas (idempotente por chave).
     * - Quando `nfe_completa` for false, envia ciência da operação para a SEFAZ liberar o XML completo.
     * - Quando o XML completo está disponível, baixa, valida via NfeXmlParser e cria rascunho `source='focus'`.
     *
     * @param  array<string, mixed>  $payload
     */
    public function processReceivedNote(
        CompanyFiscalConfig $config,
        array $payload,
        ?FocusNfeService $client = null,
    ): ?StockEntry {
        $company = Company::withoutGlobalScopes()->find($config->company_id);
        if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled || ! $this->branchHasStock($config)) {
            return null;
        }

        $accessKey = preg_replace('/\D/', '', (string) ($payload['chave_nfe'] ?? $payload['chave'] ?? ''));
        if (strlen($accessKey) !== 44) {
            return null;
        }

        $situacao = strtolower((string) ($payload['situacao'] ?? ''));
        if (in_array($situacao, ['cancelada', 'denegada'], true)) {
            return null;
        }

        // Idempotência: chave de acesso única por empresa.
        $alreadyImported = StockEntry::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('access_key', $accessKey)
            ->exists();

        if ($alreadyImported) {
            return null;
        }

        $client ??= $this->companyClient($config);

        // Resumo sem XML completo: registra ciência da operação para destravar o XML na SEFAZ.
        $isComplete = array_key_exists('nfe_completa', $payload) ? (bool) $payload['nfe_completa'] : true;
        if (! $isComplete) {
            $manifest = strtolower((string) ($payload['manifestacao_destinatario'] ?? ''));
            if ($manifest === '') {
                try {
                    $client->manifestReceivedNfe($accessKey, 'ciencia');
                    Log::channel('stock')->info('Focus NFe MD-e: ciência registrada para liberar XML', [
                        'company_id' => $company->id,
                        'fiscal_config_id' => $config->id,
                    ]);
                } catch (\Throwable $e) {
                    Log::channel('stock')->warning('Focus NFe MD-e: falha ao registrar ciência', [
                        'company_id' => $company->id,
                        'fiscal_config_id' => $config->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return null;
        }

        $branch = $this->resolveBranch($config);
        if (! $branch) {
            Log::channel('stock')->warning('Focus NFe MD-e: filial não encontrada para config', [
                'company_id' => $company->id,
                'fiscal_config_id' => $config->id,
            ]);

            return null;
        }

        $xml = $client->getReceivedNfeXml($accessKey);
        if ($xml === null) {
            return null;
        }

        $parsed = $this->xmlParser->parse($xml, $branch);
        $entry = $this->entryService->importFromXml($branch, $parsed, source: 'focus');

        Log::channel('stock')->info('Focus NFe MD-e: rascunho de entrada criado', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'entry_id' => $entry->id,
        ]);

        return $entry;
    }

    private function resolveBranch(CompanyFiscalConfig $config): ?Branch
    {
        if ($config->branch_id) {
            return Branch::withoutGlobalScopes()
                ->where('company_id', $config->company_id)
                ->find($config->branch_id);
        }

        $cnpj = preg_replace('/\D/', '', (string) $config->issuer_cnpj);
        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $config->company_id)
            ->where('active', true)
            ->orderBy('id')
            ->get();

        if ($cnpj !== '') {
            $matched = $branches->first(fn (Branch $b) => preg_replace('/\D/', '', (string) $b->cnpj) === $cnpj);
            if ($matched) {
                return $matched;
            }
        }

        return $branches->first();
    }

    private function ensureReceivedWebhookRegistered(CompanyFiscalConfig $config, FocusNfeService $integrator): void
    {
        if ($config->focus_nfe_received_webhook_id || app()->environment(['local', 'testing'])) {
            return;
        }

        $cnpj = preg_replace('/\D/', '', (string) $config->issuer_cnpj);

        try {
            $existing = collect($integrator->listWebhooks())
                ->first(fn (array $hook) => preg_replace('/\D/', '', (string) ($hook['cnpj'] ?? '')) === $cnpj
                    && ($hook['event'] ?? null) === 'nfe_recebida');

            if ($existing) {
                $config->focus_nfe_received_webhook_id = $existing['id'] ?? null;

                return;
            }

            if (! $config->webhook_token) {
                $config->webhook_token = Str::random(40);
            }

            $response = $integrator->createWebhook([
                'event' => 'nfe_recebida',
                'url' => route('webhook.fiscal.received', absolute: true),
                'cnpj' => $cnpj,
                'authorization_header' => 'x-focus-nfe-token',
                'authorization' => $config->webhook_token,
            ]);

            $config->focus_nfe_received_webhook_id = $response['id'] ?? null;
        } catch (\Throwable $e) {
            Log::channel('stock')->warning('Focus NFe MD-e: falha ao registrar webhook nfe_recebida', [
                'company_id' => $config->company_id,
                'fiscal_config_id' => $config->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function effectiveEnvironment(CompanyFiscalConfig $config): string
    {
        return FiscalNoteService::resolveEffectiveEnvironment($config->environment ?: config('fiscal.environment'));
    }

    private function companyClient(CompanyFiscalConfig $config): FocusNfeService
    {
        $environment = $this->effectiveEnvironment($config);
        $token = $config->tokenFor($environment) ?: (string) config('fiscal.focus_nfe.token');

        return new FocusNfeService($token, FiscalNoteService::resolveBaseUrl($environment));
    }

    private function integratorClient(string $environment): FocusNfeService
    {
        return new FocusNfeService(
            (string) config('fiscal.focus_nfe.token'),
            FiscalNoteService::resolveBaseUrl($environment),
        );
    }
}

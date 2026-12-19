<?php

namespace App\Jobs;

use App\Models\Branch;
use App\Models\Company;
use App\Services\Chat\CartUpsellService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Recalcula, uma vez por dia, os pares de produtos de cada filial usados na sugestão do carrinho
 * do chat (M-Chat-1). Só empresas com o recurso ligado (CHAT_UPSELL_ENABLED + allowlist).
 * Falha de uma filial não impede as demais; o log leva só ids e contagens.
 */
class ComputeBranchProductPairingsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(CartUpsellService $upsell): void
    {
        if (! config('catalog.upsell.enabled')) {
            return;
        }

        $allowed = array_map('intval', (array) config('catalog.upsell.company_ids', []));

        // Manutenção global: lista empresas sem tenant e passa company_id explícito adiante.
        Company::query()
            ->where('active', true)
            ->when($allowed !== [], fn ($query) => $query->whereIn('id', $allowed))
            ->select('id')
            ->chunkById(100, function ($companies) use ($upsell) {
                foreach ($companies as $company) {
                    Branch::withoutGlobalScopes()
                        ->where('company_id', $company->id)
                        ->where('active', true)
                        ->pluck('id')
                        ->each(function (int $branchId) use ($upsell, $company) {
                            try {
                                $pairs = $upsell->computeBranch((int) $company->id, $branchId);
                                Log::info('Pares de upsell recalculados', ['company_id' => $company->id, 'branch_id' => $branchId, 'pairs' => $pairs]);
                            } catch (Throwable $e) {
                                Log::warning('Falha ao recalcular pares de upsell', ['company_id' => $company->id, 'branch_id' => $branchId, 'error' => $e::class]);
                            }
                        });
                }
            });
    }
}

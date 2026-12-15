<?php

namespace App\Jobs;

use App\Exceptions\KeetaRateLimitedException;
use App\Models\KeetaIntegration;
use App\Services\Keeta\KeetaCatalogSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Pausa/retomada de produto na Keeta na hora (ITEM_OFFER), sem esperar a recarga completa do
 * cardápio. O status é recalculado ao rodar (pausa na Keeta, filial, estoque), então tarefas fora
 * de ordem nunca deixam o item no estado errado. A recarga completa com debounce continua como reforço.
 */
class SetKeetaItemStatusJob implements ShouldQueue
{
    use Queueable;

    /** Por tempo: release() no limite de frequência conta como tentativa na fila. */
    public array $backoff = [10, 30, 120, 300];

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    /** @param  array<int, int>  $productIds */
    public function __construct(public int $branchId, public array $productIds) {}

    /** Filiais da empresa com Keeta ativa e cardápio publicado. */
    public static function forProduct(int $companyId, int $productId, ?array $branchIds = null): void
    {
        if (! config('keeta.enabled')) {
            return;
        }

        KeetaIntegration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', KeetaIntegration::STATUS_ACTIVE)
            ->whereNotNull('keeta_merchant_id')
            ->whereNotNull('catalog_published_at')
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->pluck('branch_id')
            ->each(fn (int $branchId) => static::dispatch($branchId, [$productId])->afterCommit());
    }

    public function handle(KeetaCatalogSyncService $catalog): void
    {
        $integration = KeetaIntegration::withoutGlobalScopes()
            ->with('company')
            ->where('branch_id', $this->branchId)
            ->where('status', KeetaIntegration::STATUS_ACTIVE)
            ->whereNotNull('keeta_merchant_id')
            ->first();

        if (! $integration || ! $integration->isOperational() || ! $integration->hasPublishedCatalog()) {
            return;
        }

        try {
            $catalog->syncItemsAvailability($integration, $this->productIds);
        } catch (KeetaRateLimitedException $e) {
            $this->release(max(1, $e->retryAfter));
        }
    }
}

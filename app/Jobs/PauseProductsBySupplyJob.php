<?php

namespace App\Jobs;

use App\Models\BranchStockItem;
use App\Services\Order\StockService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pós-sync: varre itens de estoque com `pause_products_when_empty=true` na filial
 * e aplica/remove `supply_blocked_at` nos produtos vinculados via ficha técnica.
 *
 * Disparado por SupplyStockService::applyDiff após gravar movimentos, fila `default`.
 */
class PauseProductsBySupplyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 15;

    public function __construct(
        public readonly int $branchId,
        public readonly int $companyId,
    ) {}

    public function handle(StockService $stockService): void
    {
        // Itens configurados para pausar produtos quando zerados.
        $pivots = BranchStockItem::withoutGlobalScopes()
            ->where('branch_id', $this->branchId)
            ->where('pause_products_when_empty', true)
            ->get(['stock_item_id', 'quantity']);

        if ($pivots->isEmpty()) {
            return;
        }

        foreach ($pivots as $pivot) {
            $shouldBlock = (float) $pivot->quantity <= 0;

            // Produtos que usam este item na ficha (recipe_lines → product_id).
            $productIds = DB::table('recipe_lines')
                ->where('stock_item_id', $pivot->stock_item_id)
                ->whereNotNull('product_id')
                ->pluck('product_id')
                ->unique();

            foreach ($productIds as $productId) {
                try {
                    if ($shouldBlock) {
                        $stockService->blockBySupply($this->branchId, (int) $productId);
                    } else {
                        $stockService->unblockBySupply($this->branchId, (int) $productId);
                    }
                } catch (\Throwable $e) {
                    Log::channel('stock')->warning('PauseProductsBySupplyJob: erro ao pausar/retomar produto', [
                        'branch_id' => $this->branchId,
                        'product_id' => $productId,
                        'stock_item_id' => $pivot->stock_item_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::channel('stock')->error('PauseProductsBySupplyJob falhou', [
            'branch_id' => $this->branchId,
            'error' => $e->getMessage(),
        ]);
    }
}

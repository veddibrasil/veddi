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
        // Itens configurados para pausar produtos quando zerados nesta filial/empresa.
        $pivots = BranchStockItem::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('branch_id', $this->branchId)
            ->where('pause_products_when_empty', true)
            ->get(['stock_item_id', 'quantity']);

        if ($pivots->isEmpty()) {
            return;
        }

        $controlledItemIds = $pivots->pluck('stock_item_id')->all();
        $emptyItemIds = $pivots->filter(fn ($p) => (float) $p->quantity <= 0)->pluck('stock_item_id')->all();

        // Produtos que usam estes insumos na ficha base (product_option_id NULL: opcional não bloqueia produto).
        $allControlledProductIds = DB::table('recipe_lines')
            ->where('company_id', $this->companyId)
            ->whereIn('stock_item_id', $controlledItemIds)
            ->whereNotNull('product_id')
            ->whereNull('product_option_id')
            ->pluck('product_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->all();

        $blockedProductIds = $emptyItemIds !== []
            ? DB::table('recipe_lines')
                ->where('company_id', $this->companyId)
                ->whereIn('stock_item_id', $emptyItemIds)
                ->whereNotNull('product_id')
                ->whereNull('product_option_id')
                ->pluck('product_id')
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $blockedMap = array_flip($blockedProductIds);

        // Só desbloqueia produto quando NENHUM insumo controlado dele está zerado.
        foreach ($allControlledProductIds as $productId) {
            try {
                if (isset($blockedMap[$productId])) {
                    $stockService->blockBySupply($this->branchId, $productId);
                } else {
                    $stockService->unblockBySupply($this->branchId, $productId);
                }
            } catch (\Throwable $e) {
                Log::channel('stock')->warning('PauseProductsBySupplyJob: erro ao pausar/retomar produto', [
                    'branch_id' => $this->branchId,
                    'product_id' => $productId,
                    'error' => $e->getMessage(),
                ]);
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

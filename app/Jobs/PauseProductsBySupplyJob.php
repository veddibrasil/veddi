<?php

namespace App\Jobs;

use App\Models\BranchStockItem;
use App\Models\Company;
use App\Services\Order\StockService;
use App\Support\Modules\ModuleAccess;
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
        $company = Company::withoutGlobalScopes()->find($this->companyId);

        if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled || ! app(ModuleAccess::class)->has($this->branchId, 'stock')) {
            return;
        }

        // Itens ativos (e não excluídos) configurados para pausar produtos quando zerados nesta filial/empresa.
        $pivots = BranchStockItem::withoutGlobalScopes()
            ->join('stock_items', 'stock_items.id', '=', 'branch_stock_item.stock_item_id')
            ->where('branch_stock_item.company_id', $this->companyId)
            ->where('branch_stock_item.branch_id', $this->branchId)
            ->where('branch_stock_item.pause_products_when_empty', true)
            ->where('stock_items.company_id', $this->companyId)
            ->where('stock_items.active', true)
            ->whereNull('stock_items.deleted_at')
            ->get(['branch_stock_item.stock_item_id', 'branch_stock_item.quantity']);

        // Produtos ativos (não excluídos) atualmente bloqueados por insumo na filial precisam entrar na reavaliação
        // para serem desbloqueados caso o insumo tenha sido desmarcado, desativado, arquivado ou removido da ficha.
        $currentlyBlockedProductIds = DB::table('branch_product')
            ->join('products', 'products.id', '=', 'branch_product.product_id')
            ->where('branch_product.branch_id', $this->branchId)
            ->where('products.company_id', $this->companyId)
            ->whereNull('products.deleted_at')
            ->whereNotNull('branch_product.supply_blocked_at')
            ->pluck('branch_product.product_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $controlledItemIds = $pivots->pluck('stock_item_id')->all();
        $emptyItemIds = $pivots->filter(fn ($p) => (float) $p->quantity <= 0)->pluck('stock_item_id')->all();

        if ($controlledItemIds === [] && $currentlyBlockedProductIds === []) {
            return;
        }

        // Produtos não excluídos que usam estes insumos na ficha base (product_option_id NULL: opcional não bloqueia produto).
        $allControlledProductIds = $controlledItemIds !== []
            ? DB::table('recipe_lines')
                ->join('products', 'products.id', '=', 'recipe_lines.product_id')
                ->where('recipe_lines.company_id', $this->companyId)
                ->where('products.company_id', $this->companyId)
                ->whereNull('products.deleted_at')
                ->whereIn('recipe_lines.stock_item_id', $controlledItemIds)
                ->whereNotNull('recipe_lines.product_id')
                ->whereNull('recipe_lines.product_option_id')
                ->pluck('recipe_lines.product_id')
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $blockedProductIds = $emptyItemIds !== []
            ? DB::table('recipe_lines')
                ->join('products', 'products.id', '=', 'recipe_lines.product_id')
                ->where('recipe_lines.company_id', $this->companyId)
                ->where('products.company_id', $this->companyId)
                ->whereNull('products.deleted_at')
                ->whereIn('recipe_lines.stock_item_id', $emptyItemIds)
                ->whereNotNull('recipe_lines.product_id')
                ->whereNull('recipe_lines.product_option_id')
                ->pluck('recipe_lines.product_id')
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $blockedMap = array_flip($blockedProductIds);
        $candidateProductIds = array_values(array_unique([...$allControlledProductIds, ...$currentlyBlockedProductIds]));

        // Só desbloqueia produto quando NENHUM insumo controlado dele está zerado.
        foreach ($candidateProductIds as $productId) {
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

<?php

namespace App\Services\Supply;

use App\Jobs\PauseProductsBySupplyJob;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockItemLot;
use App\Models\StockItemMovement;
use App\Models\User;
use App\Services\Order\StockService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Serviço de domínio para lançamento e estorno de perdas/uso interno (M2.3).
 */
class StockLossService
{
    public function __construct(
        private StockLotService $lotService,
        private StockService $stockService,
    ) {}

    public function recordSupplyLoss(
        Company $company,
        Branch $branch,
        StockItem $item,
        float $quantity,
        string $reason,
        ?string $notes = null,
        ?int $lotId = null,
        ?int $userId = null,
    ): void {
        if ($quantity <= 0) {
            throw new DomainException('A quantidade da perda deve ser maior que zero.');
        }

        DB::transaction(function () use ($company, $branch, $item, $quantity, $reason, $notes, $lotId, $userId) {
            $pivot = BranchStockItem::withoutGlobalScopes()
                ->where('branch_id', $branch->id)
                ->where('stock_item_id', $item->id)
                ->lockForUpdate()
                ->first();

            $currentQty = $pivot ? (float) $pivot->quantity : 0.0;
            $newQty = round($currentQty - $quantity, 3);

            if ($pivot) {
                $pivot->update(['quantity' => $newQty]);
            } else {
                BranchStockItem::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'stock_item_id' => $item->id,
                    'quantity' => $newQty,
                    'avg_cost' => null,
                ]);
            }

            $handledByFefo = $this->lotService->consumeLossFefo(
                $company->id,
                $branch->id,
                $item->id,
                $quantity,
                $lotId,
                $pivot?->avg_cost !== null ? (float) $pivot->avg_cost : null,
                $userId,
                $reason,
                $notes,
                $currentQty,
            );

            if (! $handledByFefo) {
                StockItemMovement::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'stock_item_id' => $item->id,
                    'type' => StockItemMovement::TYPE_LOSS,
                    'quantity' => -$quantity,
                    'quantity_after' => $newQty,
                    'unit_cost' => $pivot?->avg_cost,
                    'user_id' => $userId,
                    'reason' => $reason,
                    'notes' => $notes ?: null,
                ]);
            }

            PauseProductsBySupplyJob::dispatch($branch->id, $company->id)->afterCommit();
        });
    }

    public function recordResaleLoss(
        Branch $branch,
        Product $product,
        int $quantity,
        string $reason,
        ?string $notes = null,
        ?User $user = null,
    ): void {
        if ($quantity <= 0) {
            throw new DomainException('A quantidade da perda deve ser maior que zero.');
        }

        $tracks = DB::table('branch_product')
            ->where('branch_id', $branch->id)
            ->where('product_id', $product->id)
            ->where('track_stock', true)
            ->exists();

        if (! $tracks) {
            throw new DomainException('Este produto não está com controle de estoque ativo nesta filial.');
        }

        $note = 'Perda ('.trim($reason).')';
        if ($notes !== null && trim($notes) !== '') {
            $note .= ' — '.trim($notes);
        }

        $this->stockService->adjust($branch, $product, -$quantity, $note, $user);
    }

    public function reverseSupplyLoss(Company $company, StockItemMovement $movement, ?int $userId = null): bool
    {
        $qty = abs((float) $movement->quantity);
        $reversalReason = "Estorno da perda #{$movement->id}";

        return DB::transaction(function () use ($company, $movement, $qty, $reversalReason, $userId) {
            $pivot = BranchStockItem::withoutGlobalScopes()
                ->where('branch_id', $movement->branch_id)
                ->where('stock_item_id', $movement->stock_item_id)
                ->lockForUpdate()
                ->first();

            $alreadyReversed = StockItemMovement::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $movement->branch_id)
                ->where('stock_item_id', $movement->stock_item_id)
                ->where('type', StockItemMovement::TYPE_LOSS_REVERSAL)
                ->where('reason', $reversalReason)
                ->exists();

            if ($alreadyReversed) {
                return false;
            }

            $currentQty = $pivot ? (float) $pivot->quantity : 0.0;
            $newQty = round($currentQty + $qty, 3);

            if ($pivot) {
                $pivot->update(['quantity' => $newQty]);
            } else {
                BranchStockItem::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'branch_id' => $movement->branch_id,
                    'stock_item_id' => $movement->stock_item_id,
                    'quantity' => $newQty,
                    'avg_cost' => null,
                ]);
            }

            if ($movement->stock_item_lot_id) {
                $lot = StockItemLot::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->lockForUpdate()
                    ->find($movement->stock_item_lot_id);

                if ($lot) {
                    $newLotRemaining = round((float) $lot->remaining_quantity + $qty, 3);
                    $isExpired = $lot->expires_at && $lot->expires_at->lt(today());
                    $lot->update([
                        'remaining_quantity' => $newLotRemaining,
                        'status' => $isExpired ? StockItemLot::STATUS_EXPIRED : StockItemLot::STATUS_OPEN,
                    ]);
                }
            }

            StockItemMovement::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'branch_id' => $movement->branch_id,
                'stock_item_id' => $movement->stock_item_id,
                'stock_item_lot_id' => $movement->stock_item_lot_id,
                'type' => StockItemMovement::TYPE_LOSS_REVERSAL,
                'quantity' => $qty,
                'quantity_after' => $newQty,
                'unit_cost' => $movement->unit_cost,
                'user_id' => $userId,
                'reason' => $reversalReason,
            ]);

            PauseProductsBySupplyJob::dispatch($movement->branch_id, $company->id)->afterCommit();

            return true;
        });
    }
}

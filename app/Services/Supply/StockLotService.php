<?php

namespace App\Services\Supply;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\CompanyNotification;
use App\Models\StockEntryLine;
use App\Models\StockItem;
use App\Models\StockItemLot;
use App\Models\StockItemMovement;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Controle de validade e lotes com consumo FEFO (First-Expired, First-Out) (M-Est-1, onda 4).
 * Atua apenas sobre insumos com `stock_items.track_expiration = true`.
 */
class StockLotService
{
    public function registerFromEntryLine(Branch $branch, StockEntryLine $line, float $qtyBase, float $unitCostBase): ?StockItemLot
    {
        if (! config('stock.fefo_enabled', true)) {
            return null;
        }

        $item = $line->stockItem ?? StockItem::withoutGlobalScopes()->find($line->stock_item_id);
        if (! $item || ! $item->track_expiration) {
            return null;
        }

        $lotCode = trim((string) $line->lot_code);
        if ($lotCode === '' || ! $line->expires_at) {
            throw new DomainException("O insumo '{$item->name}' controla validade: informe lote e data de validade antes de lançar a entrada.");
        }

        return StockItemLot::withoutGlobalScopes()->create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'stock_item_id' => $item->id,
            'stock_entry_line_id' => $line->id,
            'lot_code' => mb_substr($lotCode, 0, 64),
            'expires_at' => $line->expires_at->toDateString(),
            'initial_quantity' => round($qtyBase, 3),
            'remaining_quantity' => round($qtyBase, 3),
            'unit_cost' => round($unitCostBase, 4),
            'status' => StockItemLot::STATUS_OPEN,
        ]);
    }

    public function reverseForEntryLine(StockEntryLine $line): void
    {
        StockItemLot::withoutGlobalScopes()
            ->where('stock_entry_line_id', $line->id)
            ->update([
                'remaining_quantity' => 0,
                'status' => StockItemLot::STATUS_DISCARDED,
            ]);
    }

    /**
     * Consome quantidade pelos lotes abertos em ordem FEFO (`expires_at ASC`).
     * Retorna true se gravou os movimentos por lote (insumo com track_expiration ativo).
     */
    public function consumeFefo(
        int $companyId,
        int $branchId,
        int $stockItemId,
        float $qtyToConsume,
        int $orderId,
        ?float $fallbackAvgCost,
    ): bool {
        if (! config('stock.fefo_enabled', true)) {
            return false;
        }

        $tracks = (bool) StockItem::withoutGlobalScopes()->whereKey($stockItemId)->value('track_expiration');
        if (! $tracks) {
            return false;
        }

        $remaining = round($qtyToConsume, 3);
        $lots = StockItemLot::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('stock_item_id', $stockItemId)
            ->where('status', StockItemLot::STATUS_OPEN)
            ->where('remaining_quantity', '>', 0)
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($lots as $lot) {
            if ($remaining <= 0.0005) {
                break;
            }

            $avail = (float) $lot->remaining_quantity;
            $take = round(min($avail, $remaining), 3);
            $newRem = round($avail - $take, 3);

            $lot->update([
                'remaining_quantity' => $newRem,
                'status' => $newRem <= 0.0005 ? StockItemLot::STATUS_DEPLETED : StockItemLot::STATUS_OPEN,
            ]);

            StockItemMovement::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'stock_item_id' => $stockItemId,
                'stock_item_lot_id' => $lot->id,
                'type' => StockItemMovement::TYPE_SALE,
                'quantity' => -$take,
                'quantity_after' => null,
                'unit_cost' => (float) $lot->unit_cost > 0 ? $lot->unit_cost : $fallbackAvgCost,
                'order_id' => $orderId,
                'user_id' => null,
            ]);

            $remaining = round($remaining - $take, 3);
        }

        // Excedente sem lote aberto (estoque negativo): grava movimento sem lote para não travar a venda.
        if ($remaining > 0.0005) {
            StockItemMovement::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'stock_item_id' => $stockItemId,
                'stock_item_lot_id' => null,
                'type' => StockItemMovement::TYPE_SALE,
                'quantity' => -$remaining,
                'quantity_after' => null,
                'unit_cost' => $fallbackAvgCost,
                'order_id' => $orderId,
                'user_id' => null,
            ]);
        }

        return true;
    }

    /**
     * Estorna consumo de venda devolvendo aos lotes originais daquele pedido.
     */
    public function restoreFefo(
        int $companyId,
        int $branchId,
        int $stockItemId,
        float $qtyToRestore,
        int $orderId,
        ?float $fallbackAvgCost,
    ): bool {
        if (! config('stock.fefo_enabled', true)) {
            return false;
        }

        $tracks = (bool) StockItem::withoutGlobalScopes()->whereKey($stockItemId)->value('track_expiration');
        if (! $tracks) {
            return false;
        }

        $remaining = round($qtyToRestore, 3);
        $saleMovements = StockItemMovement::withoutGlobalScopes()
            ->where('order_id', $orderId)
            ->where('stock_item_id', $stockItemId)
            ->where('type', StockItemMovement::TYPE_SALE)
            ->whereNotNull('stock_item_lot_id')
            ->orderByDesc('id')
            ->get();

        foreach ($saleMovements as $movement) {
            if ($remaining <= 0.0005) {
                break;
            }

            $consumed = abs((float) $movement->quantity);
            $restore = round(min($consumed, $remaining), 3);
            $lot = StockItemLot::withoutGlobalScopes()->lockForUpdate()->find($movement->stock_item_lot_id);

            if ($lot && $lot->status !== StockItemLot::STATUS_DISCARDED) {
                $newRem = round((float) $lot->remaining_quantity + $restore, 3);
                $lot->update([
                    'remaining_quantity' => $newRem,
                    'status' => $lot->expires_at->isPast() ? StockItemLot::STATUS_EXPIRED : StockItemLot::STATUS_OPEN,
                ]);
            }

            StockItemMovement::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'stock_item_id' => $stockItemId,
                'stock_item_lot_id' => $lot?->id,
                'type' => StockItemMovement::TYPE_SALE_RESTORE,
                'quantity' => $restore,
                'quantity_after' => null,
                'unit_cost' => $movement->unit_cost ?? $fallbackAvgCost,
                'order_id' => $orderId,
                'user_id' => null,
            ]);

            $remaining = round($remaining - $restore, 3);
        }

        if ($remaining > 0.0005) {
            StockItemMovement::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'stock_item_id' => $stockItemId,
                'stock_item_lot_id' => null,
                'type' => StockItemMovement::TYPE_SALE_RESTORE,
                'quantity' => $remaining,
                'quantity_after' => null,
                'unit_cost' => $fallbackAvgCost,
                'order_id' => $orderId,
                'user_id' => null,
            ]);
        }

        return true;
    }

    public function discardLot(StockItemLot $lot, ?int $userId = null, string $reason = 'Validade vencida / descarte'): void
    {
        DB::transaction(function () use ($lot, $userId, $reason) {
            $locked = StockItemLot::withoutGlobalScopes()->lockForUpdate()->findOrFail($lot->id);
            $qty = (float) $locked->remaining_quantity;

            if ($qty <= 0 || $locked->status === StockItemLot::STATUS_DISCARDED) {
                return;
            }

            $pivot = BranchStockItem::withoutGlobalScopes()
                ->where('branch_id', $locked->branch_id)
                ->where('stock_item_id', $locked->stock_item_id)
                ->lockForUpdate()
                ->first();

            $newQty = $pivot ? round((float) $pivot->quantity - $qty, 3) : -$qty;
            if ($pivot) {
                $pivot->update(['quantity' => $newQty]);
            }

            $locked->update([
                'remaining_quantity' => 0,
                'status' => StockItemLot::STATUS_DISCARDED,
            ]);

            StockItemMovement::withoutGlobalScopes()->create([
                'company_id' => $locked->company_id,
                'branch_id' => $locked->branch_id,
                'stock_item_id' => $locked->stock_item_id,
                'stock_item_lot_id' => $locked->id,
                'type' => StockItemMovement::TYPE_LOSS,
                'quantity' => -$qty,
                'quantity_after' => $newQty,
                'unit_cost' => $locked->unit_cost ?: $pivot?->avg_cost,
                'user_id' => $userId,
                'reason' => mb_substr($reason, 0, 255),
            ]);
        });
    }

    /**
     * Marca lotes vencidos e envia notificações para lotes vencendo dentro de `expiration_alert_days`.
     *
     * @return array{expired: int, alerted_companies: int}
     */
    public function checkExpiringLots(): array
    {
        $today = now()->toDateString();

        $expired = StockItemLot::withoutGlobalScopes()
            ->where('status', StockItemLot::STATUS_OPEN)
            ->where('remaining_quantity', '>', 0)
            ->whereDate('expires_at', '<', $today)
            ->update(['status' => StockItemLot::STATUS_EXPIRED]);

        $lots = StockItemLot::withoutGlobalScopes()
            ->with('stockItem')
            ->whereIn('status', [StockItemLot::STATUS_OPEN, StockItemLot::STATUS_EXPIRED])
            ->where('remaining_quantity', '>', 0)
            ->get()
            ->filter(function (StockItemLot $lot) {
                $alertDays = max(1, (int) ($lot->stockItem?->expiration_alert_days ?? 7));

                return $lot->expires_at && $lot->expires_at->lte(now()->addDays($alertDays)->endOfDay());
            });

        $byCompany = $lots->groupBy('company_id');
        foreach ($byCompany as $companyId => $companyLots) {
            CompanyNotification::create([
                'company_id' => (int) $companyId,
                'type' => 'stock_lots_expiring',
                'is_admin_only' => true,
                'title' => $companyLots->count().' lote(s) vencendo ou vencido(s) no estoque',
                'subtitle' => 'Confira a aba de Perdas / Validade para priorizar uso ou descartar.',
                'link' => route('admin.stock.losses'),
            ]);
        }

        return ['expired' => $expired, 'alerted_companies' => $byCompany->count()];
    }
}

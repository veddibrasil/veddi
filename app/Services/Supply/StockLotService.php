<?php

namespace App\Services\Supply;

use App\Jobs\PauseProductsBySupplyJob;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\StockEntryLine;
use App\Models\StockItem;
use App\Models\StockItemLot;
use App\Models\StockItemMovement;
use App\Support\Modules\ModuleAccess;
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
            'unit_cost' => round($unitCostBase, 6),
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

        $priorRestoredByLot = StockItemMovement::withoutGlobalScopes()
            ->where('order_id', $orderId)
            ->where('stock_item_id', $stockItemId)
            ->where('type', StockItemMovement::TYPE_SALE_RESTORE)
            ->whereNotNull('stock_item_lot_id')
            ->selectRaw('stock_item_lot_id, SUM(quantity) as restored')
            ->groupBy('stock_item_lot_id')
            ->pluck('restored', 'stock_item_lot_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        foreach ($saleMovements as $movement) {
            if ($remaining <= 0.0005) {
                break;
            }

            $lotId = (int) $movement->stock_item_lot_id;
            $consumed = abs((float) $movement->quantity);
            $alreadyRestored = (float) ($priorRestoredByLot[$lotId] ?? 0.0);

            if ($alreadyRestored > 0.0005) {
                $offset = min($consumed, $alreadyRestored);
                $consumed = round($consumed - $offset, 3);
                $priorRestoredByLot[$lotId] = round($alreadyRestored - $offset, 3);
            }

            if ($consumed <= 0.0005) {
                continue;
            }

            $restore = round(min($consumed, $remaining), 3);
            $lot = StockItemLot::withoutGlobalScopes()->lockForUpdate()->find($lotId);

            if ($lot && $lot->status !== StockItemLot::STATUS_DISCARDED) {
                $headroom = round(max(0.0, (float) $lot->initial_quantity - (float) $lot->remaining_quantity), 3);
                $restore = round(min($restore, $headroom), 3);
                if ($restore <= 0.0005) {
                    continue;
                }

                $newRem = round((float) $lot->remaining_quantity + $restore, 3);
                $lot->update([
                    'remaining_quantity' => $newRem,
                    'status' => $lot->expires_at->lt(today()) ? StockItemLot::STATUS_EXPIRED : StockItemLot::STATUS_OPEN,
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

    /**
     * Transfere lotes abertos em ordem FEFO da filial de origem para a filial de destino,
     * preservando código do lote, validade e custo unitário.
     *
     * @return list<array{from_lot: StockItemLot, to_lot: StockItemLot, quantity: float}>
     */
    public function transferFefo(
        int $companyId,
        int $fromBranchId,
        int $toBranchId,
        int $stockItemId,
        float $qtyBase,
        ?float $fallbackUnitCost = null,
    ): array {
        if (! config('stock.fefo_enabled', true)) {
            return [];
        }

        $remaining = round($qtyBase, 3);
        if ($remaining <= 0.0005) {
            return [];
        }

        $lots = StockItemLot::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $fromBranchId)
            ->where('stock_item_id', $stockItemId)
            ->where('status', StockItemLot::STATUS_OPEN)
            ->where('remaining_quantity', '>', 0)
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($lots->isEmpty()) {
            return [];
        }

        $transferred = [];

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

            $unitCost = (float) $lot->unit_cost > 0
                ? (float) $lot->unit_cost
                : ($fallbackUnitCost !== null ? round($fallbackUnitCost, 6) : 0.0);

            $destLot = StockItemLot::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $toBranchId,
                'stock_item_id' => $stockItemId,
                'stock_entry_line_id' => null,
                'lot_code' => $lot->lot_code,
                'expires_at' => $lot->expires_at->toDateString(),
                'initial_quantity' => $take,
                'remaining_quantity' => $take,
                'unit_cost' => round($unitCost, 6),
                'status' => $lot->expires_at->lt(today()) ? StockItemLot::STATUS_EXPIRED : StockItemLot::STATUS_OPEN,
            ]);

            $transferred[] = [
                'from_lot' => $lot,
                'to_lot' => $destLot,
                'quantity' => $take,
            ];

            $remaining = round($remaining - $take, 3);
        }

        return $transferred;
    }

    /**
     * Reconcilia lotes abertos ao fechar uma contagem com divergência negativa ou positiva (M1.5).
     */
    public function reconcileFefoForCount(
        int $companyId,
        int $branchId,
        int $stockItemId,
        float $diff,
    ): void {
        if (! config('stock.fefo_enabled', true) || abs($diff) < 0.001) {
            return;
        }

        $tracks = (bool) StockItem::withoutGlobalScopes()->whereKey($stockItemId)->value('track_expiration');
        if (! $tracks) {
            return;
        }

        if ($diff < 0) {
            $remaining = round(abs($diff), 3);
            $lots = StockItemLot::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->where('stock_item_id', $stockItemId)
                ->whereIn('status', [StockItemLot::STATUS_OPEN, StockItemLot::STATUS_EXPIRED])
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
                    'status' => $newRem <= 0.0005 ? StockItemLot::STATUS_DEPLETED : $lot->status,
                ]);

                $remaining = round($remaining - $take, 3);
            }

            return;
        }

        // Divergência positiva: recompõe lotes existentes (do mais recente para o mais antigo) e absorve eventual sobra no mais recente.
        $remaining = round($diff, 3);
        $lots = StockItemLot::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('stock_item_id', $stockItemId)
            ->where('status', '!=', StockItemLot::STATUS_DISCARDED)
            ->orderByDesc('expires_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get();

        if ($lots->isEmpty()) {
            return;
        }

        foreach ($lots as $lot) {
            if ($remaining <= 0.0005) {
                break;
            }

            $headroom = round(max(0.0, (float) $lot->initial_quantity - (float) $lot->remaining_quantity), 3);
            if ($headroom <= 0.0005) {
                continue;
            }

            $add = round(min($headroom, $remaining), 3);
            $newRem = round((float) $lot->remaining_quantity + $add, 3);
            $isExpired = $lot->expires_at && $lot->expires_at->lt(today());

            $lot->update([
                'remaining_quantity' => $newRem,
                'status' => $isExpired ? StockItemLot::STATUS_EXPIRED : StockItemLot::STATUS_OPEN,
            ]);

            $remaining = round($remaining - $add, 3);
        }

        if ($remaining > 0.0005) {
            $latest = $lots->first();
            $newRem = round((float) $latest->remaining_quantity + $remaining, 3);
            $isExpired = $latest->expires_at && $latest->expires_at->lt(today());

            $latest->update([
                'initial_quantity' => round(max((float) $latest->initial_quantity, $newRem), 3),
                'remaining_quantity' => $newRem,
                'status' => $isExpired ? StockItemLot::STATUS_EXPIRED : StockItemLot::STATUS_OPEN,
            ]);
        }
    }

    /**
     * Registra perda manual em insumo com validade, abatendo do lote escolhido ou em ordem FEFO (M1.5).
     * Retorna true se gravou os movimentos de perda.
     */
    public function consumeLossFefo(
        int $companyId,
        int $branchId,
        int $stockItemId,
        float $qtyToLose,
        ?int $specificLotId,
        ?float $fallbackAvgCost,
        ?int $userId,
        string $reason,
        ?string $notes,
        float $quantityBefore,
    ): bool {
        if (! config('stock.fefo_enabled', true)) {
            return false;
        }

        $tracks = (bool) StockItem::withoutGlobalScopes()->whereKey($stockItemId)->value('track_expiration');
        if (! $tracks) {
            return false;
        }

        $remaining = round($qtyToLose, 3);
        $runningQty = $quantityBefore;
        $orderedLots = collect();

        if ($specificLotId !== null) {
            $chosen = StockItemLot::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->where('stock_item_id', $stockItemId)
                ->where('status', '!=', StockItemLot::STATUS_DISCARDED)
                ->where('remaining_quantity', '>', 0)
                ->lockForUpdate()
                ->find($specificLotId);

            if ($chosen) {
                $orderedLots->push($chosen);
            }
        }

        $otherLots = StockItemLot::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('stock_item_id', $stockItemId)
            ->whereIn('status', [StockItemLot::STATUS_OPEN, StockItemLot::STATUS_EXPIRED])
            ->where('remaining_quantity', '>', 0)
            ->when($specificLotId !== null, fn ($q) => $q->where('id', '!=', $specificLotId))
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $orderedLots = $orderedLots->merge($otherLots);

        foreach ($orderedLots as $lot) {
            if ($remaining <= 0.0005) {
                break;
            }

            $avail = (float) $lot->remaining_quantity;
            $take = round(min($avail, $remaining), 3);
            $newRem = round($avail - $take, 3);
            $runningQty = round($runningQty - $take, 3);

            $lot->update([
                'remaining_quantity' => $newRem,
                'status' => $newRem <= 0.0005 ? StockItemLot::STATUS_DEPLETED : $lot->status,
            ]);

            StockItemMovement::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'stock_item_id' => $stockItemId,
                'stock_item_lot_id' => $lot->id,
                'type' => StockItemMovement::TYPE_LOSS,
                'quantity' => -$take,
                'quantity_after' => $runningQty,
                'unit_cost' => (float) $lot->unit_cost > 0 ? $lot->unit_cost : $fallbackAvgCost,
                'user_id' => $userId,
                'reason' => $reason,
                'notes' => $notes ?: null,
            ]);

            $remaining = round($remaining - $take, 3);
        }

        if ($remaining > 0.0005) {
            $runningQty = round($runningQty - $remaining, 3);
            StockItemMovement::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'stock_item_id' => $stockItemId,
                'stock_item_lot_id' => null,
                'type' => StockItemMovement::TYPE_LOSS,
                'quantity' => -$remaining,
                'quantity_after' => $runningQty,
                'unit_cost' => $fallbackAvgCost,
                'user_id' => $userId,
                'reason' => $reason,
                'notes' => $notes ?: null,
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

            if (! $pivot) {
                $pivot = BranchStockItem::withoutGlobalScopes()->create([
                    'company_id' => $locked->company_id,
                    'branch_id' => $locked->branch_id,
                    'stock_item_id' => $locked->stock_item_id,
                    'quantity' => 0,
                    'avg_cost' => null,
                ]);
            }

            $newQty = round((float) $pivot->quantity - $qty, 3);
            $pivot->update(['quantity' => $newQty]);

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
                'unit_cost' => $locked->unit_cost ?: $pivot->avg_cost,
                'user_id' => $userId,
                'reason' => mb_substr($reason, 0, 255),
            ]);

            PauseProductsBySupplyJob::dispatch($locked->branch_id, $locked->company_id)->afterCommit();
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

        $companies = Company::withoutGlobalScopes()
            ->whereIn('id', $lots->pluck('company_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $moduleAccess = app(ModuleAccess::class);
        $alertedCompanies = 0;

        $byCompany = $lots->groupBy('company_id');
        foreach ($byCompany as $companyId => $companyLots) {
            $company = $companies->get((int) $companyId);
            if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
                continue;
            }

            $eligibleLots = $companyLots->filter(
                fn (StockItemLot $lot) => $moduleAccess->has((int) $lot->branch_id, 'stock')
            );

            if ($eligibleLots->isEmpty()) {
                continue;
            }

            CompanyNotification::create([
                'company_id' => (int) $companyId,
                'type' => 'stock_lots_expiring',
                'is_admin_only' => true,
                'title' => $eligibleLots->count().' lote(s) vencendo ou vencido(s) no estoque',
                'subtitle' => 'Confira a aba de Perdas / Validade para priorizar uso ou descartar.',
                'link' => route('admin.stock.losses'),
            ]);
            $alertedCompanies++;
        }

        return ['expired' => $expired, 'alerted_companies' => $alertedCompanies];
    }
}

<?php

namespace App\Services\Supply;

use App\Jobs\PauseProductsBySupplyJob;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockTransferService
{
    /**
     * Transfere um ou mais insumos entre duas filiais da mesma empresa de forma atômica.
     *
     * @param  array<int, array{stock_item_id: int, quantity: float}>  $lines
     */
    public function transfer(
        int $companyId,
        int $fromBranchId,
        int $toBranchId,
        array $lines,
        int $userId,
        ?string $notes = null,
    ): string {
        if ($fromBranchId === $toBranchId) {
            throw new \DomainException('A filial de origem e a filial de destino devem ser diferentes.');
        }

        if ($lines === []) {
            throw new \DomainException('Informe ao menos um item para transferir.');
        }

        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->whereIn('id', [$fromBranchId, $toBranchId])
            ->get()
            ->keyBy('id');

        $fromBranch = $branches->get($fromBranchId);
        $toBranch = $branches->get($toBranchId);

        if (! $fromBranch || ! $toBranch) {
            throw new \DomainException('Filial de origem ou destino inválida para esta empresa.');
        }

        $reference = 'TRF-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        $cleanNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        if ($fromBranch && $toBranch) {
            $access = app(ModuleAccess::class);

            if (! $access->has($fromBranch, 'stock') || ! $access->has($toBranch, 'stock')) {
                throw new \DomainException('A transferência exige o módulo Estoque Geral nas duas filiais.');
            }
        }

        // Ordena por stock_item_id crescente para lock determinístico e prevenção de deadlocks.
        $sortedLines = array_values($lines);
        usort(
            $sortedLines,
            fn (array $a, array $b): int => ((int) ($a['stock_item_id'] ?? 0)) <=> ((int) ($b['stock_item_id'] ?? 0))
        );

        DB::transaction(function () use ($companyId, $fromBranch, $toBranch, $sortedLines, $userId, $reference, $cleanNotes) {
            $lotService = app(StockLotService::class);

            foreach ($sortedLines as $line) {
                $itemId = (int) ($line['stock_item_id'] ?? 0);
                $qty = round((float) ($line['quantity'] ?? 0), 3);

                if ($itemId <= 0 || $qty <= 0) {
                    throw new \DomainException('Cada item transferido deve ter quantidade maior que zero.');
                }

                $item = StockItem::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->whereKey($itemId)
                    ->first();

                if (! $item) {
                    throw new \DomainException('Insumo inválido para esta empresa.');
                }

                // Lock determinístico por branch_id crescente para evitar deadlocks entre transferências concorrentes.
                $orderedBranchIds = [$fromBranch->id, $toBranch->id];
                sort($orderedBranchIds);

                $pivots = BranchStockItem::withoutGlobalScopes()
                    ->where('stock_item_id', $item->id)
                    ->whereIn('branch_id', $orderedBranchIds)
                    ->orderBy('branch_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('branch_id');

                $fromPivot = $pivots->get($fromBranch->id);
                $toPivot = $pivots->get($toBranch->id);

                $fromCurrentQty = $fromPivot ? (float) $fromPivot->quantity : 0.0;
                $fromUnitCost = $fromPivot?->avg_cost !== null ? (float) $fromPivot->avg_cost : null;
                $fromNewQty = round($fromCurrentQty - $qty, 3);

                if ($fromPivot) {
                    $fromPivot->update(['quantity' => $fromNewQty]);
                } else {
                    BranchStockItem::create([
                        'company_id' => $companyId,
                        'branch_id' => $fromBranch->id,
                        'stock_item_id' => $item->id,
                        'quantity' => $fromNewQty,
                        'avg_cost' => null,
                    ]);
                }

                $lotTransfers = $lotService->transferFefo(
                    $companyId,
                    $fromBranch->id,
                    $toBranch->id,
                    $item->id,
                    $qty,
                    $fromUnitCost,
                );
                $singleLotTransfer = count($lotTransfers) === 1 && abs($lotTransfers[0]['quantity'] - $qty) < 0.001
                    ? $lotTransfers[0]
                    : null;

                StockItemMovement::create([
                    'company_id' => $companyId,
                    'branch_id' => $fromBranch->id,
                    'stock_item_id' => $item->id,
                    'stock_item_lot_id' => $singleLotTransfer['from_lot']->id ?? null,
                    'type' => StockItemMovement::TYPE_TRANSFER_OUT,
                    'quantity' => -$qty,
                    'quantity_after' => $fromNewQty,
                    'unit_cost' => $fromUnitCost,
                    'user_id' => $userId,
                    'reason' => "Transferência {$reference} para {$toBranch->name}",
                    'notes' => $cleanNotes,
                ]);

                $toCurrentQty = $toPivot ? (float) $toPivot->quantity : 0.0;
                $toCurrentCost = $toPivot?->avg_cost !== null ? (float) $toPivot->avg_cost : null;
                $toNewQty = round($toCurrentQty + $qty, 3);

                $toNewCost = $toCurrentCost;
                if ($fromUnitCost !== null) {
                    if ($toCurrentQty > 0 && $toCurrentCost !== null) {
                        $toNewCost = round((($toCurrentQty * $toCurrentCost) + ($qty * $fromUnitCost)) / ($toCurrentQty + $qty), 6);
                    } else {
                        $toNewCost = $fromUnitCost;
                    }
                }

                if ($toPivot) {
                    $toPivot->update([
                        'quantity' => $toNewQty,
                        'avg_cost' => $toNewCost,
                    ]);
                } else {
                    BranchStockItem::create([
                        'company_id' => $companyId,
                        'branch_id' => $toBranch->id,
                        'stock_item_id' => $item->id,
                        'quantity' => $toNewQty,
                        'avg_cost' => $toNewCost,
                    ]);
                }

                StockItemMovement::create([
                    'company_id' => $companyId,
                    'branch_id' => $toBranch->id,
                    'stock_item_id' => $item->id,
                    'stock_item_lot_id' => $singleLotTransfer['to_lot']->id ?? null,
                    'type' => StockItemMovement::TYPE_TRANSFER_IN,
                    'quantity' => $qty,
                    'quantity_after' => $toNewQty,
                    'unit_cost' => $fromUnitCost,
                    'user_id' => $userId,
                    'reason' => "Transferência {$reference} de {$fromBranch->name}",
                    'notes' => $cleanNotes,
                ]);
            }

            PauseProductsBySupplyJob::dispatch($fromBranch->id, $companyId)->afterCommit();
            PauseProductsBySupplyJob::dispatch($toBranch->id, $companyId)->afterCommit();
        });

        return $reference;
    }
}

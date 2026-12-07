<?php

namespace App\Services\Supply;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\StockItemMovement;
use App\Services\Order\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StockEntryService
{
    public function __construct(private StockService $stockService) {}

    /**
     * Posta uma entrada em rascunho: grava os movimentos e recalcula o custo médio.
     */
    public function post(StockEntry $entry): void
    {
        DB::transaction(function () use ($entry) {
            $branch = $entry->branch;
            $lines = $entry->lines()->with(['stockItem', 'product'])->get();

            foreach ($lines as $line) {
                if ($line->stock_item_id) {
                    $this->postStockItemLine($entry, $line, $branch);
                } elseif ($line->product_id) {
                    $this->postProductLine($entry, $line, $branch);
                }
            }

            $entry->update(['status' => 'posted']);
        });
    }

    private function postStockItemLine(StockEntry $entry, StockEntryLine $line, Branch $branch): void
    {
        $qtyBase = (float) ($line->quantity * $line->purchase_unit_factor);
        $totalLineCost = (float) ($line->unit_cost * $line->quantity);
        $unitCostBase = $qtyBase > 0 ? $totalLineCost / $qtyBase : 0.0;

        $pivot = BranchStockItem::where('branch_id', $branch->id)
            ->where('stock_item_id', $line->stock_item_id)
            ->lockForUpdate()
            ->first();

        if (! $pivot) {
            $pivot = BranchStockItem::create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'stock_item_id' => $line->stock_item_id,
                'quantity' => 0,
                'avg_cost' => null,
            ]);
        }

        $currentQty = (float) $pivot->quantity;
        $currentAvg = $pivot->avg_cost !== null ? (float) $pivot->avg_cost : 0.0;
        $newQty = round($currentQty + $qtyBase, 3);

        // CMM: (saldo+ × médio + entrada × custo) / (saldo+ + entrada)
        $positiveQty = max($currentQty, 0.0);
        $newAvg = ($positiveQty + $qtyBase) > 0
            ? ($positiveQty * $currentAvg + $qtyBase * $unitCostBase) / ($positiveQty + $qtyBase)
            : $currentAvg;

        $pivot->update(['quantity' => $newQty, 'avg_cost' => round($newAvg, 6)]);

        StockItemMovement::create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'stock_item_id' => $line->stock_item_id,
            'type' => StockItemMovement::TYPE_PURCHASE,
            'quantity' => $qtyBase,
            'quantity_after' => $newQty,
            'unit_cost' => round($unitCostBase, 6),
            'stock_entry_id' => $entry->id,
            'user_id' => auth()->id(),
        ]);

        Log::channel('stock')->info('Entrada postada (insumo)', [
            'entry_id' => $entry->id,
            'stock_item_id' => $line->stock_item_id,
            'branch_id' => $branch->id,
            'qty' => $qtyBase,
        ]);
    }

    private function postProductLine(StockEntry $entry, StockEntryLine $line, Branch $branch): void
    {
        $qtyUnits = (int) round($line->quantity * $line->purchase_unit_factor);

        $hasTracking = DB::table('branch_product')
            ->where('branch_id', $branch->id)
            ->where('product_id', $line->product_id)
            ->where('track_stock', true)
            ->exists();

        if (! $hasTracking) {
            Log::channel('stock')->warning('Entrada: produto sem track_stock na filial, pulado', [
                'entry_id' => $entry->id,
                'product_id' => $line->product_id,
                'branch_id' => $branch->id,
            ]);

            return;
        }

        $this->stockService->adjust($branch, $line->product, $qtyUnits, "Entrada #{$entry->id}");
    }

    /**
     * Estorna uma entrada postada: movimentos de purchase_reversal e ajuste de CMM.
     */
    public function reverse(StockEntry $entry): void
    {
        DB::transaction(function () use ($entry) {
            $branch = $entry->branch;
            $lines = $entry->lines()->with(['stockItem', 'product'])->get();

            foreach ($lines as $line) {
                if ($line->stock_item_id) {
                    $this->reverseStockItemLine($entry, $line, $branch);
                } elseif ($line->product_id) {
                    $this->reverseProductLine($entry, $line, $branch);
                }
            }

            $entry->update(['status' => 'reversed']);
        });
    }

    private function reverseStockItemLine(StockEntry $entry, StockEntryLine $line, Branch $branch): void
    {
        $qtyBase = (float) ($line->quantity * $line->purchase_unit_factor);
        $totalLineCost = (float) ($line->unit_cost * $line->quantity);
        $unitCostBase = $qtyBase > 0 ? $totalLineCost / $qtyBase : 0.0;

        $pivot = BranchStockItem::where('branch_id', $branch->id)
            ->where('stock_item_id', $line->stock_item_id)
            ->lockForUpdate()
            ->first();

        if (! $pivot) {
            return;
        }

        $currentQty = (float) $pivot->quantity;
        $currentAvg = $pivot->avg_cost !== null ? (float) $pivot->avg_cost : 0.0;
        $newQty = round($currentQty - $qtyBase, 3);

        // Estorno CMM: (saldo × médio − valor_compra) / (saldo − qty) quando ambos positivos
        $newTotalValue = $currentQty * $currentAvg - $qtyBase * $unitCostBase;
        $newQtyAfter = $currentQty - $qtyBase;
        $newAvg = ($newTotalValue > 0 && $newQtyAfter > 0)
            ? $newTotalValue / $newQtyAfter
            : $currentAvg;

        $pivot->update(['quantity' => $newQty, 'avg_cost' => round($newAvg, 6)]);

        StockItemMovement::create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'stock_item_id' => $line->stock_item_id,
            'type' => StockItemMovement::TYPE_PURCHASE_REVERSAL,
            'quantity' => -$qtyBase,
            'quantity_after' => $newQty,
            'unit_cost' => round($unitCostBase, 6),
            'stock_entry_id' => $entry->id,
            'user_id' => auth()->id(),
        ]);
    }

    private function reverseProductLine(StockEntry $entry, StockEntryLine $line, Branch $branch): void
    {
        $qtyUnits = (int) round($line->quantity * $line->purchase_unit_factor);
        $this->stockService->adjust($branch, $line->product, -$qtyUnits, "Estorno entrada #{$entry->id}");
    }

    /**
     * Estorna a entrada e abre um rascunho de correção com os mesmos dados.
     */
    public function correct(StockEntry $entry): StockEntry
    {
        return DB::transaction(function () use ($entry) {
            $this->reverse($entry);

            $newEntry = StockEntry::create([
                'company_id' => $entry->company_id,
                'branch_id' => $entry->branch_id,
                'supplier_id' => $entry->supplier_id,
                'reference_number' => $entry->reference_number,
                'access_key' => null,
                'entry_date' => $entry->entry_date,
                'total' => $entry->total,
                'status' => 'draft',
                'source' => 'manual',
                'notes' => $entry->notes,
            ]);

            foreach ($entry->lines as $line) {
                $newEntry->lines()->create([
                    'company_id' => $entry->company_id,
                    'stock_item_id' => $line->stock_item_id,
                    'product_id' => $line->product_id,
                    'purchase_unit_name' => $line->purchase_unit_name,
                    'purchase_unit_factor' => $line->purchase_unit_factor,
                    'quantity' => $line->quantity,
                    'unit_cost' => $line->unit_cost,
                ]);
            }

            return $newEntry;
        });
    }
}

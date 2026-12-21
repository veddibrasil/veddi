<?php

namespace App\Services\Supply;

use App\Jobs\PauseProductsBySupplyJob;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\StockItemMovement;
use App\Models\StockItemSupplier;
use App\Models\Supplier;
use App\Services\Finance\StockEntryFinanceService;
use App\Services\Order\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class StockEntryService
{
    public function __construct(private StockService $stockService) {}

    /**
     * Posta uma entrada em rascunho: grava os movimentos e recalcula o custo médio.
     */
    public function post(StockEntry $entry): void
    {
        DB::transaction(function () use ($entry) {
            $entry = StockEntry::withoutGlobalScopes()->lockForUpdate()->findOrFail($entry->id);

            if ($entry->status !== 'draft') {
                return;
            }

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

            // Entrada pode repor itens zerados → recalcula pausas por insumo.
            PauseProductsBySupplyJob::dispatch($entry->branch_id, $entry->branch->company_id)->afterCommit();
        });

        // Financeiro (contas a pagar da compra): fora da transação e sem nunca derrubar o lançamento.
        $financeService = app(StockEntryFinanceService::class);
        $financeService->safely(fn () => $financeService->generate($entry));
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

        $lot = app(StockLotService::class)->registerFromEntryLine($branch, $line, $qtyBase, $unitCostBase);

        StockItemMovement::create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'stock_item_id' => $line->stock_item_id,
            'stock_item_lot_id' => $lot?->id,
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
            Log::channel('stock')->warning('Entrada: produto sem track_stock na filial bloqueado no post', [
                'entry_id' => $entry->id,
                'product_id' => $line->product_id,
                'branch_id' => $branch->id,
            ]);

            $productName = $line->product?->name ?? "Produto #{$line->product_id}";

            throw new \DomainException("O produto '{$productName}' não tem controle de estoque (Revenda) ativado na filial '{$branch->name}'. Ative o rastreio na aba Revenda ou remova a linha antes de lançar.");
        }

        $this->stockService->adjust($branch, $line->product, $qtyUnits, "Entrada #{$entry->id}");
    }

    /**
     * Estorna uma entrada postada: movimentos de purchase_reversal e ajuste de CMM.
     */
    public function reverse(StockEntry $entry): void
    {
        DB::transaction(function () use ($entry) {
            $entry = StockEntry::withoutGlobalScopes()->lockForUpdate()->findOrFail($entry->id);

            if ($entry->status !== 'posted') {
                return;
            }

            $branch = $entry->branch;
            $lines = $entry->lines()->with(['stockItem', 'product'])->get();

            foreach ($lines as $line) {
                if ($line->stock_item_id) {
                    $this->reverseStockItemLine($entry, $line, $branch);
                } elseif ($line->product_id) {
                    $this->reverseProductLine($entry, $line, $branch);
                }
            }

            // Libera access_key no estorno (guardando em original_access_key) para permitir reimportar NF-e se necessário.
            $entry->update([
                'status' => 'reversed',
                'original_access_key' => $entry->access_key ?? $entry->original_access_key,
                'access_key' => null,
            ]);

            // Estorno pode zerar item → recalcula pausas por insumo.
            PauseProductsBySupplyJob::dispatch($entry->branch_id, $entry->branch->company_id)->afterCommit();
        });

        $financeService = app(StockEntryFinanceService::class);
        $financeService->safely(fn () => $financeService->cancelForReversedEntry($entry));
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

        app(StockLotService::class)->reverseForEntryLine($line);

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
        $hasTracking = DB::table('branch_product')
            ->where('branch_id', $branch->id)
            ->where('product_id', $line->product_id)
            ->where('track_stock', true)
            ->exists();

        if (! $hasTracking) {
            Log::channel('stock')->warning('Estorno: produto sem track_stock na filial, pulado', [
                'entry_id' => $entry->id,
                'product_id' => $line->product_id,
                'branch_id' => $branch->id,
            ]);

            return;
        }

        $qtyUnits = (int) round($line->quantity * $line->purchase_unit_factor);
        $this->stockService->adjust($branch, $line->product, -$qtyUnits, "Estorno entrada #{$entry->id}");
    }

    /**
     * Cria um rascunho de entrada a partir de um XML de NF-e.
     *
     * - Valida chave de acesso única por empresa.
     * - Encontra ou cria o fornecedor pelo CNPJ.
     * - Pré-preenche item de estoque via StockItemSupplier (código do fornecedor → item).
     * - Salva o vínculo para a próxima nota do mesmo fornecedor.
     *
     * @throws RuntimeException em caso de chave duplicada ou XML inválido
     */
    public function importFromXml(Branch $branch, array $parsed, string $source = 'xml'): StockEntry
    {
        return DB::transaction(function () use ($branch, $parsed, $source) {
            $companyId = $branch->company_id;

            // Chave de acesso única por empresa.
            $exists = StockEntry::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('access_key', $parsed['access_key'])
                ->exists();

            if ($exists) {
                throw new RuntimeException('Essa nota fiscal já foi importada nesta empresa.');
            }

            // Fornecedor: busca por documento, depois por nome (incluindo arquivados), cria se não existir.
            $supplier = Supplier::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('document', $parsed['supplier']['document'])
                ->first();

            if (! $supplier) {
                $supplierName = trim((string) $parsed['supplier']['name']);
                $supplier = Supplier::withoutGlobalScopes()
                    ->withTrashed()
                    ->where('company_id', $companyId)
                    ->where('name', $supplierName)
                    ->first();

                if ($supplier) {
                    if ($supplier->trashed()) {
                        $supplier->restore();
                    }
                    if (! $supplier->document && $parsed['supplier']['document']) {
                        $supplier->update(['document' => $parsed['supplier']['document']]);
                    }
                } else {
                    $supplier = Supplier::create([
                        'company_id' => $companyId,
                        'name' => $supplierName,
                        'document' => $parsed['supplier']['document'],
                    ]);
                }
            }

            // Rascunho de entrada.
            $entry = StockEntry::create([
                'company_id' => $companyId,
                'branch_id' => $branch->id,
                'supplier_id' => $supplier->id,
                'reference_number' => $parsed['number'],
                'access_key' => $parsed['access_key'],
                'entry_date' => $parsed['issued_at'],
                'total' => $parsed['total'],
                'payment_installments' => $parsed['installments'] ?? null,
                'status' => 'draft',
                'source' => in_array($source, ['xml', 'focus', 'manual'], true) ? $source : 'xml',
            ]);

            $barcodeResolver = app(BarcodeResolver::class);
            $company = $branch->company;

            foreach ($parsed['items'] as $item) {
                // Busca vínculo salvo anteriormente.
                $link = StockItemSupplier::withoutGlobalScopes()
                    ->where('supplier_id', $supplier->id)
                    ->where('supplier_code', $item['supplier_code'])
                    ->first();

                $stockItemId = $link?->stock_item_id;
                $productId = $link?->product_id;
                $itemEan = ! empty($item['ean']) ? (string) $item['ean'] : null;

                // Infere fator e unidade de compra a partir do item de estoque vinculado.
                $purchaseUnitName = $item['unit'];
                $purchaseUnitFactor = 1.0;

                // Fallback automático via cEAN / cEANTrib quando não há vínculo prévio do fornecedor.
                if (! $stockItemId && ! $productId && $itemEan && $company) {
                    $resolved = $barcodeResolver->resolve($company, $itemEan, $branch);
                    if ($resolved->found) {
                        if ($resolved->stockItem) {
                            $stockItemId = $resolved->stockItem->id;
                            if ($resolved->factorOverride !== null) {
                                $purchaseUnitFactor = $resolved->factorOverride;
                                $purchaseUnitName = $resolved->unitLabel ?: $purchaseUnitName;
                            }
                        } elseif ($resolved->product && $resolved->tracksProductStock) {
                            $productId = $resolved->product->id;
                        }
                    }
                }

                if ($stockItemId && $purchaseUnitFactor === 1.0) {
                    $si = \App\Models\StockItem::withoutGlobalScopes()->find($stockItemId);
                    if ($si) {
                        $inferred = self::inferXmlPurchaseFactor((string) $item['unit'], $si->unit);
                        if ($inferred !== null) {
                            $purchaseUnitFactor = $inferred;
                        } elseif ($si->purchase_unit_name) {
                            $purchaseUnitName = $si->purchase_unit_name;
                            $purchaseUnitFactor = (float) $si->purchase_unit_factor;
                        }
                    }
                }

                $line = $entry->lines()->create([
                    'company_id' => $companyId,
                    'stock_item_id' => $stockItemId,
                    'product_id' => $productId,
                    'supplier_code' => $item['supplier_code'],
                    'supplier_name' => $item['supplier_name'],
                    'supplier_ean' => $itemEan,
                    'purchase_unit_name' => $purchaseUnitName,
                    'purchase_unit_factor' => $purchaseUnitFactor,
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'lot_code' => $item['lot_code'] ?? null,
                    'expires_at' => $item['expires_at'] ?? null,
                ]);

                // Persiste o vínculo para próximas notas.
                if ($stockItemId || $productId) {
                    StockItemSupplier::withoutGlobalScopes()->updateOrCreate(
                        ['supplier_id' => $supplier->id, 'supplier_code' => $item['supplier_code']],
                        [
                            'company_id' => $companyId,
                            'supplier_name' => $item['supplier_name'],
                            'stock_item_id' => $stockItemId,
                            'product_id' => $productId,
                        ]
                    );
                } else {
                    // Cria vínculo sem item, para ser preenchido pelo usuário na UI.
                    StockItemSupplier::withoutGlobalScopes()->firstOrCreate(
                        ['supplier_id' => $supplier->id, 'supplier_code' => $item['supplier_code']],
                        [
                            'company_id' => $companyId,
                            'supplier_name' => $item['supplier_name'],
                        ]
                    );
                }
            }

            return $entry;
        });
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
                'payment_installments' => $entry->payment_installments,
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
                    'lot_code' => $line->lot_code,
                    'expires_at' => $line->expires_at?->toDateString(),
                ]);
            }

            return $newEntry;
        });
    }

    /**
     * Infere o fator de conversão quando a unidade comercial da NF-e (uCom) é explicitamente
     * compatível com a unidade base do insumo (evita multiplicar KG pelo fator de um saco 25kg).
     */
    public static function inferXmlPurchaseFactor(string $xmlUnit, string $itemBaseUnit): ?float
    {
        $u = strtoupper(trim($xmlUnit));
        $base = strtolower(trim($itemBaseUnit));

        if ($base === 'g') {
            return match ($u) {
                'KG', 'KGS', 'QUILO', 'QUILOGRAMA' => 1000.0,
                'G', 'GR', 'GRAMA', 'GRAMAS' => 1.0,
                default => null,
            };
        }

        if ($base === 'ml') {
            return match ($u) {
                'L', 'LT', 'LTS', 'LITRO', 'LITROS' => 1000.0,
                'ML' => 1.0,
                default => null,
            };
        }

        if ($base === 'un') {
            return match ($u) {
                'UN', 'UND', 'UNID', 'UNIDADE', 'PC', 'PÇ', 'PÇA', 'EA' => 1.0,
                default => null,
            };
        }

        return null;
    }
}

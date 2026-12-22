<?php

namespace App\Livewire\Admin\Stock;

use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\Supplier;
use App\Services\Order\StockService;
use App\Support\Stock\StockCsvBuilder;
use App\Support\Stock\StockUserPreferences;
use App\Support\StockUnit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

class ShoppingList extends Component
{
    use EnsuresSupplyStockModule;

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    /** Modo de sugestão: 'min' (mínimo/par) ou 'forecast' (previsão 8 semanas, M-Est-3). */
    #[Url(as: 'modo')]
    public string $suggestionMode = 'min';

    public int|string|null $forecastDays = 7;

    /** Quantidades editáveis pelo usuário: ['supply:{id}' => qty, 'product:{id}' => qty] */
    public array $quantities = [];

    // Micro-modal: adicionar WhatsApp ao fornecedor sem sair da lista de compras
    public bool $showPhoneModal = false;

    public ?int $phoneSupplierId = null;

    public string $phoneSupplierName = '';

    public string $phoneInput = '';

    public function mount(): void
    {
        $this->ensureSupplyStockModule();

        if (! Gate::allows('supplies.view')) {
            abort(403);
        }
    }

    public function updatedBranchFilter(): void
    {
        $this->quantities = [];
        if ($this->branchFilter) {
            StockUserPreferences::rememberBranchId(auth()->user(), app('current.company'), $this->branchFilter);
        }
    }

    /** A previsão é por filial: ao ligá-la sem filial escolhida, usa a lembrada (ou a primeira). */
    public function setSuggestionMode(string $mode): void
    {
        $this->suggestionMode = $mode === 'forecast' ? 'forecast' : 'min';
        $this->quantities = [];

        if ($this->suggestionMode === 'forecast' && ! $this->branchFilter) {
            $branches = $this->branches();
            if ($branches->count() > 1) {
                $this->branchFilter = StockUserPreferences::defaultBranchId(auth()->user(), app('current.company'), $branches);
            }
        }
    }

    /**
     * Ponte Comprar -> Nova Entrada (1 clique):
     * Cria um rascunho de entrada já populado com os itens e quantidades da lista de compras.
     */
    public function createDraftEntry(?int $supplierId = null, bool $productsOnly = false): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);

        $this->authorize('supplies.receive');

        $branches = $this->branches();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $targetBranchId = $lockedBranchId
            ?? $this->branchFilter
            ?? StockUserPreferences::defaultBranchId(auth()->user(), $company, $branches);

        if (! $targetBranchId) {
            session()->flash('error', 'Nenhuma filial ativa encontrada para criar a entrada.');

            return;
        }

        if ($supplierId !== null) {
            $belongs = Supplier::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($supplierId)
                ->exists();
            abort_unless($belongs, 403);
        }

        $linesByBranch = [];

        if ($productsOnly) {
            $items = $this->productItems()->filter(fn ($p) => ! $this->branchFilter || (int) $p->branch_id === $targetBranchId);
            foreach ($items as $p) {
                if (isset($this->quantities[$p->key]) && $this->quantities[$p->key] !== '' && (float) $this->quantities[$p->key] <= 0) {
                    continue;
                }
                $qty = (float) $p->order_qty;
                if ($qty <= 0) {
                    continue;
                }
                $branchForLine = (int) $p->branch_id;
                $lastCost = $this->lastPostedCost($company->id, $branchForLine, null, (int) $p->product_id) ?? 0.0;
                $linesByBranch[$branchForLine][] = [
                    'stock_item_id' => null,
                    'product_id' => (int) $p->product_id,
                    'purchase_unit_name' => 'un',
                    'purchase_unit_factor' => 1.0,
                    'quantity' => $qty,
                    'unit_cost' => $lastCost,
                ];
            }
        } else {
            $groups = $this->supplyItems();
            $matchingItems = $groups->flatten(1)->filter(function ($item) use ($supplierId, $targetBranchId) {
                $supplierMatches = $supplierId === null
                    ? $item->supplier_id === null
                    : (int) $item->supplier_id === $supplierId;

                return $supplierMatches && (! $this->branchFilter || (int) $item->branch_id === $targetBranchId);
            });

            foreach ($matchingItems as $item) {
                if (isset($this->quantities[$item->key]) && $this->quantities[$item->key] !== '' && (float) $this->quantities[$item->key] <= 0) {
                    continue;
                }
                $hasExplicitQty = isset($this->quantities[$item->key]) && $this->quantities[$item->key] !== '';
                if (! $hasExplicitQty && (float) $item->needed <= 0) {
                    continue;
                }
                $qty = (float) $item->order_qty;
                if ($qty <= 0) {
                    continue;
                }
                $branchForLine = (int) $item->branch_id;
                $factor = (float) ($item->purchase_unit_factor ?: 1);
                $lastCost = $this->lastPostedCost($company->id, $branchForLine, (int) $item->item_id, null);
                if ($lastCost === null) {
                    $avg = BranchStockItem::withoutGlobalScopes()
                        ->where('branch_id', $branchForLine)
                        ->where('stock_item_id', $item->item_id)
                        ->value('avg_cost');
                    $lastCost = $avg !== null ? round((float) $avg * $factor, 4) : 0.0;
                }

                $linesByBranch[$branchForLine][] = [
                    'stock_item_id' => (int) $item->item_id,
                    'product_id' => null,
                    'purchase_unit_name' => $item->purchase_unit_name ?: $item->unit,
                    'purchase_unit_factor' => $factor,
                    'quantity' => $qty,
                    'unit_cost' => $lastCost,
                ];
            }
        }

        if ($linesByBranch === []) {
            session()->flash('error', 'Nenhum item com quantidade positiva para gerar entrada.');

            return;
        }

        $createdEntries = DB::transaction(function () use ($linesByBranch, $company, $productsOnly, $supplierId) {
            $entries = [];
            foreach ($linesByBranch as $branchIdForEntry => $branchLines) {
                $total = collect($branchLines)->sum(fn ($l) => $l['quantity'] * $l['unit_cost']);

                $entry = StockEntry::create([
                    'company_id' => $company->id,
                    'branch_id' => $branchIdForEntry,
                    'supplier_id' => $productsOnly ? null : $supplierId,
                    'entry_date' => now()->toDateString(),
                    'total' => round($total, 2),
                    'status' => 'draft',
                    'source' => 'manual',
                    'notes' => 'Gerada a partir da lista de compras',
                ]);

                foreach ($branchLines as $line) {
                    $entry->lines()->create(['company_id' => $company->id] + $line);
                }

                $entries[] = $entry;
            }

            return $entries;
        });

        if (count($createdEntries) === 1) {
            $this->redirectRoute('admin.stock.entries', ['edit' => $createdEntries[0]->id], navigate: true);

            return;
        }

        session()->flash('status', count($createdEntries).' rascunhos de entrada criados (1 por filial).');
        $this->redirectRoute('admin.stock.entries', navigate: true);
    }

    /**
     * Ponte Previsão -> Nova Entrada (M1.1).
     */
    public function createDraftEntryFromForecast(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);

        $this->authorize('supplies.receive');

        $forecastBranch = $this->resolveForecastBranch();
        if (! $forecastBranch) {
            session()->flash('error', 'Nenhuma filial ativa com módulo de estoque encontrada para gerar a entrada.');

            return;
        }

        $forecastDaysShown = is_numeric($this->forecastDays) ? max(1, min(30, (int) $this->forecastDays)) : 7;
        $forecastItems = app(\App\Services\Supply\ConsumptionForecastService::class)
            ->forecastForBranch($forecastBranch, $forecastDaysShown);

        $lines = [];
        foreach ($forecastItems as $row) {
            $key = 'forecast:'.$row['stock_item_id'];
            $qty = isset($this->quantities[$key]) && $this->quantities[$key] !== ''
                ? (float) $this->quantities[$key]
                : (float) $row['suggested_buy_purchase'];

            if ($qty <= 0) {
                continue;
            }

            $factor = max(0.001, (float) ($row['purchase_unit_factor'] ?: 1));
            $lastCost = $this->lastPostedCost($company->id, $forecastBranch->id, (int) $row['stock_item_id'], null);
            if ($lastCost === null) {
                $avg = BranchStockItem::withoutGlobalScopes()
                    ->where('branch_id', $forecastBranch->id)
                    ->where('stock_item_id', $row['stock_item_id'])
                    ->value('avg_cost');
                $lastCost = $avg !== null ? round((float) $avg * $factor, 4) : 0.0;
            }

            $lines[] = [
                'stock_item_id' => (int) $row['stock_item_id'],
                'product_id' => null,
                'purchase_unit_name' => $row['purchase_unit_name'] ?: $row['unit'],
                'purchase_unit_factor' => $factor,
                'quantity' => round($qty, 3),
                'unit_cost' => $lastCost,
            ];
        }

        if ($lines === []) {
            session()->flash('error', 'Nenhum item da previsão com quantidade positiva para gerar entrada.');

            return;
        }

        $entry = DB::transaction(function () use ($company, $forecastBranch, $lines, $forecastDaysShown) {
            $total = collect($lines)->sum(fn ($l) => $l['quantity'] * $l['unit_cost']);

            $entry = StockEntry::create([
                'company_id' => $company->id,
                'branch_id' => $forecastBranch->id,
                'supplier_id' => null,
                'entry_date' => now()->toDateString(),
                'total' => round($total, 2),
                'status' => 'draft',
                'source' => 'manual',
                'notes' => "Gerada pela previsão de consumo ({$forecastDaysShown}d)",
            ]);

            foreach ($lines as $line) {
                $entry->lines()->create(['company_id' => $company->id] + $line);
            }

            return $entry;
        });

        $this->redirectRoute('admin.stock.entries', ['edit' => $entry->id], navigate: true);
    }

    /**
     * Ponte Previsão -> Cotação (M1.1).
     */
    public function createQuoteFromForecast(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);
        abort_unless(config('stock.quotes_enabled', true), 404);

        $this->authorize('supplies.receive');

        $forecastBranch = $this->resolveForecastBranch();
        if (! $forecastBranch) {
            session()->flash('error', 'Nenhuma filial ativa encontrada para criar cotação.');

            return;
        }

        $forecastDaysShown = is_numeric($this->forecastDays) ? max(1, min(30, (int) $this->forecastDays)) : 7;
        $forecastItems = app(\App\Services\Supply\ConsumptionForecastService::class)
            ->forecastForBranch($forecastBranch, $forecastDaysShown);

        $items = [];
        foreach ($forecastItems as $row) {
            $key = 'forecast:'.$row['stock_item_id'];
            $qty = isset($this->quantities[$key]) && $this->quantities[$key] !== ''
                ? (float) $this->quantities[$key]
                : (float) $row['suggested_buy_purchase'];

            if ($qty <= 0) {
                continue;
            }

            $items[] = [
                'stock_item_id' => (int) $row['stock_item_id'],
                'quantity' => round($qty, 3),
            ];
        }

        if ($items === []) {
            session()->flash('error', 'Nenhum item da previsão com quantidade positiva para cotar.');

            return;
        }

        session()->put('stock.quote_prefill', [
            'company_id' => $company->id,
            'branch_id' => $forecastBranch->id,
            'title' => "Cotação previsão {$forecastDaysShown}d — ".now()->format('d/m/Y'),
            'items' => $items,
            'supplier_ids' => [],
        ]);

        $this->redirectRoute('admin.stock.quotes', ['branch' => $forecastBranch->id], navigate: true);
    }

    /**
     * Ponte Lista de Compras (por mínimo/par) -> Cotação (M1.1).
     */
    public function createQuoteFromShoppingList(?int $supplierId = null): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);
        abort_unless(config('stock.quotes_enabled', true), 404);

        $this->authorize('supplies.receive');

        $branches = $this->branches();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $targetBranchId = $lockedBranchId
            ?? $this->branchFilter
            ?? StockUserPreferences::defaultBranchId(auth()->user(), $company, $branches);

        if (! $targetBranchId) {
            session()->flash('error', 'Nenhuma filial ativa encontrada para criar cotação.');

            return;
        }

        $matching = $this->supplyItems()->flatten(1)->filter(function ($item) use ($supplierId, $targetBranchId) {
            if ($supplierId !== null && (int) $item->supplier_id !== $supplierId) {
                return false;
            }

            return ! $this->branchFilter || (int) $item->branch_id === $targetBranchId;
        });

        $byItem = [];
        $supplierIds = [];
        foreach ($matching as $item) {
            if (isset($this->quantities[$item->key]) && $this->quantities[$item->key] !== '' && (float) $this->quantities[$item->key] <= 0) {
                continue;
            }
            $qty = (float) $item->order_qty;
            if ($qty <= 0) {
                continue;
            }

            $itemId = (int) $item->item_id;
            $byItem[$itemId] = round(($byItem[$itemId] ?? 0.0) + $qty, 3);
            if ($item->supplier_id) {
                $supplierIds[(int) $item->supplier_id] = (int) $item->supplier_id;
            }
        }

        if ($byItem === []) {
            session()->flash('error', 'Nenhum insumo com quantidade positiva para cotar.');

            return;
        }

        $items = [];
        foreach ($byItem as $itemId => $qty) {
            $items[] = ['stock_item_id' => $itemId, 'quantity' => $qty];
        }

        session()->put('stock.quote_prefill', [
            'company_id' => $company->id,
            'branch_id' => $targetBranchId,
            'title' => 'Cotação lista de compras — '.now()->format('d/m/Y'),
            'items' => $items,
            'supplier_ids' => array_values($supplierIds),
        ]);

        $this->redirectRoute('admin.stock.quotes', ['branch' => $targetBranchId], navigate: true);
    }

    /** Texto para copiar / WhatsApp no modo previsão de consumo (M1.1). */
    public function forecastListText(): string
    {
        $forecastBranch = $this->resolveForecastBranch();
        if (! $forecastBranch) {
            return '';
        }

        $forecastDaysShown = is_numeric($this->forecastDays) ? max(1, min(30, (int) $this->forecastDays)) : 7;
        $forecastItems = app(\App\Services\Supply\ConsumptionForecastService::class)
            ->forecastForBranch($forecastBranch, $forecastDaysShown);

        $lines = ["📦 Previsão de compra ({$forecastDaysShown}d — {$forecastBranch->name}):"];
        $count = 0;

        foreach ($forecastItems as $row) {
            $key = 'forecast:'.$row['stock_item_id'];
            $qty = isset($this->quantities[$key]) && $this->quantities[$key] !== ''
                ? (float) $this->quantities[$key]
                : (float) $row['suggested_buy_purchase'];

            if ($qty <= 0) {
                continue;
            }

            $qtyFormatted = $qty == floor($qty)
                ? number_format($qty, 0, ',', '.')
                : rtrim(rtrim(number_format($qty, 3, ',', '.'), '0'), ',');
            $lines[] = '  • '.$row['name'].' ('.$qtyFormatted.' '.($row['purchase_unit_name'] ?: $row['unit']).')';
            $count++;
        }

        return $count > 0 ? implode("\n", $lines) : '';
    }

    private function resolveForecastBranch(): ?Branch
    {
        $company = app('current.company');
        $branches = $this->branches();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $forecastBranchId = $lockedBranchId ?? $this->branchFilter ?? $branches->first()?->id;

        return $forecastBranchId ? $branches->firstWhere('id', $forecastBranchId) : null;
    }

    public function openSupplierPhoneModal(int $supplierId): void
    {
        $this->authorize('suppliers.manage');

        $company = app('current.company');
        $supplier = Supplier::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($supplierId);

        $this->phoneSupplierId = $supplier->id;
        $this->phoneSupplierName = $supplier->name;
        $this->phoneInput = (string) ($supplier->phone ?? '');
        $this->resetErrorBag(['phoneInput']);
        $this->showPhoneModal = true;
    }

    public function saveSupplierPhone(): void
    {
        $this->authorize('suppliers.manage');

        $validated = $this->validate([
            'phoneInput' => ['required', 'string', 'max:20'],
        ], [
            'phoneInput.required' => 'Informe o telefone/WhatsApp do fornecedor.',
        ]);

        $company = app('current.company');
        $supplier = Supplier::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail((int) $this->phoneSupplierId);

        $supplier->update(['phone' => trim($validated['phoneInput'])]);

        $this->showPhoneModal = false;
        $this->phoneSupplierId = null;
        $this->phoneSupplierName = '';
        $this->phoneInput = '';
        session()->flash('status', "WhatsApp de '{$supplier->name}' atualizado.");
    }

    private function lastPostedCost(int $companyId, int $branchId, ?int $stockItemId, ?int $productId): ?float
    {
        $cost = StockEntryLine::withoutGlobalScopes()
            ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
            ->where('stock_entries.company_id', $companyId)
            ->where('stock_entries.branch_id', $branchId)
            ->where('stock_entries.status', 'posted')
            ->when($stockItemId !== null, fn ($q) => $q->where('stock_entry_lines.stock_item_id', $stockItemId))
            ->when($productId !== null, fn ($q) => $q->where('stock_entry_lines.product_id', $productId))
            ->orderByDesc('stock_entries.entry_date')
            ->orderByDesc('stock_entry_lines.id')
            ->value('stock_entry_lines.unit_cost');

        return $cost !== null ? (float) $cost : null;
    }

    /** Itens abaixo do mínimo agrupados por fornecedor. */
    public function supplyItems(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $allowedBranchIds = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($effectiveBranchId, fn ($q) => $q->whereKey($effectiveBranchId))
            ->pluck('id')
            ->all();

        if ($allowedBranchIds === []) {
            return collect();
        }

        $query = BranchStockItem::query()
            ->join('stock_items', 'stock_items.id', '=', 'branch_stock_item.stock_item_id')
            ->join('branches', 'branches.id', '=', 'branch_stock_item.branch_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'stock_items.default_supplier_id')
            ->where('branch_stock_item.company_id', $company->id)
            ->where('branches.company_id', $company->id)
            ->where('branches.active', true)
            ->whereIn('branch_stock_item.branch_id', $allowedBranchIds)
            ->whereNull('stock_items.deleted_at')
            ->where('stock_items.active', true)
            ->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->whereNotNull('branch_stock_item.min_quantity')
                        ->whereRaw('branch_stock_item.quantity <= branch_stock_item.min_quantity');
                })->orWhere('branch_stock_item.quantity', '<', 0);
            })
            ->select(
                'branch_stock_item.stock_item_id',
                'branch_stock_item.branch_id',
                'branches.name as branch_name',
                'branch_stock_item.quantity',
                'branch_stock_item.min_quantity',
                'branch_stock_item.par_quantity',
                'stock_items.name as item_name',
                'stock_items.unit',
                'stock_items.purchase_unit_name',
                'stock_items.purchase_unit_factor',
                'stock_items.default_supplier_id as supplier_id',
                'suppliers.name as supplier_name',
                'suppliers.phone as supplier_phone',
            )
            ->orderBy('suppliers.name')
            ->orderBy('stock_items.name')
            ->get();

        return $query->map(function ($row) {
            $key = 'supply:'.$row->stock_item_id.':'.$row->branch_id;
            $target = $row->par_quantity ?? $row->min_quantity ?? 0;
            $neededBase = max(0, (float) $target - (float) $row->quantity);
            $hasPurchaseUnit = trim((string) ($row->purchase_unit_name ?? '')) !== '';
            $rawFactor = (float) ($row->purchase_unit_factor ?: 1);
            $factor = ($hasPurchaseUnit && $rawFactor > 0) ? $rawFactor : 1.0;
            $purchaseUnit = $hasPurchaseUnit ? $row->purchase_unit_name : $row->unit;
            $neededPurchase = $hasPurchaseUnit
                ? round($neededBase / $factor, 3)
                : round($neededBase, 3);
            $qty = isset($this->quantities[$key]) && $this->quantities[$key] !== ''
                ? (float) $this->quantities[$key]
                : $neededPurchase;

            return (object) [
                'key' => $key,
                'item_id' => $row->stock_item_id,
                'branch_id' => $row->branch_id,
                'branch_name' => $row->branch_name,
                'item_name' => $row->item_name,
                'unit' => $row->unit,
                'purchase_unit_name' => $purchaseUnit,
                'purchase_unit_factor' => $factor,
                'quantity' => (float) $row->quantity,
                'min_quantity' => (float) $row->min_quantity,
                'par_quantity' => (float) $row->par_quantity,
                'quantity_formatted' => StockUnit::format((float) $row->quantity, $row->unit),
                'min_formatted' => StockUnit::format((float) $row->min_quantity, $row->unit),
                'needed' => $neededBase,
                'needed_purchase' => $neededPurchase,
                'order_qty' => $qty,
                'supplier_id' => $row->supplier_id,
                'supplier_name' => $row->supplier_name,
                'supplier_phone' => $row->supplier_phone,
                'type' => 'supply',
            ];
        })->groupBy('supplier_name');
    }

    /** Produtos com track_stock abaixo do mínimo, agrupados por filial. */
    public function productItems(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $branches = Branch::withModule('stock')->where('company_id', $company->id)
            ->where('active', true)
            ->when($effectiveBranchId, fn ($q) => $q->whereKey($effectiveBranchId))
            ->get();

        $rows = collect();

        foreach ($branches as $branch) {
            $low = app(StockService::class)->getLowStockProducts($branch);

            foreach ($low as $p) {
                // Produto sem mínimo configurado (min=0) e saldo não negativo não gera sugestão zerada.
                if ((float) $p->min_quantity <= 0 && (float) $p->quantity >= 0) {
                    continue;
                }

                $key = 'product:'.$p->id.':'.$branch->id;
                $needed = max(0, (float) $p->min_quantity - (float) $p->quantity);
                $qty = isset($this->quantities[$key]) && $this->quantities[$key] !== '' ? (float) $this->quantities[$key] : $needed;

                $rows->push((object) [
                    'key' => $key,
                    'product_id' => $p->id,
                    'branch_id' => $branch->id,
                    'branch_name' => $branch->name,
                    'item_name' => $p->name,
                    'unit' => 'un',
                    'quantity' => (float) $p->quantity,
                    'min_quantity' => (float) $p->min_quantity,
                    'quantity_formatted' => number_format((float) $p->quantity, 0, ',', '.'),
                    'min_formatted' => number_format((float) $p->min_quantity, 0, ',', '.'),
                    'needed' => $needed,
                    'order_qty' => $qty,
                    'supplier_id' => null,
                    'supplier_name' => null,
                    'supplier_phone' => null,
                    'type' => 'product',
                ]);
            }
        }

        return $rows->sortBy('item_name');
    }

    public function exportCsv(): mixed
    {
        $this->ensureSupplyStockModule();
        abort_unless(Gate::allows('supplies.view'), 403);

        if ($this->suggestionMode === 'forecast' && config('stock.forecast_enabled', true)) {
            $forecastBranch = $this->resolveForecastBranch();
            $days = is_numeric($this->forecastDays) ? max(1, min(30, (int) $this->forecastDays)) : 7;
            $items = $forecastBranch
                ? app(\App\Services\Supply\ConsumptionForecastService::class)->forecastForBranch($forecastBranch, $days)
                : collect();

            return StockCsvBuilder::streamDownload(
                "lista-compras-previsao-{$days}d.csv",
                ['filial', 'insumo', 'unidade', 'saldo_atual', 'previsto', 'sugestao_compra', 'unidade_compra', 'memoria'],
                function (callable $emit) use ($items, $forecastBranch): void {
                    foreach ($items as $row) {
                        $key = 'forecast:'.$row['stock_item_id'];
                        $qty = isset($this->quantities[$key]) && $this->quantities[$key] !== ''
                            ? (float) $this->quantities[$key]
                            : (float) $row['suggested_buy_purchase'];

                        $emit([
                            $forecastBranch?->name ?? '',
                            $row['name'],
                            $row['unit'],
                            StockCsvBuilder::decimal((float) $row['current_qty'], 3),
                            StockCsvBuilder::decimal((float) $row['projected_consumption'], 3),
                            StockCsvBuilder::decimal($qty, 3),
                            $row['purchase_unit_name'] ?: $row['unit'],
                            $row['explanation'],
                        ]);
                    }
                }
            );
        }

        $supplyGroups = $this->supplyItems();
        $productItems = $this->productItems();

        return StockCsvBuilder::streamDownload(
            'lista-compras.csv',
            ['tipo', 'fornecedor', 'filial', 'item', 'saldo_atual', 'minimo', 'quantidade_pedir', 'unidade_compra'],
            function (callable $emit) use ($supplyGroups, $productItems): void {
                foreach ($supplyGroups as $supplierName => $items) {
                    foreach ($items as $item) {
                        $emit([
                            'Insumo',
                            $supplierName ?: 'Sem fornecedor',
                            $item->branch_name ?? '',
                            $item->item_name,
                            StockCsvBuilder::decimal((float) $item->quantity, 3),
                            StockCsvBuilder::decimal((float) $item->min_quantity, 3),
                            StockCsvBuilder::decimal((float) $item->order_qty, 3),
                            $item->purchase_unit_name ?: $item->unit,
                        ]);
                    }
                }

                foreach ($productItems as $p) {
                    $emit([
                        'Revenda',
                        '',
                        $p->branch_name ?? '',
                        $p->item_name,
                        StockCsvBuilder::decimal((float) $p->quantity, 0),
                        StockCsvBuilder::decimal((float) $p->min_quantity, 0),
                        StockCsvBuilder::decimal((float) $p->order_qty, 0),
                        'un',
                    ]);
                }
            }
        );
    }

    public function branches(): Collection
    {
        return $this->stockEnabledBranches();
    }

    /** Normaliza telefone brasileiro para wa.me sem duplicar DDI 55. */
    public static function whatsappNumber(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }

        return strlen($digits) <= 11 ? '55'.$digits : $digits;
    }

    /** Texto para copiar / WhatsApp: lista completa de itens abaixo do mínimo. */
    public function listText(bool $forSupplier = false, ?int $supplierId = null): string
    {
        $supply = $this->supplyItems();
        $products = $this->productItems();
        $lines = [];

        foreach ($supply as $supplierName => $items) {
            if ($forSupplier && $supplierId !== null) {
                $first = $items->first();
                if ($first->supplier_id !== $supplierId) {
                    continue;
                }
            }

            $lines[] = ($supplierName ? '📦 '.$supplierName : '📦 Sem fornecedor').':';

            foreach ($items as $item) {
                $qtyFormatted = $item->order_qty == floor($item->order_qty)
                    ? number_format($item->order_qty, 0, ',', '.')
                    : rtrim(rtrim(number_format($item->order_qty, 3, ',', '.'), '0'), ',');
                $qty = $item->order_qty > 0
                    ? $qtyFormatted.' '.($item->purchase_unit_name ?: $item->unit)
                    : '— verificar';
                $lines[] = '  • '.$item->item_name.' ('.$qty.')';
            }

            $lines[] = '';
        }

        if (! $forSupplier && $products->isNotEmpty()) {
            $lines[] = '🛒 Produtos para repor:';

            foreach ($products as $p) {
                $qty = $p->order_qty > 0 ? number_format($p->order_qty, 0, ',', '.').' un' : '— verificar';
                $lines[] = '  • '.$p->item_name.' ('.$qty.')';
            }
        }

        return implode("\n", $lines);
    }

    public function render()
    {
        $company = app('current.company');
        $user = auth()->user();
        $isCompanyAdmin = $user?->isSuperAdmin() || $user?->isCompanyAdmin($company);
        $canReceive = Gate::allows('supplies.receive');
        $canManageSuppliers = Gate::allows('suppliers.manage');

        if (! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
            return view('livewire.admin.stock.shopping-list', [
                'disabled' => true,
                'isCompanyAdmin' => $isCompanyAdmin,
                'canReceive' => $canReceive,
                'canManageSuppliers' => $canManageSuppliers,
                'supplyGroups' => collect(),
                'productItems' => collect(),
                'branches' => collect(),
                'suppliers' => collect(),
            ])->layout('layouts.app', ['title' => 'Lista de compras']);
        }

        $supplyGroups = $this->supplyItems();
        $productItems = $this->productItems();

        $activeSupplierIds = $supplyGroups->flatten(1)->pluck('supplier_id')->filter()->unique()->values()->all();

        $suppliers = $activeSupplierIds !== []
            ? Supplier::where('company_id', $company->id)
                ->whereIn('id', $activeSupplierIds)
                ->whereNotNull('phone')
                ->orderBy('name')
                ->get(['id', 'name', 'phone'])
            : collect();

        $allPhoneSuppliers = $this->suggestionMode === 'forecast'
            ? Supplier::where('company_id', $company->id)
                ->whereNotNull('phone')
                ->where('phone', '!=', '')
                ->orderBy('name')
                ->get(['id', 'name', 'phone'])
            : $suppliers;

        $forecastItems = collect();
        $forecastBranchName = null;
        $forecastDaysShown = is_numeric($this->forecastDays) ? max(1, min(30, (int) $this->forecastDays)) : 7;
        if ($this->suggestionMode === 'forecast' && config('stock.forecast_enabled', true)) {
            $forecastBranch = $this->resolveForecastBranch();
            if ($forecastBranch) {
                $forecastBranchName = $forecastBranch->name;
                $forecastItems = app(\App\Services\Supply\ConsumptionForecastService::class)
                    ->forecastForBranch($forecastBranch, $forecastDaysShown);
            }
        }

        return view('livewire.admin.stock.shopping-list', [
            'disabled' => false,
            'isCompanyAdmin' => $isCompanyAdmin,
            'canReceive' => $canReceive,
            'canManageSuppliers' => $canManageSuppliers,
            'supplyGroups' => $supplyGroups,
            'productItems' => $productItems,
            'forecastItems' => $forecastItems,
            'forecastBranchName' => $forecastBranchName,
            'forecastDaysShown' => $forecastDaysShown,
            'branches' => $this->branches(),
            'suppliers' => $suppliers,
            'forecastSuppliers' => $allPhoneSuppliers,
        ])->layout('layouts.app', ['title' => 'Lista de compras']);
    }
}

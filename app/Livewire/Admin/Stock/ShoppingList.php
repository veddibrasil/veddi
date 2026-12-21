<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\Supplier;
use App\Services\Order\StockService;
use App\Support\Stock\StockUserPreferences;
use App\Support\StockUnit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

class ShoppingList extends Component
{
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
        $this->authorize('supplies.receive');

        $company = app('current.company');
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
                $qty = (float) ($p->order_qty > 0 ? $p->order_qty : max(1, $p->needed));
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
                $qty = (float) ($item->order_qty > 0 ? $item->order_qty : max(1, $item->needed_purchase));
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

        $createdEntries = [];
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

            $createdEntries[] = $entry;
        }

        if (count($createdEntries) === 1) {
            $this->redirectRoute('admin.stock.entries', ['edit' => $createdEntries[0]->id], navigate: true);

            return;
        }

        session()->flash('status', count($createdEntries).' rascunhos de entrada criados (1 por filial).');
        $this->redirectRoute('admin.stock.entries', navigate: true);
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

        $query = BranchStockItem::query()
            ->join('stock_items', 'stock_items.id', '=', 'branch_stock_item.stock_item_id')
            ->join('branches', 'branches.id', '=', 'branch_stock_item.branch_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'stock_items.default_supplier_id')
            ->where('branch_stock_item.company_id', $company->id)
            ->where('branches.company_id', $company->id)
            ->whereNull('stock_items.deleted_at')
            ->where('stock_items.active', true)
            ->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->whereNotNull('branch_stock_item.min_quantity')
                        ->whereRaw('branch_stock_item.quantity <= branch_stock_item.min_quantity');
                })->orWhere('branch_stock_item.quantity', '<', 0);
            })
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_stock_item.branch_id', $effectiveBranchId))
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
            $factor = (float) ($row->purchase_unit_factor ?: 1);
            $purchaseUnit = $row->purchase_unit_name ?: $row->unit;
            $neededPurchase = ($row->purchase_unit_name && $factor > 0)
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

    public function branches(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Branch::withModule('stock')->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get(['id', 'name']);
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

        $forecastItems = collect();
        $forecastBranchName = null;
        $forecastDaysShown = is_numeric($this->forecastDays) ? max(1, min(30, (int) $this->forecastDays)) : 7;
        if ($this->suggestionMode === 'forecast' && config('stock.forecast_enabled', true)) {
            $branches = $this->branches();
            $lockedBranchId = auth()->user()?->lockedBranchId($company);
            $forecastBranchId = $lockedBranchId ?? $this->branchFilter ?? $branches->first()?->id;
            $forecastBranch = $forecastBranchId ? $branches->firstWhere('id', $forecastBranchId) : null;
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
        ])->layout('layouts.app', ['title' => 'Lista de compras']);
    }
}

<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Supplier;
use App\Services\Order\StockService;
use App\Support\StockUnit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

class ShoppingList extends Component
{
    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    /** Quantidades editáveis pelo usuário: ['supply:{id}' => qty, 'product:{id}' => qty] */
    public array $quantities = [];

    public function mount(): void
    {
        if (! Gate::allows('supplies.view')) {
            abort(403);
        }
    }

    public function updatedBranchFilter(): void
    {
        $this->quantities = [];
    }

    /** Itens abaixo do mínimo agrupados por fornecedor. */
    public function supplyItems(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $query = BranchStockItem::query()
            ->join('stock_items', 'stock_items.id', '=', 'branch_stock_item.stock_item_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'stock_items.default_supplier_id')
            ->where('branch_stock_item.company_id', $company->id)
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

        $branches = Branch::where('company_id', $company->id)
            ->where('active', true)
            ->when($effectiveBranchId, fn ($q) => $q->whereKey($effectiveBranchId))
            ->get();

        $rows = collect();

        foreach ($branches as $branch) {
            $low = app(StockService::class)->getLowStockProducts($branch);

            foreach ($low as $p) {
                $key = 'product:'.$p->id.':'.$branch->id;
                $needed = max(0, (float) $p->min_quantity - (float) $p->quantity);
                $qty = isset($this->quantities[$key]) ? (float) $this->quantities[$key] : $needed;

                $rows->push((object) [
                    'key' => $key,
                    'product_id' => $p->id,
                    'branch_id' => $branch->id,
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

        return Branch::where('company_id', $company->id)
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
                $qty = $item->order_qty > 0
                    ? number_format($item->order_qty, 3, ',', '.').($item->purchase_unit_name ? ' '.$item->purchase_unit_name : ' '.$item->unit)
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

        if (! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
            return view('livewire.admin.stock.shopping-list', [
                'disabled' => true,
                'isCompanyAdmin' => $isCompanyAdmin,
                'canReceive' => $canReceive,
                'supplyGroups' => collect(),
                'productItems' => collect(),
                'branches' => collect(),
                'suppliers' => collect(),
            ])->layout('layouts.app', ['title' => 'Lista de Compras']);
        }

        $supplyGroups = $this->supplyItems();
        $productItems = $this->productItems();

        $suppliers = Supplier::where('company_id', $company->id)
            ->whereNotNull('phone')
            ->orderBy('name')
            ->get(['id', 'name', 'phone']);

        return view('livewire.admin.stock.shopping-list', [
            'disabled' => false,
            'isCompanyAdmin' => $isCompanyAdmin,
            'canReceive' => $canReceive,
            'supplyGroups' => $supplyGroups,
            'productItems' => $productItems,
            'branches' => $this->branches(),
            'suppliers' => $suppliers,
        ])->layout('layouts.app', ['title' => 'Lista de Compras']);
    }
}

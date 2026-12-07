<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Movements extends Component
{
    use WithPagination;

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    #[Url(as: 'item')]
    public ?int $itemFilter = null;

    #[Url(as: 'type')]
    public string $typeFilter = '';

    #[Url(as: 'from')]
    public string $fromFilter = '';

    #[Url(as: 'to')]
    public string $toFilter = '';

    #[Url(as: 'order')]
    public ?int $orderFilter = null;

    public function mount(): void
    {
        if (! Gate::allows('supplies.view')) {
            abort(403);
        }
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingItemFilter(): void
    {
        $this->resetPage();
    }

    public function updatingTypeFilter(): void
    {
        $this->resetPage();
    }

    public function updatingFromFilter(): void
    {
        $this->resetPage();
    }

    public function updatingToFilter(): void
    {
        $this->resetPage();
    }

    public function updatingOrderFilter(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->branchFilter = null;
        $this->itemFilter = null;
        $this->typeFilter = '';
        $this->fromFilter = '';
        $this->toFilter = '';
        $this->orderFilter = null;
        $this->resetPage();
    }

    public function branches()
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Branch::where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get();
    }

    public function render()
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;
        $showCost = Gate::allows('supplies.manage') || Gate::allows('supplies.receive');

        $query = StockItemMovement::with(['stockItem', 'branch', 'user', 'order'])
            ->where('company_id', $company->id)
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($this->itemFilter, fn ($q) => $q->where('stock_item_id', $this->itemFilter))
            ->when($this->typeFilter, fn ($q) => $q->where('type', $this->typeFilter))
            ->when($this->fromFilter, fn ($q) => $q->whereDate('created_at', '>=', $this->fromFilter))
            ->when($this->toFilter, fn ($q) => $q->whereDate('created_at', '<=', $this->toFilter))
            ->when($this->orderFilter, fn ($q) => $q->where('order_id', $this->orderFilter))
            ->latest();

        $stockItems = StockItem::where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $types = [
            StockItemMovement::TYPE_SALE => 'Venda',
            StockItemMovement::TYPE_SALE_RESTORE => 'Devolução de venda',
            StockItemMovement::TYPE_PURCHASE => 'Compra',
            StockItemMovement::TYPE_PURCHASE_REVERSAL => 'Estorno de compra',
            StockItemMovement::TYPE_COUNT => 'Contagem',
            StockItemMovement::TYPE_LOSS => 'Perda',
            StockItemMovement::TYPE_LOSS_REVERSAL => 'Estorno de perda',
            StockItemMovement::TYPE_ADJUST => 'Ajuste',
            StockItemMovement::TYPE_TRANSFER_IN => 'Transferência entrada',
            StockItemMovement::TYPE_TRANSFER_OUT => 'Transferência saída',
        ];

        $user = auth()->user();
        $canViewOrders = $user?->isSuperAdmin() || $user?->hasPermission('orders.view', $company);
        $canViewEntries = $user?->isSuperAdmin() || (\App\Http\Middleware\CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager']) && Gate::any(['supplies.receive', 'supplies.view']));
        $canViewCounts = $user?->isSuperAdmin() || (\App\Http\Middleware\CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager', 'cozinha', 'bar']) && Gate::any(['supplies.count', 'supplies.view']));
        $hasFilters = $this->branchFilter !== null
            || $this->itemFilter !== null
            || $this->typeFilter !== ''
            || $this->fromFilter !== ''
            || $this->toFilter !== ''
            || $this->orderFilter !== null;

        return view('livewire.admin.stock.movements', [
            'movements' => $query->paginate(30),
            'branches' => $this->branches(),
            'stockItems' => $stockItems,
            'types' => $types,
            'showCost' => $showCost,
            'canViewOrders' => $canViewOrders,
            'canViewEntries' => $canViewEntries,
            'canViewCounts' => $canViewCounts,
            'hasFilters' => $hasFilters,
        ])->layout('layouts.app', ['title' => 'Extrato de Estoque']);
    }
}

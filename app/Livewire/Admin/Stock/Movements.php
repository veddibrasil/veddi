<?php

namespace App\Livewire\Admin\Stock;

use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Support\Stock\StockCsvBuilder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Movements extends Component
{
    use EnsuresSupplyStockModule;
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
        $this->ensureSupplyStockModule();

        if (! Gate::allows('supplies.view')) {
            abort(403);
        }
    }

    private function validDate(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);

        return $parsed && $parsed->format('Y-m-d') === $trimmed ? $trimmed : null;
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

    public function exportCsv(): mixed
    {
        if (! Gate::allows('supplies.view')) {
            abort(403);
        }

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;
        $showCost = Gate::allows('supplies.manage') || Gate::allows('supplies.receive');

        $from = $this->validDate($this->fromFilter);
        $to = $this->validDate($this->toFilter);

        $query = StockItemMovement::with(['stockItem', 'branch', 'user'])
            ->where('company_id', $company->id)
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($this->itemFilter, fn ($q) => $q->where('stock_item_id', $this->itemFilter))
            ->when($this->typeFilter, fn ($q) => $q->where('type', $this->typeFilter))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->when($this->orderFilter, fn ($q) => $q->where('order_id', $this->orderFilter));

        $header = ['data', 'item', 'unidade', 'filial', 'tipo', 'quantidade', 'saldo_apos'];
        if ($showCost) {
            $header[] = 'custo_unitario';
        }
        $header = array_merge($header, ['pedido_id', 'motivo', 'observacoes', 'usuario']);

        return StockCsvBuilder::streamDownload('extrato-estoque.csv', $header, function (callable $emit) use ($query, $showCost): void {
            foreach ($query->lazyByIdDesc(500) as $mov) {
                $line = [
                    $mov->created_at?->format('Y-m-d H:i:s') ?? '',
                    $mov->stockItem?->name ?? '',
                    $mov->stockItem?->unit ?? '',
                    $mov->branch?->name ?? '',
                    $mov->type,
                    StockCsvBuilder::decimal((float) $mov->quantity, 3),
                    $mov->quantity_after !== null ? StockCsvBuilder::decimal((float) $mov->quantity_after, 3) : '',
                ];
                if ($showCost) {
                    $line[] = $mov->unit_cost !== null ? StockCsvBuilder::decimal((float) $mov->unit_cost, 6) : '';
                }
                $line[] = $mov->order_id ?? '';
                $line[] = $mov->reason ?? '';
                $line[] = $mov->notes ?? '';
                $line[] = $mov->user?->name ?? '';
                $emit($line);
            }
        });
    }

    public function branches()
    {
        return $this->stockEnabledBranches();
    }

    public function render()
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;
        $showCost = Gate::allows('supplies.manage') || Gate::allows('supplies.receive');

        $from = $this->validDate($this->fromFilter);
        $to = $this->validDate($this->toFilter);

        $query = StockItemMovement::with(['stockItem', 'branch', 'user', 'order'])
            ->where('company_id', $company->id)
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($this->itemFilter, fn ($q) => $q->where('stock_item_id', $this->itemFilter))
            ->when($this->typeFilter, fn ($q) => $q->where('type', $this->typeFilter))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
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

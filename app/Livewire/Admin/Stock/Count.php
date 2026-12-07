<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Count extends Component
{
    use WithPagination;

    // List mode
    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    // Active count
    #[Locked]
    public ?int $countId = null;

    public bool $countOpen = false;

    // Create form
    public string $new_branch_id = '';

    public string $new_scope = '';

    public bool $new_blind = false;

    // Per-item counting: [ line_id => counted_value ]
    public array $counted = [];

    #[Locked]
    public bool $canCount = false;

    public function mount(): void
    {
        $this->canCount = Gate::allows('supplies.count');

        if (! Gate::allows('supplies.view') && ! $this->canCount) {
            abort(403);
        }

        $this->new_branch_id = (string) ($this->branches()->first()?->id ?? '');
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->branchFilter = null;
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->authorize('supplies.count');

        $this->new_branch_id = (string) ($this->branches()->first()?->id ?? '');
        $this->new_scope = '';
        $this->new_blind = false;
        $this->resetErrorBag();
        Flux::modal('new-count')->show();
    }

    public function createCount(): void
    {
        $this->authorize('supplies.count');

        $this->validate([
            'new_branch_id' => ['required', 'integer'],
        ]);

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $branch = Branch::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->findOrFail($this->new_branch_id);

        $count = StockCount::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'scope' => $this->new_scope ?: null,
            'blind' => $this->new_blind,
            'status' => 'open',
        ]);

        // Popula as linhas com expected = saldo atual por item ativo da filial.
        // Sem filtro de local (contagem geral), inclui todos os itens ativos da empresa
        // mesmo sem pivot prévio, para viabilizar a contagem inicial (§14).
        $pivots = BranchStockItem::where('branch_id', $branch->id)
            ->when($this->new_scope, fn ($q) => $q->where('location', $this->new_scope))
            ->with('stockItem')
            ->get()
            ->keyBy('stock_item_id');

        if ($this->new_scope) {
            foreach ($pivots as $pivot) {
                if (! $pivot->stockItem || ! $pivot->stockItem->active) {
                    continue;
                }

                $count->lines()->create([
                    'stock_item_id' => $pivot->stock_item_id,
                    'expected' => $pivot->quantity,
                    'counted' => null,
                    'counted_at' => null,
                ]);
            }
        } else {
            $activeItems = StockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where('active', true)
                ->orderBy('name')
                ->get(['id']);

            foreach ($activeItems as $item) {
                $pivot = $pivots->get($item->id);
                $count->lines()->create([
                    'stock_item_id' => $item->id,
                    'expected' => $pivot ? $pivot->quantity : 0,
                    'counted' => null,
                    'counted_at' => null,
                ]);
            }
        }

        $this->openCount($count->id);
        Flux::modal('new-count')->close();
        session()->flash('status', 'Contagem iniciada.');
    }

    public function openCount(int $id): void
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $count = StockCount::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->find($id);
        abort_unless($count !== null, 404);

        $this->countId = $count->id;
        $this->countOpen = true;
        $this->counted = [];

        $lines = StockCountLine::where('stock_count_id', $count->id)->get();
        foreach ($lines as $line) {
            $this->counted[$line->id] = $line->counted !== null ? (string) $line->counted : '';
        }
    }

    public function closeCountPanel(): void
    {
        $this->countOpen = false;
        $this->countId = null;
        $this->counted = [];
    }

    public function saveLine(int $lineId): void
    {
        $this->authorize('supplies.count');

        $count = $this->activeCount();
        if (! $count) {
            return;
        }

        $value = $this->counted[$lineId] ?? '';

        if ($value === '' || ! is_numeric($value)) {
            return;
        }

        $line = StockCountLine::where('stock_count_id', $count->id)
            ->findOrFail($lineId);

        // §6.8: expected é o saldo no momento em que o item é contado (vendas durante a contagem não viram diferença falsa).
        $liveQty = BranchStockItem::withoutGlobalScopes()
            ->where('branch_id', $count->branch_id)
            ->where('stock_item_id', $line->stock_item_id)
            ->value('quantity');

        $line->update([
            'expected' => $liveQty !== null ? (float) $liveQty : 0.0,
            'counted' => (float) $value,
            'counted_at' => now(),
        ]);

        session()->flash('status', 'Item salvo.');
    }

    public function closeCount(): void
    {
        $this->authorize('supplies.count');

        $count = $this->activeCount();
        if (! $count) {
            return;
        }

        $closed = DB::transaction(function () use ($count) {
            $count = StockCount::withoutGlobalScopes()->lockForUpdate()->findOrFail($count->id);
            if ($count->status !== 'open') {
                return false;
            }

            $lines = $count->lines()->with('stockItem')->get();

            foreach ($lines as $line) {
                if ($line->counted === null) {
                    continue;
                }

                $pivot = BranchStockItem::withoutGlobalScopes()
                    ->where('branch_id', $count->branch_id)
                    ->where('stock_item_id', $line->stock_item_id)
                    ->lockForUpdate()
                    ->first();

                if (! $pivot) {
                    $pivot = BranchStockItem::withoutGlobalScopes()->create([
                        'company_id' => $count->company_id,
                        'branch_id' => $count->branch_id,
                        'stock_item_id' => $line->stock_item_id,
                        'quantity' => 0,
                        'avg_cost' => null,
                    ]);
                }

                // expected = saldo no momento em que o item foi contado (§6.8)
                $expected = (float) $line->expected;
                $counted = (float) $line->counted;
                $diff = round($counted - $expected, 3);

                $newQty = round((float) $pivot->quantity + $diff, 3);
                $pivot->update([
                    'quantity' => $newQty,
                    'last_counted_at' => $line->counted_at ?? now(),
                ]);

                StockItemMovement::create([
                    'company_id' => $count->company_id,
                    'branch_id' => $count->branch_id,
                    'stock_item_id' => $line->stock_item_id,
                    'type' => StockItemMovement::TYPE_COUNT,
                    'quantity' => $diff,
                    'quantity_after' => $newQty,
                    'unit_cost' => $pivot->avg_cost,
                    'stock_count_id' => $count->id,
                    'user_id' => auth()->id(),
                ]);
            }

            $count->update([
                'status' => 'closed',
                'closed_at' => now(),
                'closed_by' => auth()->id(),
            ]);

            return true;
        });

        if (! $closed) {
            return;
        }

        // Contagem pode ter reposto itens zerados → recalcula pausas por insumo.
        \App\Jobs\PauseProductsBySupplyJob::dispatch($count->branch_id, $count->company_id)->afterCommit();

        $this->countOpen = false;
        $this->countId = null;
        $this->counted = [];
        session()->flash('status', 'Contagem fechada. Saldos ajustados.');
    }

    public function discardCount(int $id): void
    {
        $this->authorize('supplies.count');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $count = StockCount::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'open')
            ->findOrFail($id);

        $count->lines()->delete();
        $count->delete();

        if ($this->countId === $id) {
            $this->countOpen = false;
            $this->countId = null;
        }

        session()->flash('status', 'Contagem descartada.');
    }

    private function activeCount(): ?StockCount
    {
        if (! $this->countId) {
            return null;
        }

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return StockCount::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'open')
            ->find($this->countId);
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

        $counts = StockCount::with(['branch'])
            ->where('company_id', $company->id)
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->latest()
            ->paginate(15);

        $activeCountLines = null;
        $activeCount = null;

        if ($this->countOpen && $this->countId) {
            $activeCount = StockCount::with(['branch'])
                ->where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->find($this->countId);

            if ($activeCount) {
                $activeCountLines = StockCountLine::with('stockItem')
                    ->where('stock_count_id', $activeCount->id)
                    ->get();
            }
        }

        return view('livewire.admin.stock.count', [
            'counts' => $counts,
            'branches' => $this->branches(),
            'activeCount' => $activeCount,
            'activeCountLines' => $activeCountLines,
            'hasFilters' => $this->branchFilter !== null,
        ])->layout('layouts.app', ['title' => 'Contagem de Estoque']);
    }
}

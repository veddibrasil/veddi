<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Losses extends Component
{
    use WithPagination;

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    #[Url(as: 'item')]
    public ?int $itemFilter = null;

    // Form
    public bool $showForm = false;

    public string $form_branch_id = '';

    public ?int $form_stock_item_id = null;

    public string $form_quantity = '';

    public string $form_reason = '';

    public string $form_notes = '';

    #[Locked]
    public bool $canLoss = false;

    #[Locked]
    public bool $canManage = false;

    public function mount(): void
    {
        $this->canLoss = Gate::allows('supplies.loss');
        $this->canManage = Gate::allows('supplies.manage');

        if (! Gate::allows('supplies.view') && ! $this->canLoss) {
            abort(403);
        }

        $this->form_branch_id = (string) $this->branches()->first()?->id ?? '';
    }

    protected function rules(): array
    {
        return [
            'form_branch_id' => ['required', 'integer'],
            'form_stock_item_id' => ['required', 'integer'],
            'form_quantity' => ['required', 'numeric', 'min:0.001'],
            'form_reason' => ['required', 'string', 'max:200'],
            'form_notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function openForm(): void
    {
        $this->authorize('supplies.loss');

        $this->form_branch_id = (string) $this->branches()->first()?->id ?? '';
        $this->form_stock_item_id = null;
        $this->form_quantity = '';
        $this->form_reason = '';
        $this->form_notes = '';
        $this->showForm = true;
    }

    public function saveLoss(): void
    {
        $this->authorize('supplies.loss');
        $this->validate();

        $company = app('current.company');

        $item = StockItem::where('company_id', $company->id)
            ->findOrFail($this->form_stock_item_id);

        $branch = Branch::where('company_id', $company->id)
            ->findOrFail($this->form_branch_id);

        $qty = (float) $this->form_quantity;

        DB::transaction(function () use ($company, $branch, $item, $qty) {
            $pivot = BranchStockItem::where('branch_id', $branch->id)
                ->where('stock_item_id', $item->id)
                ->lockForUpdate()
                ->first();

            $currentQty = $pivot ? (float) $pivot->quantity : 0.0;
            $newQty = round($currentQty - $qty, 3);

            if ($pivot) {
                $pivot->update(['quantity' => $newQty]);
            } else {
                BranchStockItem::create([
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'stock_item_id' => $item->id,
                    'quantity' => $newQty,
                    'avg_cost' => null,
                ]);
            }

            StockItemMovement::create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'stock_item_id' => $item->id,
                'type' => StockItemMovement::TYPE_LOSS,
                'quantity' => -$qty,
                'quantity_after' => $newQty,
                'unit_cost' => $pivot?->avg_cost ?? 0,
                'user_id' => auth()->id(),
                'reason' => $this->form_reason,
                'notes' => $this->form_notes ?: null,
            ]);
        });

        $this->showForm = false;
        $this->dispatch('notify', message: 'Perda lançada.');
    }

    public function reverseLoss(int $movementId): void
    {
        $this->authorize('supplies.loss');

        $company = app('current.company');

        $movement = StockItemMovement::where('company_id', $company->id)
            ->where('type', StockItemMovement::TYPE_LOSS)
            ->findOrFail($movementId);

        // Verifica que não foi revertido ainda (sem loss_reversal com mesmo user/branch/item próximo)
        $qty = abs((float) $movement->quantity);

        DB::transaction(function () use ($company, $movement, $qty) {
            $pivot = BranchStockItem::where('branch_id', $movement->branch_id)
                ->where('stock_item_id', $movement->stock_item_id)
                ->lockForUpdate()
                ->first();

            $currentQty = $pivot ? (float) $pivot->quantity : 0.0;
            $newQty = round($currentQty + $qty, 3);

            if ($pivot) {
                $pivot->update(['quantity' => $newQty]);
            } else {
                BranchStockItem::create([
                    'company_id' => $company->id,
                    'branch_id' => $movement->branch_id,
                    'stock_item_id' => $movement->stock_item_id,
                    'quantity' => $newQty,
                    'avg_cost' => null,
                ]);
            }

            StockItemMovement::create([
                'company_id' => $company->id,
                'branch_id' => $movement->branch_id,
                'stock_item_id' => $movement->stock_item_id,
                'type' => StockItemMovement::TYPE_LOSS_REVERSAL,
                'quantity' => $qty,
                'quantity_after' => $newQty,
                'unit_cost' => $movement->unit_cost,
                'user_id' => auth()->id(),
                'reason' => "Estorno da perda #{$movement->id}",
            ]);
        });

        $this->dispatch('notify', message: 'Perda estornada.');
    }

    public function branches()
    {
        return Branch::where('company_id', app('current.company')->id)
            ->where('active', true)
            ->orderBy('name')
            ->get();
    }

    public function render()
    {
        $company = app('current.company');

        $query = StockItemMovement::with(['stockItem', 'branch', 'user'])
            ->where('company_id', $company->id)
            ->whereIn('type', [StockItemMovement::TYPE_LOSS, StockItemMovement::TYPE_LOSS_REVERSAL])
            ->when($this->branchFilter, fn ($q) => $q->where('branch_id', $this->branchFilter))
            ->when($this->itemFilter, fn ($q) => $q->where('stock_item_id', $this->itemFilter))
            ->latest();

        $stockItems = StockItem::where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit']);

        return view('livewire.admin.stock.losses', [
            'movements' => $query->paginate(20),
            'branches' => $this->branches(),
            'stockItems' => $stockItems,
        ]);
    }
}

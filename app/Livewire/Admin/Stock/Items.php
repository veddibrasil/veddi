<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\OrderSupplyRule;
use App\Models\RecipeLine;
use App\Models\StockEntryLine;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Models\Supplier;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Items extends Component
{
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'search')]
    public string $search = '';

    public string $kindFilter = '';

    public ?int $branchFilter = null;

    // Form
    #[Locked]
    public ?int $editingId = null;

    public string $form_name = '';

    public string $form_kind = 'ingredient';

    public string $form_unit = 'un';

    public string $form_purchase_unit_name = '';

    public string $form_purchase_unit_factor = '1';

    public string $form_barcode = '';

    public ?int $form_supplier_id = null;

    public bool $form_active = true;

    // CSV
    public mixed $csvFile = null;

    public string $csvError = '';

    public string $csvSuccess = '';

    #[Locked]
    public bool $canManage = false;

    protected function rules(): array
    {
        return [
            'form_name' => ['required', 'string', 'max:150'],
            'form_kind' => ['required', 'in:ingredient,packaging,cleaning,disposable,other'],
            'form_unit' => ['required', 'in:un,g,ml'],
            'form_purchase_unit_name' => ['nullable', 'string', 'max:50'],
            'form_purchase_unit_factor' => ['required', 'numeric', 'min:0.001'],
            'form_barcode' => ['nullable', 'string', 'max:60'],
            'form_supplier_id' => ['nullable', 'integer'],
            'form_active' => ['boolean'],
        ];
    }

    protected function messages(): array
    {
        return [
            'form_name.required' => 'Informe o nome do item.',
            'form_kind.required' => 'Selecione o tipo.',
            'form_unit.required' => 'Selecione a unidade.',
        ];
    }

    public function mount(): void
    {
        $user = auth()->user();
        if (! $user->isSuperAdmin()) {
            $company = app()->bound('current.company') ? app('current.company') : null;
            $canView = $user->hasPermission('supplies.view', $company) || $user->hasPermission('stock.view', $company);
            abort_unless($company && $canView, 403);
            $this->canManage = $user->hasPermission('supplies.manage', $company);
        } else {
            $this->canManage = true;
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingKindFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->kindFilter = '';
        $this->branchFilter = null;
        $this->resetPage();
    }

    public function openCreate(): void
    {
        abort_unless($this->canManage, 403);
        $this->editingId = null;
        $this->form_name = '';
        $this->form_kind = 'ingredient';
        $this->form_unit = 'un';
        $this->form_purchase_unit_name = '';
        $this->form_purchase_unit_factor = '1';
        $this->form_barcode = '';
        $this->form_supplier_id = null;
        $this->form_active = true;
        $this->resetErrorBag();
        Flux::modal('item-form')->show();
    }

    public function edit(int $id): void
    {
        abort_unless($this->canManage, 403);
        $item = $this->findItem($id);
        $this->editingId = $item->id;
        $this->form_name = $item->name;
        $this->form_kind = $item->kind;
        $this->form_unit = $item->unit;
        $this->form_purchase_unit_name = (string) ($item->purchase_unit_name ?? '');
        $this->form_purchase_unit_factor = (string) ($item->purchase_unit_factor ?? '1');
        $this->form_barcode = (string) ($item->barcode ?? '');
        $this->form_supplier_id = $item->default_supplier_id;
        $this->form_active = (bool) $item->active;
        $this->resetErrorBag();
        Flux::modal('item-form')->show();
    }

    public function save(): void
    {
        abort_unless($this->canManage, 403);
        $data = $this->validate($this->rules(), $this->messages());

        $company = $this->currentCompany();

        // §8.2: nome único por empresa.
        $nameExists = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('name', $data['form_name'])
            ->when($this->editingId, fn ($q) => $q->where('id', '!=', $this->editingId))
            ->exists();

        if ($nameExists) {
            $this->addError('form_name', 'Já existe um item com este nome nesta empresa.');

            return;
        }

        if ($data['form_supplier_id'] !== null) {
            $supplierBelongs = Supplier::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($data['form_supplier_id'])
                ->exists();
            abort_unless($supplierBelongs, 403);
        }

        $fill = [
            'company_id' => $company->id,
            'name' => $data['form_name'],
            'kind' => $data['form_kind'],
            'unit' => $data['form_unit'],
            'purchase_unit_name' => $data['form_purchase_unit_name'] ?: null,
            'purchase_unit_factor' => $data['form_purchase_unit_factor'],
            'barcode' => $data['form_barcode'] ?: null,
            'default_supplier_id' => $data['form_supplier_id'],
            'active' => $data['form_active'],
        ];

        if ($this->editingId) {
            $item = $this->findItem($this->editingId);
            // Unidade não muda após primeiro movimento.
            if (StockItemMovement::withoutGlobalScopes()->where('stock_item_id', $item->id)->exists()) {
                unset($fill['unit']);
            }
            $item->update($fill);
            session()->flash('status', 'Item atualizado.');
        } else {
            StockItem::create($fill);
            session()->flash('status', 'Item criado.');
        }

        $this->editingId = null;
        Flux::modal('item-form')->close();
    }

    public function archive(int $id): void
    {
        abort_unless($this->canManage, 403);
        $item = $this->findItem($id);

        // §8.2: nos dois casos (excluir ou arquivar), sai das receitas e regras de embalagem.
        RecipeLine::withoutGlobalScopes()->where('stock_item_id', $item->id)->delete();
        OrderSupplyRule::withoutGlobalScopes()->where('stock_item_id', $item->id)->delete();

        $hasHistory = StockItemMovement::withoutGlobalScopes()->where('stock_item_id', $item->id)->exists()
            || StockEntryLine::withoutGlobalScopes()->where('stock_item_id', $item->id)->exists();

        if ($hasHistory) {
            $item->delete(); // soft delete
            session()->flash('status', 'Item arquivado e removido das fichas e regras.');
        } else {
            $item->forceDelete();
            session()->flash('status', 'Item removido.');
        }
    }

    public function importCsv(): void
    {
        abort_unless($this->canManage, 403);
        $this->csvError = '';
        $this->csvSuccess = '';

        $this->validate(['csvFile' => ['required', 'file', 'mimes:csv,txt', 'max:1024']]);

        $path = $this->csvFile->getRealPath();
        $company = $this->currentCompany();
        $suppliers = Supplier::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->pluck('id', 'name');

        $handle = fopen($path, 'r');
        if (! $handle) {
            $this->csvError = 'Não foi possível ler o arquivo.';

            return;
        }

        $header = null;
        $count = 0;
        $errors = [];
        $kindMap = [
            'ingrediente' => 'ingredient', 'embalagem' => 'packaging',
            'limpeza' => 'cleaning', 'descartavel' => 'disposable',
            'descartável' => 'disposable', 'outro' => 'other',
        ];
        $unitMap = ['un' => 'un', 'g' => 'g', 'ml' => 'ml', 'kg' => 'g', 'l' => 'ml'];

        while (($row = fgetcsv($handle, 0, ',')) !== false) {
            if ($header === null) {
                $header = array_map(fn ($h) => mb_strtolower(trim($h)), $row);

                continue;
            }
            if ($count >= 500) {
                $errors[] = 'Limite de 500 linhas atingido.';
                break;
            }
            $r = array_combine($header, $row);
            if (! $r) {
                continue;
            }

            $name = trim($r['nome'] ?? '');
            if ($name === '') {
                continue;
            }

            // Neutraliza células com fórmula na exportação; na importação só lemos.
            $kind = $kindMap[mb_strtolower(trim($r['tipo'] ?? 'ingrediente'))] ?? 'ingredient';
            $rawUnit = mb_strtolower(trim($r['unidade'] ?? 'un'));
            $unit = $unitMap[$rawUnit] ?? 'un';
            $factor = (float) str_replace(',', '.', $r['fator_compra'] ?? '1') ?: 1.0;
            $supplierId = $suppliers[trim($r['fornecedor'] ?? '')] ?? null;

            $existingItem = StockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('name', $name)
                ->first();

            $payload = [
                'kind' => $kind,
                'unit' => $unit,
                'purchase_unit_name' => trim($r['unidade_compra'] ?? '') ?: null,
                'purchase_unit_factor' => $factor,
                'default_supplier_id' => $supplierId,
                'active' => true,
            ];

            if ($existingItem) {
                if (StockItemMovement::withoutGlobalScopes()->where('stock_item_id', $existingItem->id)->exists()) {
                    unset($payload['unit']);
                }
                $existingItem->update($payload);
            } else {
                StockItem::create(['company_id' => $company->id, 'name' => $name] + $payload);
            }
            $count++;
        }
        fclose($handle);

        if (! empty($errors)) {
            $this->csvError = implode(' ', $errors);
        } else {
            $this->csvSuccess = "{$count} itens importados/atualizados.";
        }
        $this->csvFile = null;
    }

    public function exportCsv(): mixed
    {
        $user = auth()->user();
        $company = $this->currentCompany();
        if (! $user->isSuperAdmin()) {
            abort_unless($user->hasPermission('supplies.view', $company) || $user->hasPermission('stock.view', $company), 403);
        }

        $lockedBranchId = $user->lockedBranchId($company);
        $items = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->with(['defaultSupplier', 'branchPivots' => function ($q) use ($lockedBranchId) {
                if ($lockedBranchId !== null) {
                    $q->where('branch_id', $lockedBranchId);
                }
            }])
            ->orderBy('name')
            ->get();

        $rows = [['nome', 'tipo', 'unidade', 'unidade_compra', 'fator_compra', 'fornecedor', 'saldo_total']];
        foreach ($items as $item) {
            $cell = fn ($v) => preg_match('/^[=+\-@]/', (string) $v) ? "'{$v}" : $v;
            $total = $item->branchPivots->sum('quantity');
            $rows[] = [
                $cell($item->name),
                $cell($item->kind),
                $item->unit,
                $cell($item->purchase_unit_name ?? ''),
                $item->purchase_unit_factor,
                $cell($item->defaultSupplier?->name ?? ''),
                $total,
            ];
        }

        return response()->streamDownload(function () use ($rows) {
            $handle = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
            fclose($handle);
        }, 'itens-estoque.csv', ['Content-Type' => 'text/csv']);
    }

    private function findItem(int $id): StockItem
    {
        $item = StockItem::withoutGlobalScopes()->findOrFail($id);
        abort_unless($item->company_id === $this->currentCompany()->id, 404);

        return $item;
    }

    private function currentCompany(): \App\Models\Company
    {
        return app()->bound('current.company') ? app('current.company') : auth()->user()->companies()->firstOrFail();
    }

    public function render()
    {
        $company = $this->currentCompany();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get();

        $suppliers = Supplier::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->orderBy('name')
            ->get();

        $pivotBranchIds = $effectiveBranchId
            ? [$effectiveBranchId]
            : $branches->pluck('id')->all();

        $query = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->with(['defaultSupplier', 'branchPivots' => function ($q) use ($pivotBranchIds) {
                $q->whereIn('branch_id', $pivotBranchIds);
            }]);

        if ($this->search) {
            $query->where('name', 'like', '%'.$this->search.'%');
        }
        if ($this->kindFilter) {
            $query->where('kind', $this->kindFilter);
        }
        if ($effectiveBranchId) {
            $query->whereHas('branchPivots', fn ($q) => $q->where('branch_id', $effectiveBranchId));
        }

        $items = $query->orderBy('name')->paginate(25);

        $kinds = [
            'ingredient' => 'Ingrediente',
            'packaging' => 'Embalagem',
            'cleaning' => 'Limpeza',
            'disposable' => 'Descartável',
            'other' => 'Outro',
        ];

        $canViewMovements = auth()->user()?->isSuperAdmin()
            || auth()->user()?->hasPermission('supplies.view', $company);

        $hasFilters = $this->search !== '' || $this->kindFilter !== '' || $this->branchFilter !== null;

        return view('livewire.admin.stock.items', compact('items', 'branches', 'suppliers', 'kinds', 'canViewMovements', 'hasFilters'))
            ->layout('layouts.app', ['title' => 'Itens de Estoque']);
    }
}

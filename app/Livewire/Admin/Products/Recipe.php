<?php

namespace App\Livewire\Admin\Products;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\RecipeLine;
use App\Models\StockItem;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

class Recipe extends Component
{
    #[Locked]
    public int $productId;

    #[Url(as: 'from')]
    public string $from = '';

    // Form de linha
    #[Locked]
    public ?int $editingLineId = null;

    public ?int $form_stock_item_id = null;

    public string $form_quantity = '';

    public string $form_context = 'always';

    public ?int $form_product_option_id = null;

    // Modal copiar ficha (de outro produto)
    #[Url(as: 'copy_search')]
    public string $copySearch = '';

    public ?int $copyFromProductId = null;

    // Adição rápida inline no topo da tabela
    public ?int $quick_stock_item_id = null;

    public string $quick_quantity = '';

    public string $quick_context = 'always';

    // Seletor de filial para cálculo de custo (multi-filial)
    public ?int $costBranchId = null;

    // Cópia em lote (aplicar esta ficha em múltiplos produtos)
    public string $batchSearch = '';

    /** @var array<int, int|string> */
    public array $batchTargetProductIds = [];

    // Criação rápida de insumo sem sair da ficha técnica
    public bool $showQuickItemModal = false;

    public string $quickItemName = '';

    public string $quickItemKind = 'ingredient';

    public string $quickItemUnit = 'g';

    protected function rules(): array
    {
        return [
            'form_stock_item_id' => ['required', 'integer'],
            'form_quantity' => ['required', 'numeric', 'min:0.001'],
            'form_context' => ['required', 'in:always,to_go,dine_in'],
            'form_product_option_id' => ['nullable', 'integer'],
        ];
    }

    protected function messages(): array
    {
        return [
            'form_stock_item_id.required' => 'Selecione o insumo.',
            'form_quantity.required' => 'Informe a quantidade.',
            'form_quantity.min' => 'A quantidade deve ser maior que zero.',
        ];
    }

    public function mount(Product $product): void
    {
        $this->productId = $product->id;
        $company = $this->authorizeManage($product);

        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $this->costBranchId = $lockedBranchId ?? Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->value('id');
    }

    private function authorizeManage(?Product $product = null): Company
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;
        $product ??= Product::withoutGlobalScopes()->findOrFail($this->productId);

        if (! $user->isSuperAdmin()) {
            abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);
            abort_unless($user->hasPermission('supplies.manage', $company), 403);
            abort_unless($product->company_id === $company->id, 404);

            $lockedBranchId = $user->lockedBranchId($company);
            if ($lockedBranchId !== null
                && $product->branches()->exists()
                && ! $product->branches()->where('branches.id', $lockedBranchId)->exists()) {
                abort(403, 'Acesso não autorizado.');
            }
        }

        return $company ?? $product->company()->firstOrFail();
    }

    private function productTracksUnitStock(): bool
    {
        return DB::table('branch_product')
            ->where('product_id', $this->productId)
            ->where('track_stock', true)
            ->exists();
    }

    public function openCreate(): void
    {
        $this->editingLineId = null;
        $this->form_stock_item_id = null;
        $this->form_quantity = '';
        $this->form_context = 'always';
        $this->form_product_option_id = null;
        $this->resetErrorBag();
        Flux::modal('line-form')->show();
    }

    public function openQuickItemModal(): void
    {
        $this->authorizeManage();
        $this->quickItemName = '';
        $this->quickItemKind = 'ingredient';
        $this->quickItemUnit = 'g';
        $this->resetErrorBag(['quickItemName', 'quickItemKind', 'quickItemUnit']);
        $this->showQuickItemModal = true;
    }

    public function saveQuickItem(): void
    {
        $company = $this->authorizeManage();

        $validated = $this->validate([
            'quickItemName' => ['required', 'string', 'max:150'],
            'quickItemKind' => ['required', 'in:ingredient,packaging,cleaning,disposable,other'],
            'quickItemUnit' => ['required', 'in:un,g,ml'],
        ], [
            'quickItemName.required' => 'Informe o nome do insumo.',
        ]);

        $itemName = trim($validated['quickItemName']);
        $existing = StockItem::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->where('name', $itemName)
            ->first();

        if ($existing) {
            $this->addError(
                'quickItemName',
                $existing->trashed()
                    ? 'Já existe um insumo arquivado com este nome. Restaure-o na aba Itens.'
                    : 'Já existe um insumo cadastrado com este nome.'
            );

            return;
        }

        $item = StockItem::create([
            'company_id' => $company->id,
            'name' => $itemName,
            'kind' => $validated['quickItemKind'],
            'unit' => $validated['quickItemUnit'],
            'purchase_unit_factor' => 1,
            'active' => true,
        ]);

        $this->quick_stock_item_id = $item->id;
        $this->form_stock_item_id = $item->id;
        $this->showQuickItemModal = false;
        session()->flash('status', "Insumo '{$item->name}' criado e selecionado.");
    }

    public function editLine(int $id): void
    {
        $line = $this->findLine($id);
        $this->editingLineId = $line->id;
        $this->form_stock_item_id = $line->stock_item_id;
        $this->form_quantity = (string) $line->quantity;
        $this->form_context = $line->context ?? 'always';
        $this->form_product_option_id = $line->product_option_id;
        $this->resetErrorBag();
        Flux::modal('line-form')->show();
    }

    public function saveLine(): void
    {
        $company = $this->authorizeManage();

        if ($this->productTracksUnitStock()) {
            $this->addError('form_stock_item_id', 'Este produto usa controle de estoque por unidade em uma filial. Desative antes de cadastrar ficha técnica.');

            return;
        }

        $data = $this->validate($this->rules(), $this->messages());

        // Isolamento multi-tenant (§10): insumo e opção (via grupo) devem pertencer à mesma empresa.
        $stockItemBelongs = StockItem::withoutGlobalScopes()
            ->where('id', $data['form_stock_item_id'])
            ->where('company_id', $company->id)
            ->exists();
        abort_unless($stockItemBelongs, 403);

        if ($data['form_product_option_id'] !== null) {
            $optionBelongs = ProductOption::withoutGlobalScopes()
                ->where('id', $data['form_product_option_id'])
                ->whereHas('group', fn ($q) => $q->where('company_id', $company->id))
                ->exists();
            abort_unless($optionBelongs, 403);
        }

        // Valida unicidade: mesmo stock_item_id + context + product_option_id.
        $exists = RecipeLine::withoutGlobalScopes()
            ->where('product_id', $this->productId)
            ->where('stock_item_id', $data['form_stock_item_id'])
            ->where('context', $data['form_context'])
            ->where('product_option_id', $data['form_product_option_id'])
            ->when($this->editingLineId, fn ($q) => $q->where('id', '!=', $this->editingLineId))
            ->exists();

        if ($exists) {
            $this->addError('form_stock_item_id', 'Esta combinação de insumo e contexto já existe na ficha.');

            return;
        }

        $fill = [
            'company_id' => $company->id,
            'product_id' => $this->productId,
            'stock_item_id' => $data['form_stock_item_id'],
            'quantity' => $data['form_quantity'],
            'context' => $data['form_context'],
            'product_option_id' => $data['form_product_option_id'],
        ];

        if ($this->editingLineId) {
            $this->findLine($this->editingLineId)->update($fill);
            session()->flash('status', 'Linha atualizada.');
        } else {
            RecipeLine::create($fill);
            session()->flash('status', 'Linha adicionada.');
        }

        $this->dispatchSupplyPauseRecheck($company->id);
        $this->editingLineId = null;
        Flux::modal('line-form')->close();
    }

    public function quickAddLine(): void
    {
        $company = $this->authorizeManage();

        if ($this->productTracksUnitStock()) {
            $this->addError('quick_stock_item_id', 'Este produto usa controle de estoque por unidade em uma filial. Desative antes de cadastrar ficha técnica.');

            return;
        }

        $data = $this->validate([
            'quick_stock_item_id' => ['required', 'integer'],
            'quick_quantity' => ['required', 'numeric', 'min:0.001'],
            'quick_context' => ['required', 'in:always,to_go,dine_in'],
        ], [
            'quick_stock_item_id.required' => 'Selecione o insumo.',
            'quick_quantity.required' => 'Informe a quantidade.',
            'quick_quantity.min' => 'A quantidade deve ser maior que zero.',
        ]);

        $stockItemBelongs = StockItem::withoutGlobalScopes()
            ->where('id', $data['quick_stock_item_id'])
            ->where('company_id', $company->id)
            ->exists();
        abort_unless($stockItemBelongs, 403);

        $exists = RecipeLine::withoutGlobalScopes()
            ->where('product_id', $this->productId)
            ->where('stock_item_id', $data['quick_stock_item_id'])
            ->where('context', $data['quick_context'])
            ->whereNull('product_option_id')
            ->exists();

        if ($exists) {
            $this->addError('quick_stock_item_id', 'Este insumo já existe neste contexto da ficha.');

            return;
        }

        RecipeLine::create([
            'company_id' => $company->id,
            'product_id' => $this->productId,
            'stock_item_id' => $data['quick_stock_item_id'],
            'quantity' => $data['quick_quantity'],
            'context' => $data['quick_context'],
            'product_option_id' => null,
        ]);

        $this->dispatchSupplyPauseRecheck($company->id);
        $this->quick_stock_item_id = null;
        $this->quick_quantity = '';
        $this->resetErrorBag(['quick_stock_item_id', 'quick_quantity']);
        $this->dispatch('recipe-quick-added');
        session()->flash('status', 'Insumo adicionado à ficha.');
    }

    public function applyBatchCopy(): void
    {
        $company = $this->authorizeManage();

        $targetIds = collect($this->batchTargetProductIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0 && $id !== $this->productId)
            ->unique()
            ->values()
            ->all();

        if ($targetIds === []) {
            $this->addError('batchTargetProductIds', 'Selecione ao menos um produto de destino.');

            return;
        }

        $sourceLines = RecipeLine::withoutGlobalScopes()
            ->where('product_id', $this->productId)
            ->whereNull('product_option_id')
            ->get();

        if ($sourceLines->isEmpty()) {
            $this->addError('batchTargetProductIds', 'Adicione ao menos uma linha base nesta ficha antes de aplicar em lote.');

            return;
        }

        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $targets = Product::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('id', $targetIds)
            ->when($lockedBranchId !== null, fn ($q) => $q->where(fn ($bq) => $bq
                ->whereDoesntHave('branches')
                ->orWhereHas('branches', fn ($b) => $b->where('branches.id', $lockedBranchId))
            ))
            ->get();

        $applied = 0;
        $skipped = 0;

        DB::transaction(function () use ($targets, $sourceLines, $company, &$applied, &$skipped) {
            foreach ($targets as $target) {
                $tracksUnit = DB::table('branch_product')
                    ->where('product_id', $target->id)
                    ->where('track_stock', true)
                    ->exists();

                if ($tracksUnit) {
                    $skipped++;

                    continue;
                }

                RecipeLine::withoutGlobalScopes()
                    ->where('product_id', $target->id)
                    ->whereNull('product_option_id')
                    ->delete();

                foreach ($sourceLines as $line) {
                    RecipeLine::create([
                        'company_id' => $company->id,
                        'product_id' => $target->id,
                        'stock_item_id' => $line->stock_item_id,
                        'quantity' => $line->quantity,
                        'context' => $line->context,
                        'product_option_id' => null,
                    ]);
                }
                $applied++;
            }
        });

        if ($applied > 0) {
            $this->dispatchSupplyPauseRecheck($company->id);
        }

        $this->batchTargetProductIds = [];
        $this->batchSearch = '';
        Flux::modal('batch-copy-recipe')->close();

        $msg = "Ficha aplicada em {$applied} produto(s).";
        if ($skipped > 0) {
            $msg .= " ({$skipped} ignorado(s) por usarem controle por unidade.)";
        }
        session()->flash('status', $msg);
    }

    public function removeLine(int $id): void
    {
        $company = $this->authorizeManage();
        $this->findLine($id)->delete();
        $this->dispatchSupplyPauseRecheck($company->id);
        session()->flash('status', 'Linha removida.');
    }

    public function copyFromProduct(): void
    {
        $company = $this->authorizeManage();

        if ($this->productTracksUnitStock()) {
            $this->addError('copyFromProductId', 'Este produto usa controle de estoque por unidade em uma filial. Desative antes de copiar ficha técnica.');

            return;
        }

        if (! $this->copyFromProductId) {
            return;
        }

        $source = Product::withoutGlobalScopes()->find($this->copyFromProductId);
        if (! $source || $source->company_id !== $company->id) {
            return;
        }

        $allowedOptionIds = ProductOption::withoutGlobalScopes()
            ->whereHas('group', fn ($q) => $q->whereHas('products', fn ($p) => $p->where('products.id', $this->productId)))
            ->pluck('id')
            ->all();

        // Remove linhas existentes e copia as da fonte (mantendo apenas opções que existem neste produto).
        $sourceLines = RecipeLine::withoutGlobalScopes()
            ->where('product_id', $source->id)
            ->get();

        DB::transaction(function () use ($company, $sourceLines, $allowedOptionIds) {
            RecipeLine::withoutGlobalScopes()->where('product_id', $this->productId)->delete();

            foreach ($sourceLines as $line) {
                if ($line->product_option_id !== null && ! in_array($line->product_option_id, $allowedOptionIds, true)) {
                    continue;
                }
                RecipeLine::create([
                    'company_id' => $company->id,
                    'product_id' => $this->productId,
                    'stock_item_id' => $line->stock_item_id,
                    'quantity' => $line->quantity,
                    'context' => $line->context,
                    'product_option_id' => $line->product_option_id,
                ]);
            }
        });

        $this->dispatchSupplyPauseRecheck($company->id);
        $this->copyFromProductId = null;
        $this->copySearch = '';
        session()->flash('status', 'Ficha copiada de "'.$source->name.'".');
        Flux::modal('copy-recipe')->close();
    }

    public function quickAddLineAndNextPending(): void
    {
        if ($this->quick_stock_item_id || trim($this->quick_quantity) !== '') {
            $this->quickAddLine();
            if ($this->getErrorBag()->isNotEmpty()) {
                return;
            }
        }

        $next = $this->findNextPendingProduct($this->currentCompany());
        if (! $next) {
            session()->flash('status', 'Parabéns! Todos os produtos ativos já possuem ficha técnica.');
            $this->redirectRoute('admin.stock.coverage', navigate: true);

            return;
        }

        $this->redirectRoute('admin.products.recipe', [
            'product' => $next->id,
            'from' => $this->from ?: 'coverage',
        ], navigate: true);
    }

    private function findNextPendingProduct(Company $company): ?Product
    {
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $withRecipeIds = RecipeLine::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('product_option_id')
            ->distinct()
            ->pluck('product_id');

        $trackedResaleIds = DB::table('branch_product')
            ->where('track_stock', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->distinct()
            ->pluck('product_id');

        $excludeIds = $withRecipeIds
            ->merge($trackedResaleIds)
            ->push($this->productId)
            ->unique()
            ->values()
            ->all();

        return Product::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->whereNotIn('id', $excludeIds)
            ->when($lockedBranchId !== null, fn ($q) => $q->where(fn ($bq) => $bq
                ->whereDoesntHave('branches')
                ->orWhereHas('branches', fn ($b) => $b->where('branches.id', $lockedBranchId))
            ))
            ->orderBy('name')
            ->first(['id', 'name']);
    }

    private function dispatchSupplyPauseRecheck(int $companyId): void
    {
        $branchIds = Branch::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->pluck('id');
        foreach ($branchIds as $branchId) {
            \App\Jobs\PauseProductsBySupplyJob::dispatch((int) $branchId, $companyId);
        }
    }

    private function findLine(int $id): RecipeLine
    {
        $line = RecipeLine::withoutGlobalScopes()->findOrFail($id);
        abort_unless($line->product_id === $this->productId, 404);

        return $line;
    }

    private function currentCompany(): \App\Models\Company
    {
        return app()->bound('current.company') ? app('current.company') : auth()->user()->companies()->firstOrFail();
    }

    public function render()
    {
        $product = Product::withoutGlobalScopes()->findOrFail($this->productId);
        $company = $this->currentCompany();

        $lines = RecipeLine::withoutGlobalScopes()
            ->where('product_id', $this->productId)
            ->with(['stockItem', 'productOption'])
            ->get();

        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get(['id', 'name']);

        // Custo total: Σ quantity × avg_cost na filial selecionada (ou primeira ativa).
        $branchId = ($this->costBranchId && $branches->contains('id', $this->costBranchId))
            ? $this->costBranchId
            : $branches->first()?->id;

        // Custo base do produto: sempre + maior entre viagem/salão (exclui adicionais opcionais).
        $alwaysCost = 0.0;
        $toGoCost = 0.0;
        $dineInCost = 0.0;
        $hasCost = false;
        foreach ($lines as $line) {
            if ($line->product_option_id !== null) {
                continue;
            }
            $avgCost = null;
            if ($branchId) {
                $avgCost = BranchStockItem::withoutGlobalScopes()
                    ->where('branch_id', $branchId)
                    ->where('stock_item_id', $line->stock_item_id)
                    ->value('avg_cost');
            }
            if ($avgCost !== null) {
                $hasCost = true;
                $lineCost = (float) $line->quantity * (float) $avgCost;
                if ($line->context === 'to_go') {
                    $toGoCost += $lineCost;
                } elseif ($line->context === 'dine_in') {
                    $dineInCost += $lineCost;
                } else {
                    $alwaysCost += $lineCost;
                }
            }
        }
        $totalCost = $alwaysCost + max($toGoCost, $dineInCost);

        $stockItems = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->get();

        // Opções do produto para vincular na linha.
        $productOptions = ProductOption::withoutGlobalScopes()
            ->whereHas('group', fn ($q) => $q->whereHas('products', fn ($p) => $p->where('products.id', $this->productId)))
            ->orderBy('name')
            ->get();

        // Produtos para modal de cópia.
        $copyProducts = $this->copySearch
            ? Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('id', '!=', $this->productId)
                ->when($lockedBranchId !== null, fn ($q) => $q->where(fn ($bq) => $bq
                    ->whereDoesntHave('branches')
                    ->orWhereHas('branches', fn ($b) => $b->where('branches.id', $lockedBranchId))
                ))
                ->where('name', 'like', '%'.$this->copySearch.'%')
                ->limit(10)
                ->get()
            : collect();

        $batchProducts = Product::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('id', '!=', $this->productId)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->where(fn ($bq) => $bq
                ->whereDoesntHave('branches')
                ->orWhereHas('branches', fn ($b) => $b->where('branches.id', $lockedBranchId))
            ))
            ->when($this->batchSearch !== '', fn ($q) => $q->where('name', 'like', '%'.$this->batchSearch.'%'))
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'name']);

        $contexts = ['always' => 'Sempre', 'to_go' => 'Viagem', 'dine_in' => 'Salão'];
        $nextPendingProduct = $this->findNextPendingProduct($company);

        return view('livewire.admin.products.recipe', compact(
            'product', 'lines', 'stockItems', 'productOptions', 'copyProducts', 'batchProducts', 'branches', 'contexts', 'totalCost', 'hasCost', 'nextPendingProduct'
        ))->layout('layouts.app', ['title' => 'Ficha técnica — '.$product->name]);
    }
}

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

    // Form de linha
    #[Locked]
    public ?int $editingLineId = null;

    public ?int $form_stock_item_id = null;

    public string $form_quantity = '';

    public string $form_context = 'always';

    public ?int $form_product_option_id = null;

    // Modal copiar ficha
    #[Url(as: 'copy_search')]
    public string $copySearch = '';

    public ?int $copyFromProductId = null;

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
        $this->authorizeManage($product);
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

        $this->editingLineId = null;
        Flux::modal('line-form')->close();
    }

    public function removeLine(int $id): void
    {
        $this->authorizeManage();
        $this->findLine($id)->delete();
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

        // Remove linhas existentes e copia as da fonte.
        RecipeLine::withoutGlobalScopes()->where('product_id', $this->productId)->delete();

        $sourceLines = RecipeLine::withoutGlobalScopes()
            ->where('product_id', $source->id)
            ->get();

        foreach ($sourceLines as $line) {
            RecipeLine::create([
                'company_id' => $company->id,
                'product_id' => $this->productId,
                'stock_item_id' => $line->stock_item_id,
                'quantity' => $line->quantity,
                'context' => $line->context,
                'product_option_id' => $line->product_option_id,
            ]);
        }

        $this->copyFromProductId = null;
        $this->copySearch = '';
        session()->flash('status', 'Ficha copiada de "'.$source->name.'".');
        Flux::modal('copy-recipe')->close();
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

        // Custo total: Σ quantity × avg_cost na primeira filial disponível.
        $branchId = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->value('id');

        $totalCost = 0.0;
        $hasCost = false;
        foreach ($lines as $line) {
            $avgCost = null;
            if ($branchId) {
                $avgCost = BranchStockItem::withoutGlobalScopes()
                    ->where('branch_id', $branchId)
                    ->where('stock_item_id', $line->stock_item_id)
                    ->value('avg_cost');
            }
            if ($avgCost !== null) {
                $hasCost = true;
                $totalCost += (float) $line->quantity * (float) $avgCost;
            }
        }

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
                ->where('name', 'like', '%'.$this->copySearch.'%')
                ->limit(10)
                ->get()
            : collect();

        $contexts = ['always' => 'Sempre', 'to_go' => 'Viagem', 'dine_in' => 'Salão'];

        return view('livewire.admin.products.recipe', compact(
            'product', 'lines', 'stockItems', 'productOptions', 'copyProducts', 'contexts', 'totalCost', 'hasCost'
        ))->layout('layouts.app', ['title' => 'Ficha técnica — '.$product->name]);
    }
}

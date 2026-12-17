<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;

trait HasCatalog
{
    public function selectCategory(?int $categoryId): void
    {
        $this->activeCategoryId = $categoryId;
        $this->search = '';
    }

    #[Computed]
    public function branches(): \Illuminate\Database\Eloquent\Collection
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        // Mesma chave usada em OrderChat::getBranchesProperty() — invalidada em
        // Branches/Form.php, DeliverySettings.php e ServiceCharges.php.
        $branches = Cache::remember(
            "branches:company:{$company->id}",
            now()->addMinutes(10),
            fn () => Branch::where('company_id', $company->id)
                ->where('active', true)
                ->with('deliverySetting')
                ->orderBy('name')
                ->get()
        );

        // Fora do cache: contratar ou cancelar o módulo vale na hora.
        $branches = $branches->whereIn('id', $this->operableBranchIds($company))->values();

        // Usuário com papel vinculado a uma filial (caixa, garçom, branch_manager etc.)
        // só pode operar a própria filial — não vê nem pode trocar pra outra.
        $user = auth()->user();
        if ($user && $user->isBranchScoped($company) && $user->branchIdForCompany($company)) {
            return $branches->where('id', $user->branchIdForCompany($company))->values();
        }

        return $branches;
    }

    #[Computed]
    public function categories(): \Illuminate\Database\Eloquent\Collection
    {
        if (! $this->selectedBranchId) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        $branchId = $this->selectedBranchId;

        return Cache::remember(
            "pdv:categories:branch:{$branchId}",
            now()->addMinutes(5),
            fn () => ProductCategory::withoutGlobalScopes()
                ->whereHas('products', fn ($q) => $q
                    ->where('active', true)
                    ->where('available_in_pdv', true)
                    ->whereHas('branches', fn ($bq) => $bq
                        ->where('branches.id', $branchId)
                        ->where('branch_product.available', true)
                        ->whereNull('branch_product.system_paused_at')
                    )
                )
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
        );
    }

    #[Computed]
    public function products(): \Illuminate\Database\Eloquent\Collection
    {
        if (! $this->selectedBranchId) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        $branchId = $this->selectedBranchId;

        $all = Cache::remember(
            "pdv:products:branch:{$branchId}",
            now()->addMinutes(5),
            fn () => Product::withoutGlobalScopes()
                ->join('product_categories', 'product_categories.id', '=', 'products.product_category_id')
                ->whereHas('branches', fn ($q) => $q
                    ->where('branches.id', $branchId)
                    ->where('branch_product.available', true)
                    ->whereNull('branch_product.system_paused_at')
                )
                ->where('products.active', true)
                ->where('products.available_in_pdv', true)
                ->with([
                    'optionGroups.options' => fn ($q) => $q->where('active', true),
                    'optionGroups.inactiveOptions',
                ])
                ->orderBy('product_categories.sort_order')
                ->orderBy('product_categories.name')
                ->orderBy('products.sort_order')
                ->orderBy('products.name')
                ->select('products.*')
                ->get()
        );

        // "3*coca" lança 3 unidades: o prefixo de quantidade não entra no filtro.
        $searchTerm = mb_strtolower(trim(preg_replace('/^\s*\d{1,2}\s*\*\s*/', '', $this->search) ?? $this->search));

        return $all
            ->when($this->activeCategoryId, fn ($c) => $c->where('product_category_id', $this->activeCategoryId))
            ->when(filled($searchTerm), fn ($c) => $c
                ->filter(fn ($p) => str_contains(mb_strtolower($p->name), $searchTerm))
                // Enter lança o primeiro da lista: nome que começa com o termo vem antes
                // ("refri" acha "Refrigerante lata" antes de "Combo ... Refrigerante").
                ->sortBy(fn ($p) => str_starts_with(mb_strtolower($p->name), $searchTerm) ? 0 : 1))
            ->values();
    }

    #[Computed]
    public function productStocks(): array
    {
        if (! $this->selectedBranchId) {
            return [];
        }

        return DB::table('branch_product')
            ->where('branch_id', $this->selectedBranchId)
            ->where('track_stock', true)
            ->pluck('quantity', 'product_id')
            ->toArray();
    }
}

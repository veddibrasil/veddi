<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\Product;
use App\Models\RecipeLine;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class Coverage extends Component
{
    public string $dateFrom = '';

    public string $dateTo = '';

    public ?int $branchFilter = null;

    public function mount(): void
    {
        $user = auth()->user();
        if (! $user->isSuperAdmin()) {
            $company = app()->bound('current.company') ? app('current.company') : null;
            abort_unless($company && $user->hasPermission('supplies.view', $company), 403);
        }

        $this->dateFrom = now()->subDays(30)->format('Y-m-d');
        $this->dateTo = now()->format('Y-m-d');
    }

    private function currentCompany(): \App\Models\Company
    {
        return app()->bound('current.company') ? app('current.company') : auth()->user()->companies()->firstOrFail();
    }

    public function render()
    {
        $company = $this->currentCompany();

        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->get();

        $dateFrom = $this->dateFrom ?: now()->subDays(30)->format('Y-m-d');
        $dateTo = $this->dateTo ?: now()->format('Y-m-d');

        // Produtos com order_items no período.
        $orderItemQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.company_id', $company->id)
            ->whereBetween('orders.created_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);

        if ($this->branchFilter) {
            $orderItemQuery->where('orders.branch_id', $this->branchFilter);
        }

        // Produtos sem ficha.
        $productData = (clone $orderItemQuery)
            ->whereNotNull('order_items.product_id')
            ->select('order_items.product_id', DB::raw('SUM(order_items.quantity) as total_qty'))
            ->groupBy('order_items.product_id')
            ->get();

        $productIds = $productData->pluck('product_id')->unique();
        $withRecipe = RecipeLine::withoutGlobalScopes()
            ->whereIn('product_id', $productIds)
            ->pluck('product_id')
            ->unique();

        $withoutRecipeIds = $productIds->diff($withRecipe);

        $productsWithoutRecipe = collect();
        if ($withoutRecipeIds->isNotEmpty()) {
            $productsMap = Product::withoutGlobalScopes()
                ->whereIn('id', $withoutRecipeIds)
                ->pluck('name', 'id');

            foreach ($productData->whereIn('product_id', $withoutRecipeIds->all()) as $row) {
                $productsWithoutRecipe->push([
                    'id' => $row->product_id,
                    'name' => $productsMap[$row->product_id] ?? '(produto removido)',
                    'qty' => (int) $row->total_qty,
                ]);
            }
        }

        // Itens avulsos de marketplace (product_id IS NULL).
        $avulsos = (clone $orderItemQuery)
            ->whereNull('order_items.product_id')
            ->whereNotNull('order_items.name')
            ->select('order_items.name', DB::raw('SUM(order_items.quantity) as total_qty'))
            ->groupBy('order_items.name')
            ->orderByDesc('total_qty')
            ->limit(100)
            ->get();

        $totalSold = $productIds->count();
        $noRecipe = $withoutRecipeIds->count();

        return view('livewire.admin.stock.coverage', compact(
            'branches', 'productsWithoutRecipe', 'avulsos', 'totalSold', 'noRecipe'
        ))->layout('layouts.app', ['title' => 'Cobertura de ficha técnica']);
    }
}

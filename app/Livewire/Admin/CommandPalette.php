<?php

namespace App\Livewire\Admin;

use App\Models\Order;
use App\Models\Product;
use Livewire\Component;

class CommandPalette extends Component
{
    public string $search = '';

    public function render()
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;
        $results = [];
        $term = mb_substr(trim($this->search, " \t\n\r#%_"), 0, 80);
        if ($company && $user && $term !== '') {
            $escaped = addcslashes($term, '%_\\');
            $locked = $user->lockedBranchId($company);
            if ($user->hasPermission('orders.view', $company) && $user->roleForCompany($company) !== 'garcom') {
                $phone = preg_replace('/\D/', '', $term);
                $orders = Order::where('company_id', $company->id)
                    ->when($locked, fn ($q) => $q->where('branch_id', $locked))
                    ->where(fn ($q) => $q->where('order_number', 'like', "%{$escaped}%")
                        ->orWhereHas('customer', fn ($q) => $q->where('company_id', $company->id)
                            ->where(fn ($q) => $q->where('name', 'like', "%{$escaped}%")
                                ->when(strlen($phone) >= 4, fn ($q) => $q->orWhere('phone', 'like', "%{$phone}%")))))
                    ->latest()->limit(6)->get();
                foreach ($orders as $order) {
                    $results[route('admin.orders.show', $order)] = 'Pedido #'.$order->order_number.' · '.$order->created_at->format('d/m H:i');
                }
            }
            if ($user->hasPermission('products.view', $company) && (! $user->isBranchScoped($company) || $user->isBranchManager($company))) {
                if ($user->hasPermission('products.create', $company) && mb_strlen($term) >= 3 && str_contains('novo produto', mb_strtolower($term))) {
                    $results[route('admin.products.create')] = 'Novo produto';
                }
                $products = Product::where('company_id', $company->id)
                    ->when($locked, fn ($q) => $q->whereHas('branches', fn ($q) => $q->where('branches.id', $locked)))
                    ->where(fn ($q) => $q->where('barcode', $term)->orWhere('name', 'like', "%{$escaped}%"))->limit(6)->get();
                foreach ($products as $product) {
                    $results[route('admin.products.edit', $product)] = 'Produto · '.$product->name;
                }
            }
        }

        return view('livewire.admin.command-palette', compact('results'));
    }
}

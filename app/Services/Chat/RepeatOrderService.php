<?php

namespace App\Services\Chat;

use App\Models\Order;
use App\Models\Product;
use App\Services\Order\CartOptionPricing;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RepeatOrderService
{
    public function latest(int $company, int $branch): ?Order
    {
        $customer = app(ChatAccess::class)->customer($company);
        if (! $customer) {
            return null;
        }

        return Order::where('company_id', $company)->where('branch_id', $branch)
            ->where('customer_id', $customer->id)->where('order_type', '!=', 'pdv')
            ->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', 'chat'))
            ->whereIn('status', Order::CONFIRMED_STATUSES)->where('created_at', '>=', now()->subDays(90))
            ->latest()->latest('id')->first();
    }

    public function cart(int $company, int $branch): array
    {
        $items = $this->latest($company, $branch)?->items ?? collect();
        $products = Product::where('company_id', $company)->whereIn('id', $items->pluck('product_id'))
            ->where('active', true)->where('available_in_delivery', true)->with('optionGroups')->get()->keyBy('id');
        $stock = DB::table('branch_product')->where('branch_id', $branch)->whereIn('product_id', $products->keys())
            ->where('available', true)->whereNull('system_paused_at')->get()->keyBy('product_id');
        $pricing = app(CartOptionPricing::class);
        $cart = $warnings = [];
        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            $pivot = $stock->get($item->product_id);
            if (! $product || ! $pivot) {
                $warnings[] = "{$item->product_name} não está disponível no momento.";

                continue;
            }
            if ($item->quantity < 1 || $item->quantity > 99 || ($pivot->track_stock && $pivot->quantity < $item->quantity)) {
                $warnings[] = "{$item->product_name} indisponível nesta quantidade.";

                continue;
            }
            try {
                $resolved = $pricing->resolve($product, ['options' => $item->options ?? []]);
                $pricing->assertRequiredGroupsSelected($product, $resolved['options']);
                $price = (float) $product->effective_price;
                $unit = round($price + $resolved['extra'], 2);
                if ($unit <= 0) {
                    throw new RuntimeException;
                }
            } catch (RuntimeException) {
                $warnings[] = "{$product->name} precisa de novas opções.";

                continue;
            }
            if ($pivot->track_stock) {
                $pivot->quantity -= $item->quantity;
            }
            if ((float) $item->unit_price !== $unit) {
                $warnings[] = $product->name.' mudou de R$ '.number_format($item->unit_price, 2, ',', '.').' para R$ '.number_format($unit, 2, ',', '.').'.';
            }
            $key = $resolved['options'] ? $product->id.'_'.$item->id : $product->id;
            $newQty = min(99, ($cart[$key]['qty'] ?? 0) + $item->quantity);
            $cart[$key] = ['product_id' => $product->id, 'name' => $product->name, 'price' => $price,
                'qty' => $newQty, 'options' => $resolved['options']];
        }

        return compact('cart', 'warnings');
    }
}

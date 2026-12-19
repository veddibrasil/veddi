<?php

namespace App\Services\Kiosk;

use App\Exceptions\OrderPlacementException;
use App\Models\Kiosk;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Order\CartOptionPricing;
use App\Support\Catalog\PriceContext;
use Illuminate\Support\Facades\Cache;

/**
 * Cardápio e cotação do carrinho do totem. Só entra o que o lojista liberou (`available_in_totem`) e que
 * a filial pode vender agora (disponível, não pausado, com estoque). Preço e opções são sempre lidos do
 * banco: o que o aparelho manda no carrinho é só intenção (product_id, qty, opções escolhidas).
 */
class KioskCatalog
{
    public const CACHE_TTL_SECONDS = 60;

    public static function cacheKey(int $branchId, int $companyId): string
    {
        return "kiosk:menu:branch:{$branchId}:company:{$companyId}";
    }

    /** @return array<int, array{id: int, name: string, products: array<int, array<string, mixed>>}> */
    public function categories(Kiosk $kiosk): array
    {
        return Cache::remember(
            self::cacheKey($kiosk->branch_id, $kiosk->company_id),
            now()->addSeconds(self::CACHE_TTL_SECONDS),
            fn () => PriceContext::using('totem', (int) $kiosk->branch_id, fn () => $this->buildCategories($kiosk)),
        );
    }

    /** Produto vendável no totem agora, ou null (o carrinho nunca confia no que o aparelho "viu" antes). */
    public function sellable(Kiosk $kiosk, int $productId): ?Product
    {
        return $this->sellableQuery($kiosk)->where('products.id', $productId)
            ->with(['optionGroups.options' => fn ($q) => $q->where('active', true)])
            ->first();
    }

    /**
     * Folha do produto: grupos de opção com regra e preço adicional.
     *
     * @return array<string, mixed>|null
     */
    public function sheet(Kiosk $kiosk, int $productId): ?array
    {
        return PriceContext::using('totem', (int) $kiosk->branch_id, fn () => $this->buildSheet($kiosk, $productId));
    }

    /** @return array<string, mixed>|null */
    private function buildSheet(Kiosk $kiosk, int $productId): ?array
    {
        $product = $this->sellable($kiosk, $productId);

        if (! $product) {
            return null;
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description ? trim(strip_tags((string) $product->description)) : null,
            'price' => (float) $product->effective_price,
            'image_url' => $product->image_url,
            'groups' => $product->optionGroups->values()->map(function ($group, int $index) use ($product) {
                $variantPrice = $product->is_variant && $index === 0;

                return [
                    'id' => $group->id,
                    'name' => $group->name,
                    'max' => (int) $group->total_qty,
                    'min' => (int) $group->min_qty,
                    'fixed' => (bool) $group->fixed,
                    'allow_skip' => (bool) $group->allow_skip,
                    'options' => $group->options->map(fn ($option) => [
                        'id' => $option->id,
                        'name' => $option->name,
                        'price' => ($variantPrice || ! $group->fixed) ? (float) $option->additional_price : 0.0,
                        'max' => $option->max_qty !== null ? (int) $option->max_qty : null,
                        'default' => $group->fixed ? (int) $option->default_qty : 0,
                    ])->values()->all(),
                ];
            })->all(),
        ];
    }

    /**
     * Linha do carrinho validada e precificada pelo servidor. Lança OrderPlacementException (mensagem
     * segura para a tela) para produto indisponível, opção inválida ou escolha obrigatória faltando.
     *
     * @param  array<string, mixed>  $selections  grupo => [opção => qty]
     * @return array{product_id: int, qty: int, options: array<int, array<string, mixed>>, name: string, unit: float, subtotal: float, summary: string, image_url: ?string}
     */
    public function line(Kiosk $kiosk, int $productId, int $qty, array $selections): array
    {
        return PriceContext::using('totem', (int) $kiosk->branch_id, fn () => $this->buildLine($kiosk, $productId, $qty, $selections));
    }

    /**
     * @param  array<string, mixed>  $selections
     * @return array<string, mixed>
     */
    private function buildLine(Kiosk $kiosk, int $productId, int $qty, array $selections): array
    {
        $product = $this->sellable($kiosk, $productId);

        if (! $product) {
            throw new OrderPlacementException('Este produto não está disponível agora.');
        }

        $qty = max(1, min(99, $qty));
        $pricing = app(CartOptionPricing::class);
        $raw = ['options' => $this->rawOptions($selections)];
        $resolved = $pricing->resolve($product, $raw);
        $pricing->assertRequiredGroupsSelected($product, $resolved['options']);

        $unit = (float) $product->effective_price + (float) $resolved['extra'];

        if ($unit <= 0) {
            throw new OrderPlacementException("\"{$product->name}\" está sem preço: escolha as opções do produto.");
        }

        return [
            'product_id' => $product->id,
            'qty' => $qty,
            'options' => $raw['options'],
            'name' => $product->name,
            'unit' => round($unit, 2),
            'subtotal' => round($unit * $qty, 2),
            'summary' => $this->summary($product, $resolved['options']),
            'image_url' => $product->image_url,
        ];
    }

    /**
     * @param  array<string, mixed>  $selections
     * @return array<int, array{selections: array<int, array{qty: int}>}>
     */
    private function rawOptions(array $selections): array
    {
        $options = [];

        foreach ($selections as $groupId => $perOption) {
            foreach ((array) $perOption as $optionId => $qty) {
                if ((int) $qty > 0) {
                    $options[(int) $groupId]['selections'][(int) $optionId] = ['qty' => (int) $qty];
                }
            }
        }

        return $options;
    }

    /** "Ao ponto, Bacon" — nomes das opções escolhidas, só para exibir. */
    private function summary(Product $product, array $normalized): string
    {
        $names = [];

        foreach ($normalized as $groupId => $group) {
            foreach ($group['selections'] ?? [] as $optionId => $selection) {
                $option = $product->optionGroups->firstWhere('id', $groupId)?->options->firstWhere('id', $optionId);
                if ($option) {
                    $names[] = ($selection['qty'] > 1 ? $selection['qty'].'× ' : '').$option->name;
                }
            }
        }

        return implode(', ', $names);
    }

    private function sellableQuery(Kiosk $kiosk)
    {
        return Product::withoutGlobalScopes()
            ->select('products.*')
            ->join('branch_product as bp', function ($join) use ($kiosk) {
                $join->on('bp.product_id', '=', 'products.id')->where('bp.branch_id', $kiosk->branch_id);
            })
            ->where('products.company_id', $kiosk->company_id)
            ->where('products.active', true)
            ->where('products.available_in_totem', true)
            ->where('bp.available', true)
            ->whereNull('bp.system_paused_at')
            ->where(fn ($q) => $q->where('bp.track_stock', false)->orWhere('bp.quantity', '>', 0));
    }

    /** @return array<int, array{id: int, name: string, products: array<int, array<string, mixed>>}> */
    private function buildCategories(Kiosk $kiosk): array
    {
        $products = $this->sellableQuery($kiosk)
            ->withCount('optionGroups')
            ->orderBy('products.sort_order')
            ->get()
            ->groupBy('product_category_id');

        return ProductCategory::withoutGlobalScopes()
            ->where('company_id', $kiosk->company_id)
            ->where('active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (ProductCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'products' => ($products[$category->id] ?? collect())->map(fn (Product $product) => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'price' => (float) $product->effective_price,
                    'image_url' => $product->image_url,
                    'has_options' => $product->option_groups_count > 0,
                    'suggest' => (bool) $product->suggest_in_totem,
                ])->values()->all(),
            ])
            ->filter(fn (array $category) => $category['products'] !== [])
            ->values()
            ->all();
    }
}

<?php

namespace App\Services\ExternalApi;

use App\Exceptions\ExternalApiException;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductOptionGroup;
use App\Services\Order\CartOptionPricing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Support\Catalog\PriceContext;

/**
 * Cardápio para o sistema externo de WhatsApp (API e MCP). Mesma régua do chat público: produto
 * ativo e com `available_in_delivery`; "vendável" na filial = pivot disponível (já inclui pausa e
 * bloqueio por insumo) e com estoque. Preço e opções sempre do banco, pela regra de CartOptionPricing.
 */
class ApiCatalog
{
    public const AVAILABILITY_COLUMN = 'available_in_delivery';

    public function __construct(private ApiContext $context, private CartOptionPricing $pricing) {}

    public static function cacheKey(int $branchId, int $companyId): string
    {
        return "external-api:catalog:branch:{$branchId}:company:{$companyId}";
    }

    /**
     * Cardápio completo da filial: categorias → produtos vendáveis → grupos de opção.
     *
     * @return array{version: string, branch_id: int, generated_at: string, categories: array<int, array<string, mixed>>}
     */
    public function menu(Branch $branch): array
    {
        return Cache::remember(
            self::cacheKey($branch->id, $branch->company_id),
            now()->addSeconds((int) config('external_api.catalog_cache_seconds', 60)),
            function () use ($branch) {
                $products = $this->sellableQuery($branch)
                    ->with($this->optionRelations())
                    ->orderBy('products.sort_order')->orderBy('products.name')
                    ->get();
                $byCategory = $products->groupBy('product_category_id');

                $categories = $this->activeCategories($branch->company_id)
                    ->map(fn (ProductCategory $category) => [
                        ...$this->categoryPayload($category),
                        'products' => ($byCategory[$category->id] ?? collect())
                            ->map(fn (Product $product) => $this->productPayload($product, $branch, withOptions: true))
                            ->values()->all(),
                    ])
                    ->filter(fn (array $category) => $category['products'] !== [])
                    ->values()->all();

                return [
                    'version' => substr(hash('sha256', json_encode($categories)), 0, 16),
                    'branch_id' => $branch->id,
                    'generated_at' => now()->toIso8601String(),
                    'categories' => $categories,
                ];
            },
        );
    }

    /**
     * Busca simples no cardápio já montado (nome e descrição), para o bot achar o item que o cliente citou.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(Branch $branch, string $term, ?int $categoryId = null, int $limit = 20): array
    {
        $needle = $this->normalize($term);
        $results = [];

        foreach ($this->menu($branch)['categories'] as $category) {
            if ($categoryId !== null && $category['id'] !== $categoryId) {
                continue;
            }
            foreach ($category['products'] as $product) {
                $haystack = $this->normalize($product['name'].' '.($product['description'] ?? '').' '.$category['name']);
                if ($needle === '' || str_contains($haystack, $needle)) {
                    $results[] = $product;
                }
            }
        }

        return array_slice($results, 0, max(1, $limit));
    }

    /** @return array<int, array<string, mixed>> */
    public function categories(?Branch $branch): array
    {
        $counts = $branch
            ? $this->sellableQuery($branch)->toBase()
                ->select('products.product_category_id', DB::raw('count(*) as total'))
                ->groupBy('products.product_category_id')
                ->pluck('total', 'product_category_id')
            : null;

        return $this->activeCategories()
            ->map(fn (ProductCategory $category) => [
                ...$this->categoryPayload($category),
                ...($counts !== null ? ['available_products' => (int) ($counts[$category->id] ?? 0)] : []),
            ])
            ->filter(fn (array $category) => $counts === null || $category['available_products'] > 0)
            ->values()->all();
    }

    /** @return array<string, mixed> */
    public function category(int $categoryId, ?Branch $branch): array
    {
        $category = $this->activeCategories()->firstWhere('id', $categoryId);

        if (! $category) {
            throw new ExternalApiException('category_not_found', 'Categoria não encontrada.', 404);
        }

        $products = ($branch ? $this->sellableQuery($branch) : $this->baseQuery())
            ->where('products.product_category_id', $category->id)
            ->with($this->optionRelations())
            ->orderBy('products.sort_order')->orderBy('products.name')
            ->get();

        return [
            ...$this->categoryPayload($category),
            'products' => $products->map(fn (Product $product) => $this->productPayload($product, $branch, withOptions: true))->values()->all(),
        ];
    }

    /**
     * Lista paginada. Com filial, traz a disponibilidade e `available=true` filtra só os vendáveis;
     * sem `available`, devolve também os esgotados/pausados, para o bot explicar "acabou hoje".
     */
    public function products(?Branch $branch, ?int $categoryId, ?string $term, ?bool $available, int $perPage, int $page): LengthAwarePaginator
    {
        $query = ($branch && $available === true ? $this->sellableQuery($branch) : $this->baseQuery())
            ->when($categoryId, fn (Builder $q) => $q->where('products.product_category_id', $categoryId))
            ->when(filled($term), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('products.name', 'like', '%'.addcslashes((string) $term, '%_\\').'%')
                ->orWhere('products.description', 'like', '%'.addcslashes((string) $term, '%_\\').'%')))
            ->whereHas('category', fn (Builder $q) => $q->where('active', true))
            ->with($this->optionRelations())
            ->orderBy('products.sort_order')->orderBy('products.name');

        $paginator = $query->paginate(perPage: max(1, min(100, $perPage)), page: max(1, $page));
        $pivots = $branch ? $this->pivots($branch, $paginator->getCollection()->pluck('id')->all()) : [];

        $paginator->setCollection($paginator->getCollection()->map(
            fn (Product $product) => $this->productPayload($product, $branch, withOptions: false, pivot: $pivots[$product->id] ?? null),
        ));

        return $paginator;
    }

    /** @return array<string, mixed> */
    public function product(int $productId, ?Branch $branch): array
    {
        $product = $this->findProduct($productId);

        return $this->productPayload($product, $branch, withOptions: true);
    }

    /** Produto ativo e liberado para o canal, da empresa da chave; senão 404. */
    public function findProduct(int $productId): Product
    {
        $product = $this->baseQuery()->with($this->optionRelations())->find($productId);

        if (! $product || ! $product->category?->active) {
            throw new ExternalApiException('product_not_found', 'Produto não encontrado.', 404);
        }

        return $product;
    }

    /** @return array<int, array<string, mixed>> */
    public function optionGroups(int $productId): array
    {
        return $this->groupsPayload($this->findProduct($productId));
    }

    /**
     * Disponibilidade do produto em cada filial ativa da empresa.
     *
     * @return array<int, array<string, mixed>>
     */
    public function availability(int $productId): array
    {
        $product = $this->findProduct($productId);
        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $this->context->company()->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name']);
        $rows = DB::table('branch_product')
            ->where('product_id', $product->id)
            ->whereIn('branch_id', $branches->pluck('id'))
            ->get()
            ->keyBy('branch_id');

        return $branches->map(fn (Branch $branch) => [
            'branch_id' => $branch->id,
            'branch_name' => $branch->name,
            ...$this->availabilityPayload($rows[$branch->id] ?? null),
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Assinatura do que o bot mostra (produtos, preços, opções, se dá para vender), sem a quantidade em estoque:
     * a baixa de cada venda não vira aviso de cardápio alterado.
     */
    /**
     * Cardápio entregue ao parceiro (GET /catalog e ferramenta get_menu). Guarda a assinatura do que
     * ele recebeu, se ainda não houver, para o próximo catalog.updated só sair quando algo mudar de fato.
     *
     * @return array<string, mixed>
     */
    public function served(Branch $branch): array
    {
        $menu = $this->menu($branch);
        Cache::add(self::signatureKey($branch->id), $this->signature($branch), now()->addDays(7));

        return $menu;
    }

    public static function signatureKey(int $branchId): string
    {
        return "external-api:catalog-signature:{$branchId}";
    }

    public function signature(Branch $branch): string
    {
        $categories = $this->menu($branch)['categories'];

        foreach ($categories as &$category) {
            foreach ($category['products'] as &$product) {
                unset($product['availability']['quantity']);
            }
        }
        unset($category, $product);

        return hash('sha256', json_encode($categories));
    }

    public function productPayload(Product $product, ?Branch $branch, bool $withOptions, ?object $pivot = null): array
    {
        // Preço do canal WhatsApp (M-Card-2) na filial pedida; sem filial, regra da empresa.
        return PriceContext::using('whatsapp', $branch?->id, fn () => $this->buildProductPayload($product, $branch, $withOptions, $pivot));
    }

    private function buildProductPayload(Product $product, ?Branch $branch, bool $withOptions, ?object $pivot): array
    {
        if ($branch && $pivot === null) {
            $pivot = $this->pivots($branch, [$product->id])[$product->id] ?? null;
        }

        $promoActive = (bool) $product->promo_price_enabled && $product->promo_price_value !== null
            && (float) $product->effective_price < (float) $product->price;

        return [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description ? trim(html_entity_decode(strip_tags((string) $product->description))) : null,
            'description_html' => $product->description ? $product->description_html : null,
            'category_id' => $product->product_category_id,
            'price' => round((float) $product->price, 2),
            'effective_price' => round((float) $product->effective_price, 2),
            'promotion' => $promoActive ? [
                'type' => $product->promo_price_type === 'percentage' ? 'percentage' : 'fixed_price',
                'value' => round((float) $product->promo_price_value, 2),
            ] : null,
            'min_unit_price' => $product->relationLoaded('optionGroups') ? $this->pricing->minimumUnitPrice($product) : null,
            'image_url' => $product->image_url,
            'is_variant' => (bool) $product->is_variant,
            'has_options' => $product->relationLoaded('optionGroups') ? $product->optionGroups->isNotEmpty() : null,
            'sort_order' => (int) $product->sort_order,
            ...($branch ? ['availability' => $this->availabilityPayload($pivot)] : []),
            ...($withOptions ? ['option_groups' => $this->groupsPayload($product)] : []),
        ];
    }

    /**
     * Grupos e opções com o preço que o servidor cobra: adicional só conta em grupo não fixo, ou
     * no primeiro grupo de produto com variação (grupo de preço). Opção pausada vem `available=false`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function groupsPayload(Product $product): array
    {
        if (! $product->relationLoaded('optionGroups')) {
            $product->load($this->optionRelations());
        }

        return $product->optionGroups->values()->map(function (ProductOptionGroup $group, int $index) use ($product) {
            $variantPrice = $product->is_variant && $index === 0;
            $options = $group->relationLoaded('options') ? $group->options : $group->options()->get();

            return [
                'id' => $group->id,
                'name' => $group->name,
                'min' => (int) $group->min_qty,
                'max' => (int) $group->total_qty,
                'fixed' => (bool) $group->fixed,
                'allow_skip' => (bool) $group->allow_skip,
                'required' => ! $group->fixed && (int) $group->min_qty > 0 && ! $group->allow_skip,
                'is_variant_price' => $variantPrice,
                'image_url' => $group->image_url,
                'options' => $options->sortBy('sort_order')->map(fn ($option) => [
                    'id' => $option->id,
                    'name' => $option->name,
                    'description' => $option->description ? trim(strip_tags((string) $option->description)) : null,
                    'price' => ($variantPrice || ! $group->fixed) ? round((float) $option->additional_price, 2) : 0.0,
                    'max_qty' => $option->max_qty !== null ? (int) $option->max_qty : null,
                    'default_qty' => $group->fixed ? (int) $option->default_qty : 0,
                    'available' => (bool) $option->active,
                    'image_url' => $option->image_url,
                ])->values()->all(),
            ];
        })->all();
    }

    /**
     * @return array{available: bool, sellable: bool, paused: bool, supply_blocked: bool, track_stock: bool, quantity: ?int}
     */
    public function availabilityPayload(?object $pivot): array
    {
        if ($pivot === null) {
            return ['available' => false, 'sellable' => false, 'paused' => false, 'supply_blocked' => false, 'track_stock' => false, 'quantity' => null];
        }

        $trackStock = (bool) $pivot->track_stock;
        $quantity = $trackStock ? max(0, (int) $pivot->quantity) : null;
        $systemPaused = ($pivot->system_paused_at ?? null) !== null;
        $available = (bool) $pivot->available && ! $systemPaused;

        return [
            'available' => $available,
            'sellable' => $available && (! $trackStock || $quantity > 0),
            'paused' => ($pivot->paused_at ?? null) !== null || $systemPaused,
            'supply_blocked' => ($pivot->supply_blocked_at ?? null) !== null,
            'track_stock' => $trackStock,
            'quantity' => $quantity,
        ];
    }

    /** Produto da empresa da chave, ativo e liberado para o canal (sem olhar filial). */
    /** @param  int|null  $companyId  explícito fora do request (webhook de cardápio); senão a empresa da chave. */
    public function baseQuery(?int $companyId = null): Builder
    {
        return Product::withoutGlobalScopes()
            ->select('products.*')
            ->where('products.company_id', $companyId ?? $this->context->company()->id)
            ->where('products.active', true)
            ->where('products.'.self::AVAILABILITY_COLUMN, true)
            ->whereNull('products.deleted_at');
    }

    /** Vendável agora na filial: pivot disponível e com estoque. */
    public function sellableQuery(Branch $branch): Builder
    {
        return $this->baseQuery($branch->company_id)
            ->join('branch_product as bp', function ($join) use ($branch) {
                $join->on('bp.product_id', '=', 'products.id')->where('bp.branch_id', $branch->id);
            })
            ->where('bp.available', true)
            ->whereNull('bp.system_paused_at')
            ->where(fn ($q) => $q->where('bp.track_stock', false)->orWhere('bp.quantity', '>', 0));
    }

    /**
     * @param  array<int, int>  $productIds
     * @return array<int, object>
     */
    public function pivots(Branch $branch, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return DB::table('branch_product')
            ->where('branch_id', $branch->id)
            ->whereIn('product_id', $productIds)
            ->get()
            ->keyBy('product_id')
            ->all();
    }

    /** @return Collection<int, ProductCategory> */
    private function activeCategories(?int $companyId = null): Collection
    {
        return ProductCategory::withoutGlobalScopes()
            ->where('company_id', $companyId ?? $this->context->company()->id)
            ->where('active', true)
            ->orderBy('sort_order')->orderBy('name')
            ->get();
    }

    /** @return array<string, mixed> */
    private function categoryPayload(ProductCategory $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'sort_order' => (int) $category->sort_order,
        ];
    }

    /** @return array<string, mixed> */
    private function optionRelations(): array
    {
        return ['category', 'optionGroups.options', 'optionGroups.activeOptions'];
    }

    private function normalize(string $value): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($value)) ?: mb_strtolower($value);

        return trim(preg_replace('/\s+/', ' ', $ascii));
    }
}

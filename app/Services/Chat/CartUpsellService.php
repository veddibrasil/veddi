<?php

namespace App\Services\Chat;

use App\Models\Company;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Sugestão "Complete seu pedido" no carrinho do chat (M-Chat-1).
 *
 * Pares por filial ("quem leva X também leva Y") são recalculados todo dia a partir das vendas
 * confirmadas (ComputeBranchProductPairingsJob -> computeBranch). Na hora do carrinho, suggest()
 * soma a confiança dos pares dos itens do carrinho e devolve só o que o cliente consegue pedir com
 * um toque: ativo no delivery, disponível e com estoque na filial, com preço, sem escolha de opções
 * e fora do carrinho. Sem histórico suficiente, cai nos mais vendidos da filial.
 *
 * Toda consulta leva company_id e branch_id explícitos (o job roda fora de request).
 */
class CartUpsellService
{
    public static function enabledFor(?Company $company): bool
    {
        if ($company === null || ! config('catalog.upsell.enabled')) {
            return false;
        }

        $allowed = array_map('intval', (array) config('catalog.upsell.company_ids', []));

        return $allowed === [] || in_array((int) $company->id, $allowed, true);
    }

    /**
     * Recalcula os pares de uma filial. Devolve quantos pares foram gravados.
     */
    public function computeBranch(int $companyId, int $branchId): int
    {
        $since = now()->subDays(max(1, (int) config('catalog.upsell.lookback_days', 30)));
        $minSupport = max(1, (int) config('catalog.upsell.min_support', 3));
        $perProduct = max(1, (int) config('catalog.upsell.per_product', 5));

        $productOrders = [];
        $pairs = [];
        $currentOrder = null;
        $products = [];

        $flush = function () use (&$products, &$productOrders, &$pairs) {
            $unique = array_keys($products);
            foreach ($unique as $a) {
                $productOrders[$a] = ($productOrders[$a] ?? 0) + 1;
                foreach ($unique as $b) {
                    if ($a !== $b) {
                        $pairs[$a][$b] = ($pairs[$a][$b] ?? 0) + 1;
                    }
                }
            }
            $products = [];
        };

        $rows = DB::table('order_items as items')
            ->join('orders', 'orders.id', '=', 'items.order_id')
            ->where('orders.company_id', $companyId)
            ->where('orders.branch_id', $branchId)
            ->where('orders.created_at', '>=', $since)
            ->whereIn('orders.status', Order::CONFIRMED_STATUSES)
            ->whereNull('orders.staff_user_id')
            ->whereNotNull('items.product_id')
            ->where('items.unit_price', '>', 0)
            ->orderBy('items.order_id')
            ->select('items.order_id', 'items.product_id')
            ->cursor();

        foreach ($rows as $row) {
            if ($currentOrder !== null && $currentOrder !== (int) $row->order_id) {
                $flush();
            }
            $currentOrder = (int) $row->order_id;
            $products[(int) $row->product_id] = true;
        }
        $flush();

        // Só grava sugestões de um toque (produtos ativos sem grupos de opções) para não desperdiçar slots.
        $eligibleSuggested = Product::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereDoesntHave('optionGroups')
            ->pluck('id')
            ->flip();

        $now = now();
        $insert = [];

        foreach ($pairs as $productId => $suggested) {
            $suggested = array_filter(
                $suggested,
                fn (int $count, int $suggestedId) => $count >= $minSupport && isset($eligibleSuggested[$suggestedId]),
                ARRAY_FILTER_USE_BOTH,
            );
            arsort($suggested);

            foreach (array_slice($suggested, 0, $perProduct, true) as $suggestedId => $count) {
                $insert[] = [
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'product_id' => $productId,
                    'suggested_product_id' => $suggestedId,
                    'co_occurrence_count' => $count,
                    'confidence' => round($count / max(1, $productOrders[$productId]), 4),
                    'computed_at' => $now,
                ];
            }
        }

        // Produto apagado sai do cálculo (FK).
        $existing = Product::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('id', array_unique([...array_column($insert, 'product_id'), ...array_column($insert, 'suggested_product_id')]))
            ->pluck('id')->flip();
        $insert = array_values(array_filter($insert, fn (array $row) => isset($existing[$row['product_id']], $existing[$row['suggested_product_id']])));

        DB::transaction(function () use ($companyId, $branchId, $insert) {
            DB::table('branch_product_pairings')->where('company_id', $companyId)->where('branch_id', $branchId)->delete();

            foreach (array_chunk($insert, 500) as $chunk) {
                DB::table('branch_product_pairings')->insert($chunk);
            }
        });

        Cache::forget($this->topSellersKey($companyId, $branchId));

        return count($insert);
    }

    /**
     * Sugestões para o carrinho atual.
     *
     * @param  list<int>  $cartProductIds
     * @return Collection<int, Product> no máximo `catalog.upsell.max_suggestions`
     */
    public function suggest(int $companyId, int $branchId, array $cartProductIds, ?int $limit = null): Collection
    {
        $limit ??= max(1, (int) config('catalog.upsell.max_suggestions', 3));
        $cartProductIds = array_values(array_unique(array_map('intval', $cartProductIds)));

        if ($cartProductIds === []) {
            return collect();
        }

        $scores = DB::table('branch_product_pairings')
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->whereIn('product_id', $cartProductIds)
            ->whereNotIn('suggested_product_id', $cartProductIds)
            ->groupBy('suggested_product_id')
            ->selectRaw('suggested_product_id, SUM(confidence) as score, SUM(co_occurrence_count) as support')
            ->orderByDesc('score')->orderByDesc('support')->orderBy('suggested_product_id')
            ->limit($limit * 4)
            ->pluck('suggested_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $orderable = $scores === [] ? collect() : $this->orderable($companyId, $branchId, $scores);
        $picked = collect($scores)
            ->map(fn (int $id) => $orderable->get($id))
            ->filter(fn (?Product $product) => $product !== null && (float) $product->effective_price > 0)
            ->values();

        if ($picked->count() < $limit) {
            $exclude = [...$cartProductIds, ...$scores];
            $fallback = array_slice(array_values(array_diff($this->topSellers($companyId, $branchId), $exclude)), 0, $limit * 4);
            if ($fallback !== []) {
                $fallbackOrderable = $this->orderable($companyId, $branchId, $fallback);
                foreach ($fallback as $id) {
                    $product = $fallbackOrderable->get($id);
                    if ($product !== null && (float) $product->effective_price > 0) {
                        $picked->push($product);
                        if ($picked->count() >= $limit) {
                            break;
                        }
                    }
                }
            }
        }

        return $picked->take($limit)->values();
    }

    public function recordShown(int $companyId, ?int $branchId, string $sessionHash, array $productIds): void
    {
        $this->record($companyId, $branchId, $sessionHash, $productIds, 'shown');
    }

    public function recordAccepted(int $companyId, ?int $branchId, string $sessionHash, int $productId): void
    {
        $this->record($companyId, $branchId, $sessionHash, [$productId], 'accepted');
    }

    /**
     * Taxa de aceite e ticket incremental do período (painel e relatórios).
     *
     * @return array{shown: int, accepted: int, rate: ?float, items: int, revenue: float}
     */
    public function stats(int $companyId, ?int $branchId, \Carbon\CarbonInterface $from, \Carbon\CarbonInterface $until): array
    {
        $events = DB::table('chat_upsell_events')
            ->where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->groupBy('action')
            ->selectRaw('action, COUNT(*) as total')
            ->pluck('total', 'action');

        $items = DB::table('order_items as items')
            ->join('orders', 'orders.id', '=', 'items.order_id')
            ->where('orders.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('orders.branch_id', $branchId))
            ->where('orders.created_at', '>=', $from)->where('orders.created_at', '<', $until)
            ->whereIn('orders.status', Order::CONFIRMED_STATUSES)
            ->where('items.added_via_upsell', true)
            ->selectRaw('COUNT(*) as lines, COALESCE(SUM(items.subtotal), 0) as revenue')
            ->first();

        $shown = (int) ($events['shown'] ?? 0);
        $accepted = (int) ($events['accepted'] ?? 0);

        return [
            'shown' => $shown,
            'accepted' => $accepted,
            'rate' => $shown > 0 ? round($accepted * 100 / $shown, 1) : null,
            'items' => (int) ($items->lines ?? 0),
            'revenue' => (float) ($items->revenue ?? 0),
        ];
    }

    private function record(int $companyId, ?int $branchId, string $sessionHash, array $productIds, string $action): void
    {
        $now = now();

        DB::table('chat_upsell_events')->insertOrIgnore(array_map(fn (int $productId) => [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'session_hash' => $sessionHash,
            'suggested_product_id' => $productId,
            'action' => $action,
            'created_at' => $now,
        ], array_values(array_unique(array_map('intval', $productIds)))));
    }

    /** @return Collection<int, Product> chaveado por id */
    private function orderable(int $companyId, int $branchId, array $productIds): Collection
    {
        return Product::withoutGlobalScopes()
            ->where('products.company_id', $companyId)
            ->whereIn('products.id', $productIds)
            ->where('products.active', true)
            ->where('products.available_in_delivery', true)
            ->whereDoesntHave('optionGroups')
            ->join('branch_product as bp', function ($join) use ($branchId) {
                $join->on('bp.product_id', '=', 'products.id')->where('bp.branch_id', $branchId);
            })
            ->where('bp.available', true)
            ->whereNull('bp.system_paused_at')
            ->whereNull('bp.paused_at')
            ->whereNull('bp.supply_blocked_at')
            ->where(fn ($q) => $q->where('bp.track_stock', false)->orWhere('bp.quantity', '>', 0))
            ->select('products.*')
            ->get()
            ->keyBy('id');
    }

    /** @return list<int> mais vendidos da filial nos últimos dias (fallback sem histórico de pares) */
    private function topSellers(int $companyId, int $branchId): array
    {
        return Cache::remember($this->topSellersKey($companyId, $branchId), now()->addMinutes(30), fn () => DB::table('order_items as items')
            ->join('orders', 'orders.id', '=', 'items.order_id')
            ->where('orders.company_id', $companyId)
            ->where('orders.branch_id', $branchId)
            ->where('orders.created_at', '>=', now()->subDays(max(1, (int) config('catalog.upsell.lookback_days', 30))))
            ->whereIn('orders.status', Order::CONFIRMED_STATUSES)
            ->whereNull('orders.staff_user_id')
            ->whereNotNull('items.product_id')
            ->groupBy('items.product_id')
            ->selectRaw('items.product_id, SUM(items.quantity) as qty')
            ->orderByDesc('qty')->orderBy('items.product_id')
            ->limit(20)
            ->pluck('items.product_id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    private function topSellersKey(int $companyId, int $branchId): string
    {
        return "upsell:top:{$companyId}:{$branchId}";
    }
}

<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Supply\StockCostReport;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Engenharia de cardápio (M-Card-1): matriz popularidade × margem pelo método Kasavana & Smith.
 *
 * - Popularidade alta: participação nas vendas (mix) >= 70% × (1 / N), N = itens classificados.
 * - Margem alta: margem de contribuição unitária >= média ponderada (margem total / unidades).
 *
 * Vendas e custo vêm de StockCostReport::productMargins (vendas confirmadas, sem consumo de
 * funcionário; custo histórico dos insumos pela ficha técnica ou da última entrada na revenda).
 * Produto sem custo conhecido não entra na matriz: fica na lista "sem custo" com o motivo.
 * As comparações dos limiares são feitas em inteiros (centavos e unidades), sem float.
 */
class MenuEngineeringService
{
    public const STAR = 'star';

    public const PLOWHORSE = 'plowhorse';

    public const PUZZLE = 'puzzle';

    public const DOG = 'dog';

    public const CLASSES = [
        self::STAR => ['label' => 'Estrela', 'action' => 'Manter e destacar'],
        self::PLOWHORSE => ['label' => 'Cavalo de batalha', 'action' => 'Reprecificar ou revisar a ficha técnica'],
        self::PUZZLE => ['label' => 'Quebra-cabeça', 'action' => 'Destacar no cardápio e sugerir no carrinho'],
        self::DOG => ['label' => 'Abacaxi', 'action' => 'Reavaliar ou retirar'],
    ];

    public function __construct(private readonly StockCostReport $costs) {}

    /**
     * @return array{
     *     items: list<array>,
     *     without_cost: list<array>,
     *     totals: array{quantity: int, revenue_cents: int, margin_cents: int},
     *     thresholds: array{popularity_pct: float, avg_margin_cents: int},
     *     counts: array<string, int>
     * }
     */
    public function analyze(int $companyId, int $branchId, CarbonInterface $from, CarbonInterface $until, ?int $categoryId = null): array
    {
        $margins = $this->costs->productMargins($companyId, $branchId, $from, $until);

        $products = Product::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $margins->keys()->all())
            ->get(['id', 'name', 'price', 'product_category_id'])
            ->keyBy('id');

        $categories = ProductCategory::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $products->pluck('product_category_id')->filter()->unique()->all())
            ->pluck('name', 'id');

        $withRecipe = DB::table('recipe_lines')
            ->where('company_id', $companyId)
            ->whereIn('product_id', $products->keys()->all())
            ->distinct()
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $rows = [];
        $withoutCost = [];

        foreach ($margins as $productId => $margin) {
            $product = $products->get($productId);

            if ($categoryId !== null && (int) $product?->product_category_id !== $categoryId) {
                continue;
            }

            $quantity = (int) $margin['quantity'];

            if ($quantity <= 0) {
                continue;
            }

            $row = [
                'product_id' => (int) $productId,
                'name' => $product?->name ?? $margin['name'],
                'category' => $product ? ($categories[$product->product_category_id] ?? null) : null,
                'category_id' => $product?->product_category_id,
                'menu_price_cents' => $product ? Money::toCents($product->price) : null,
                'quantity' => $quantity,
                'revenue_cents' => Money::toCents($margin['revenue']),
                'has_recipe' => in_array((int) $productId, $withRecipe, true),
                'exists' => $product !== null,
            ];

            if ($margin['cost'] === null) {
                $row['reason'] = $row['has_recipe']
                    ? 'Insumo sem custo médio no período (lance a entrada com custo)'
                    : 'Sem ficha técnica e sem entrada de revenda com custo';
                $withoutCost[] = $row;

                continue;
            }

            $row['cost_cents'] = Money::toCents($margin['cost']);
            $row['margin_cents'] = $row['revenue_cents'] - $row['cost_cents'];
            $row['unit_price_cents'] = intdiv($row['revenue_cents'] + intdiv($quantity, 2), $quantity);
            $row['unit_cost_cents'] = intdiv($row['cost_cents'] + intdiv($quantity, 2), $quantity);
            $row['unit_margin_cents'] = $row['unit_price_cents'] - $row['unit_cost_cents'];
            $rows[] = $row;
        }

        $count = count($rows);
        $totalQuantity = array_sum(array_column($rows, 'quantity'));
        $totalMargin = array_sum(array_column($rows, 'margin_cents'));
        $totalRevenue = array_sum(array_column($rows, 'revenue_cents'));
        $counts = array_fill_keys(array_keys(self::CLASSES), 0);

        foreach ($rows as &$row) {
            // mix >= 0,7 / N  ⇔  quantidade × N × 10 >= total × 7
            $popular = $totalQuantity * 7 <= $row['quantity'] * $count * 10;
            // margem unitária >= margem total / total de unidades  ⇔  margem × total >= margem total × quantidade
            $profitable = $totalMargin * $row['quantity'] <= $row['margin_cents'] * $totalQuantity;

            $row['class'] = match (true) {
                $popular && $profitable => self::STAR,
                $popular => self::PLOWHORSE,
                $profitable => self::PUZZLE,
                default => self::DOG,
            };
            $row['popular'] = $popular;
            $row['profitable'] = $profitable;
            $row['mix_pct'] = $totalQuantity > 0 ? round($row['quantity'] * 100 / $totalQuantity, 2) : 0.0;
            $row['margin_pct'] = $row['revenue_cents'] > 0 ? round($row['margin_cents'] * 100 / $row['revenue_cents'], 1) : null;
            $row['label'] = self::CLASSES[$row['class']]['label'];
            $row['action'] = self::CLASSES[$row['class']]['action'];
            $counts[$row['class']]++;
        }
        unset($row);

        usort($rows, fn (array $a, array $b) => [$b['quantity'], $a['name']] <=> [$a['quantity'], $b['name']]);
        usort($withoutCost, fn (array $a, array $b) => [$b['quantity'], $a['name']] <=> [$a['quantity'], $b['name']]);

        return [
            'items' => $rows,
            'without_cost' => $withoutCost,
            'totals' => ['quantity' => $totalQuantity, 'revenue_cents' => $totalRevenue, 'margin_cents' => $totalMargin],
            'thresholds' => [
                'popularity_pct' => $count > 0 ? round(70 / $count, 2) : 0.0,
                'avg_margin_cents' => $totalQuantity > 0 ? intdiv($totalMargin, $totalQuantity) : 0,
            ],
            'counts' => $counts,
        ];
    }

    public static function enabledFor(?\App\Models\Company $company): bool
    {
        if ($company === null || ! config('catalog.menu_engineering.enabled')) {
            return false;
        }

        $allowed = array_map('intval', (array) config('catalog.menu_engineering.company_ids', []));

        return $allowed === [] || in_array((int) $company->id, $allowed, true);
    }
}

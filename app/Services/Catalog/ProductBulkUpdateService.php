<?php

namespace App\Services\Catalog;

use App\Jobs\SyncFood99CatalogJob;
use App\Jobs\SyncKeetaCatalogJob;
use App\Models\Company;
use App\Models\Food99Integration;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Scopes\CompanyScope;
use App\Services\Order\MenuCache;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Atualização em massa de produtos (preço, categoria, ativo e canais) numa transação atômica.
 * Sempre valida pertencimento à empresa no servidor e limpa cache de cardápio.
 */
class ProductBulkUpdateService
{
    public const CHANNEL_COLUMNS = [
        'available_in_pdv',
        'available_in_delivery',
        'available_in_ifood',
        'available_in_99food',
        'available_in_keeta',
        'available_in_totem',
    ];

    /**
     * Calcula novo preço em reais (2 casas) usando centavos inteiros.
     */
    public static function adjustPrice(float $currentPrice, string $mode, float $amount): float
    {
        $cents = Money::toCents($currentPrice);

        $newCents = match ($mode) {
            'percent_up' => (int) round($cents * (1 + $amount / 100)),
            'percent_down' => (int) round($cents * (1 - $amount / 100)),
            'fixed_up' => $cents + Money::toCents($amount),
            'fixed_down' => $cents - Money::toCents($amount),
            default => $cents,
        };

        return Money::toFloat(max(1, $newCents));
    }

    /**
     * @param  array<int, array<string, mixed>>  $changes  product_id => fields
     * @return array{updated: int, ids: array<int, int>}
     */
    public function apply(Company $company, array $changes, ?int $lockedBranchId = null): array
    {
        if ($changes === []) {
            return ['updated' => 0, 'ids' => []];
        }

        $productIds = array_map('intval', array_keys($changes));

        $products = Product::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereHas('branches', fn ($b) => $b->where('branches.id', $lockedBranchId)))
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $validCategories = ProductCategory::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->pluck('id')
            ->flip();

        $updatedIds = [];
        $hasCatalogChange = false;

        DB::transaction(function () use ($company, $changes, $products, $validCategories, &$updatedIds, &$hasCatalogChange) {
            foreach ($changes as $rawId => $row) {
                $product = $products->get((int) $rawId);
                if (! $product) {
                    continue;
                }

                $dirty = [];
                if (array_key_exists('name', $row)) {
                    $name = trim((string) $row['name']);
                    if ($name === '' || mb_strlen($name) > 255) {
                        throw \Illuminate\Validation\ValidationException::withMessages(["rows.{$rawId}.name" => 'Informe um nome de até 255 caracteres.']);
                    }
                    if ($name !== $product->name) {
                        $dirty['name'] = $name;
                        $hasCatalogChange = true;
                    }
                }

                if (array_key_exists('price', $row) && ! $product->is_variant) {
                    $newPrice = Money::toFloat(max(1, Money::toCents((float) $row['price'])));
                    if (Money::toCents((float) $product->price) !== Money::toCents($newPrice)) {
                        $dirty['price'] = $newPrice;
                        $hasCatalogChange = true;
                    }
                }

                if (array_key_exists('product_category_id', $row)) {
                    $catId = (int) $row['product_category_id'];
                    if (isset($validCategories[$catId]) && $catId !== (int) $product->product_category_id) {
                        $dirty['product_category_id'] = $catId;
                        $hasCatalogChange = true;
                    }
                }

                if (array_key_exists('active', $row)) {
                    $active = (bool) $row['active'];
                    if ($active !== (bool) $product->active) {
                        $dirty['active'] = $active;
                        $hasCatalogChange = true;
                    }
                }

                foreach (self::CHANNEL_COLUMNS as $col) {
                    if (! array_key_exists($col, $row)) {
                        continue;
                    }
                    if ($col === 'available_in_pdv' && ! $company->pdv_module_enabled) {
                        continue;
                    }
                    if (in_array($col, ['available_in_ifood', 'available_in_99food', 'available_in_keeta'], true) && ! $company->canUseIfoodIntegration()) {
                        continue;
                    }
                    if ($col === 'available_in_totem' && ! $company->canUseKiosk()) {
                        continue;
                    }
                    $val = (bool) $row[$col];
                    if ($val !== (bool) $product->{$col}) {
                        $dirty[$col] = $val;
                        $hasCatalogChange = true;
                    }
                }

                if ($dirty === []) {
                    continue;
                }

                Product::withoutGlobalScope(CompanyScope::class)
                    ->where('company_id', $company->id)
                    ->whereKey($product->id)
                    ->update($dirty);

                $updatedIds[] = $product->id;
            }
        });

        if ($updatedIds !== []) {
            app(MenuCache::class)->forgetCompany($company->id);
        }

        if ($hasCatalogChange && $updatedIds !== []) {
            if (config('keeta.enabled')) {
                SyncKeetaCatalogJob::debounceForCompany($company->id);
            }
            if (config('food99.enabled')) {
                Food99Integration::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('status', Food99Integration::STATUS_ACTIVE)
                    ->whereNotNull('catalog_published_at')
                    ->pluck('branch_id')
                    ->each(fn (int $branchId) => SyncFood99CatalogJob::debounce($branchId));
            }
        }

        return ['updated' => count($updatedIds), 'ids' => $updatedIds];
    }
}

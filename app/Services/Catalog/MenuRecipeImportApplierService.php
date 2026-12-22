<?php

namespace App\Services\Catalog;

use App\Jobs\PauseProductsBySupplyJob;
use App\Models\Company;
use App\Models\MenuImportJob;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\StockItem;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aplica fichas técnicas revisadas da etapa pós-importação de cardápio em transação única.
 */
class MenuRecipeImportApplierService
{
    /**
     * Produtos importados pelo job que o usuário atual pode gerenciar e que não usam estoque por unidade.
     *
     * @return Collection<int, Product>
     */
    public function accessibleProducts(Company $company, MenuImportJob $job, ?int $lockedBranchId = null): Collection
    {
        $productIds = array_values(array_unique(array_filter(
            array_map('intval', (array) $job->imported_product_ids),
            static fn (int $id) => $id > 0,
        )));

        if ($productIds === []) {
            return collect();
        }

        $products = Product::withoutGlobalScopes()
            ->with(['category', 'branches:id'])
            ->where('company_id', $company->id)
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->get();

        if ($lockedBranchId === null) {
            return $products;
        }

        return $products->filter(static function (Product $product) use ($lockedBranchId) {
            if ($product->branches->isEmpty()) {
                return true;
            }

            return $product->branches->contains('id', $lockedBranchId);
        })->values();
    }

    /**
     * @param  list<array<string, mixed>>  $productRows
     * @return array{products_updated: int, lines_created: int, stock_items_created: int}
     */
    public function apply(Company $company, MenuImportJob $job, array $productRows): array
    {
        if ((int) $job->company_id !== (int) $company->id) {
            abort(403);
        }

        abort_unless($company->canUseSupplyStock() && $company->stock_module_enabled, 403);

        if ($job->status !== MenuImportJob::STATUS_APPLIED
            || $job->recipe_status !== MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW) {
            throw ValidationException::withMessages([
                'recipeRows' => 'Estas fichas técnicas já foram aplicadas ou ainda não estão prontas para revisão.',
            ]);
        }

        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $accessible = $this->accessibleProducts($company, $job, $lockedBranchId)->keyBy('id');

        $trackedProductIds = $accessible->isEmpty()
            ? []
            : DB::table('branch_product')
                ->whereIn('product_id', $accessible->keys()->all())
                ->where('track_stock', true)
                ->pluck('product_id')
                ->map(static fn ($id) => (int) $id)
                ->flip()
                ->all();

        $allStockItems = StockItem::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->get();

        $activeById = [];
        $activeByNorm = [];
        $archivedByNorm = [];
        foreach ($allStockItems as $item) {
            $norm = MenuRecipeReview::normalizeName($item->name);
            if ($item->trashed()) {
                if ($norm !== '') {
                    $archivedByNorm[$norm] = $item;
                }
            } else {
                $activeById[$item->id] = $item;
                if ($norm !== '') {
                    $activeByNorm[$norm] = $item;
                }
            }
        }

        $validatedPlan = [];
        $newItemsByNorm = [];
        $seenProducts = [];

        foreach ($productRows as $rowIndex => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(['recipeRows' => 'Produto inválido na revisão de fichas técnicas.']);
            }
            if (empty($row['selected'])) {
                continue;
            }

            $productId = isset($row['product_id']) && is_numeric($row['product_id']) ? (int) $row['product_id'] : 0;
            $product = $accessible->get($productId);
            abort_unless($product !== null, 403);

            if (isset($seenProducts[$productId])) {
                throw ValidationException::withMessages(['recipeRows' => "O produto {$product->name} aparece repetido na revisão."]);
            }
            $seenProducts[$productId] = true;

            if (isset($trackedProductIds[$productId])) {
                throw ValidationException::withMessages([
                    'recipeRows' => "{$product->name} usa controle de estoque por unidade em uma filial. Desmarque-o ou desative o estoque unitário antes de criar ficha técnica.",
                ]);
            }

            $rawLines = is_array($row['lines'] ?? null) ? $row['lines'] : [];
            if ($rawLines === []) {
                throw ValidationException::withMessages([
                    'recipeRows' => "{$product->name} está marcado, mas não tem nenhum insumo. Adicione ao menos um insumo ou desmarque o produto.",
                ]);
            }

            $productLines = [];
            $seenInProduct = [];

            foreach ($rawLines as $lineIndex => $rawLine) {
                if (! is_array($rawLine)) {
                    throw ValidationException::withMessages(['recipeRows' => "{$product->name}: linha de insumo inválida."]);
                }

                $qty = MenuRecipeReview::quantity($rawLine['quantity'] ?? null);
                if ($qty === null) {
                    $pos = $lineIndex + 1;
                    throw ValidationException::withMessages([
                        'recipeRows' => "{$product->name} (insumo {$pos}): informe uma quantidade maior que zero.",
                    ]);
                }

                $context = is_string($rawLine['context'] ?? null) ? $rawLine['context'] : 'always';
                if (! isset(MenuRecipeReview::CONTEXTS[$context])) {
                    throw ValidationException::withMessages([
                        'recipeRows' => "{$product->name}: contexto de consumo inválido.",
                    ]);
                }

                $rawStockItemId = $rawLine['stock_item_id'] ?? null;
                $hasExplicitId = $rawStockItemId !== null && $rawStockItemId !== '' && (int) $rawStockItemId > 0;

                if ($hasExplicitId) {
                    $stockItemId = (int) $rawStockItemId;
                    $existing = $activeById[$stockItemId] ?? null;
                    abort_unless($existing !== null, 403);

                    $targetKey = 'id:'.$existing->id;
                    $displayName = $existing->name;
                    $entry = [
                        'mode' => 'existing',
                        'stock_item_id' => $existing->id,
                        'quantity' => $qty,
                        'context' => $context,
                    ];
                } else {
                    $name = MenuRecipeReview::cleanName($rawLine['name'] ?? '');
                    if ($name === '') {
                        $pos = $lineIndex + 1;
                        throw ValidationException::withMessages([
                            'recipeRows' => "{$product->name} (insumo {$pos}): informe o nome do novo insumo ou selecione um existente.",
                        ]);
                    }

                    $kind = is_string($rawLine['kind'] ?? null) ? $rawLine['kind'] : 'ingredient';
                    $unit = is_string($rawLine['unit'] ?? null) ? $rawLine['unit'] : 'g';
                    if (! isset(MenuRecipeReview::KINDS[$kind]) || ! isset(MenuRecipeReview::UNITS[$unit])) {
                        throw ValidationException::withMessages([
                            'recipeRows' => "{$product->name} ({$name}): tipo ou unidade de insumo inválidos.",
                        ]);
                    }

                    $norm = MenuRecipeReview::normalizeName($name);
                    if (isset($archivedByNorm[$norm])) {
                        throw ValidationException::withMessages([
                            'recipeRows' => "{$product->name}: já existe um insumo arquivado chamado «{$archivedByNorm[$norm]->name}». Restaure-o em Estoque > Itens ou escolha outro insumo.",
                        ]);
                    }

                    if (isset($activeByNorm[$norm])) {
                        $existing = $activeByNorm[$norm];
                        $targetKey = 'id:'.$existing->id;
                        $displayName = $existing->name;
                        $entry = [
                            'mode' => 'existing',
                            'stock_item_id' => $existing->id,
                            'quantity' => $qty,
                            'context' => $context,
                        ];
                    } else {
                        if (isset($newItemsByNorm[$norm]) && $newItemsByNorm[$norm]['unit'] !== $unit) {
                            throw ValidationException::withMessages([
                                'recipeRows' => "O novo insumo «{$name}» aparece com unidades diferentes ({$newItemsByNorm[$norm]['unit']} e {$unit}). Use a mesma unidade em todos os produtos.",
                            ]);
                        }
                        $newItemsByNorm[$norm] ??= [
                            'name' => $name,
                            'kind' => $kind,
                            'unit' => $unit,
                        ];
                        $targetKey = 'new:'.$norm;
                        $displayName = $newItemsByNorm[$norm]['name'];
                        $entry = [
                            'mode' => 'new',
                            'norm' => $norm,
                            'quantity' => $qty,
                            'context' => $context,
                        ];
                    }
                }

                $dedupeKey = $targetKey.'|'.$context;
                if (isset($seenInProduct[$dedupeKey])) {
                    throw ValidationException::withMessages([
                        'recipeRows' => "{$product->name}: o insumo «{$displayName}» está repetido no mesmo contexto.",
                    ]);
                }
                $seenInProduct[$dedupeKey] = true;
                $productLines[] = $entry;
            }

            $validatedPlan[] = [
                'product_id' => $productId,
                'lines' => $productLines,
            ];
        }

        if ($validatedPlan === []) {
            throw ValidationException::withMessages([
                'recipeRows' => 'Marque ao menos um produto com insumos para salvar as fichas técnicas.',
            ]);
        }

        $stats = DB::transaction(function () use ($company, $job, $validatedPlan, $newItemsByNorm) {
            $claimed = MenuImportJob::withoutGlobalScopes()
                ->whereKey($job->id)
                ->where('company_id', $company->id)
                ->where('recipe_status', MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW)
                ->update([
                    'recipe_status' => MenuImportJob::RECIPE_STATUS_APPLIED,
                    'recipes_applied_at' => now(),
                ]);

            if ($claimed === 0) {
                throw ValidationException::withMessages([
                    'recipeRows' => 'Estas fichas técnicas já foram aplicadas.',
                ]);
            }

            $createdStockItemIds = [];
            $stockItemsCreated = 0;

            foreach ($newItemsByNorm as $norm => $spec) {
                $item = StockItem::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'name' => $spec['name'],
                    'kind' => $spec['kind'],
                    'unit' => $spec['unit'],
                    'purchase_unit_factor' => 1,
                    'active' => true,
                ]);
                $createdStockItemIds[$norm] = $item->id;
                $stockItemsCreated++;
            }

            $productsUpdated = 0;
            $linesCreated = 0;
            $affectedProductIds = [];

            foreach ($validatedPlan as $plan) {
                $productCreatedAny = false;
                foreach ($plan['lines'] as $line) {
                    $stockItemId = $line['mode'] === 'existing'
                        ? $line['stock_item_id']
                        : $createdStockItemIds[$line['norm']];

                    $alreadyExists = RecipeLine::withoutGlobalScopes()
                        ->where('product_id', $plan['product_id'])
                        ->where('stock_item_id', $stockItemId)
                        ->where('context', $line['context'])
                        ->whereNull('product_option_id')
                        ->exists();

                    if ($alreadyExists) {
                        continue;
                    }

                    RecipeLine::create([
                        'company_id' => $company->id,
                        'product_id' => $plan['product_id'],
                        'product_option_id' => null,
                        'stock_item_id' => $stockItemId,
                        'quantity' => $line['quantity'],
                        'context' => $line['context'],
                    ]);

                    $linesCreated++;
                    $productCreatedAny = true;
                }

                if ($productCreatedAny) {
                    $productsUpdated++;
                    $affectedProductIds[] = (int) $plan['product_id'];
                }
            }

            return [
                'products_updated' => $productsUpdated,
                'lines_created' => $linesCreated,
                'stock_items_created' => $stockItemsCreated,
                'affected_product_ids' => $affectedProductIds,
            ];
        });

        $job->forceFill([
            'recipe_status' => MenuImportJob::RECIPE_STATUS_APPLIED,
            'recipes_applied_at' => now(),
        ])->syncOriginal(['recipe_status', 'recipes_applied_at']);

        $affectedProductIds = $stats['affected_product_ids'];
        unset($stats['affected_product_ids']);

        if ($stats['lines_created'] > 0 && $company->canUseSupplyStock() && $company->stock_module_enabled) {
            $access = app(ModuleAccess::class);
            $branchIds = DB::table('branch_product')
                ->join('branches', 'branches.id', '=', 'branch_product.branch_id')
                ->where('branches.company_id', $company->id)
                ->where('branches.active', true)
                ->whereIn('branch_product.product_id', $affectedProductIds)
                ->distinct()
                ->pluck('branch_product.branch_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $branchId) => $access->has($branchId, 'stock'))
                ->values();

            if ($branchIds->isEmpty()) {
                $branchIds = $access->branchesWith($company, 'stock')
                    ->pluck('id')
                    ->map(static fn ($id) => (int) $id);
            }

            foreach ($branchIds as $branchId) {
                PauseProductsBySupplyJob::dispatch($branchId, $company->id);
            }
        }

        return $stats;
    }
}

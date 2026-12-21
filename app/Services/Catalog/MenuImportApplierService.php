<?php

namespace App\Services\Catalog;

use App\Models\Company;
use App\Models\MenuImportJob;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\MenuCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aplica itens revisados de uma importação de cardápio com IA em transação única (M-Card-3, onda 4).
 */
class MenuImportApplierService
{
    public function assertDailyLimit(Company $company): void
    {
        $limit = max(1, (int) config('ai.menu_import_daily_limit', 3));
        $todayCount = MenuImportJob::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereDate('created_at', now()->toDateString())
            ->countsTowardDailyLimit()
            ->count();

        if ($todayCount >= $limit) {
            throw ValidationException::withMessages([
                'source' => "Limite diário de {$limit} importações de cardápio atingido para hoje.",
            ]);
        }
    }

    /**
     * @param  list<array{category: string, name: string, description?: ?string, price: float, selected?: bool}>  $rows
     * @return array{categories_created: int, products_created: int}
     */
    public function apply(Company $company, MenuImportJob $job, array $rows): array
    {
        if ((int) $job->company_id !== (int) $company->id) {
            abort(403);
        }

        // Importação aplicada (ou que nem chegou à revisão) não entra de novo: evita produto duplicado por reenvio.
        if ($job->status !== MenuImportJob::STATUS_READY_FOR_REVIEW) {
            throw ValidationException::withMessages(['rows' => 'Esta importação já foi aplicada ou ainda não está pronta para revisão.']);
        }

        $selected = array_values(array_filter($rows, fn (array $r) => (bool) ($r['selected'] ?? true)));
        if ($selected === []) {
            throw ValidationException::withMessages(['rows' => 'Selecione ao menos um item para importar.']);
        }

        foreach ($selected as $row) {
            $name = trim(strip_tags((string) ($row['name'] ?? '')));
            $price = (float) ($row['price'] ?? -1);
            if ($name === '' || $price < 0) {
                throw ValidationException::withMessages(['rows' => 'Todos os itens selecionados precisam ter nome válido e preço maior ou igual a zero.']);
            }
        }

        $stats = DB::transaction(function () use ($company, $job, $selected) {
            // Reserva a importação com UPDATE condicional: clique duplo não cria produto duas vezes.
            $claimed = MenuImportJob::withoutGlobalScopes()
                ->whereKey($job->id)
                ->where('status', MenuImportJob::STATUS_READY_FOR_REVIEW)
                ->update(['status' => MenuImportJob::STATUS_APPLIED, 'applied_at' => now()]);
            if ($claimed === 0) {
                throw ValidationException::withMessages(['rows' => 'Esta importação já foi aplicada.']);
            }

            $existingCats = ProductCategory::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->get()
                ->keyBy(fn (ProductCategory $c) => mb_strtolower(trim($c->name)));

            $nextCatSort = ((int) ProductCategory::withoutGlobalScopes()->where('company_id', $company->id)->max('sort_order')) + 1;
            $nextProdSort = ((int) Product::withoutGlobalScopes()->where('company_id', $company->id)->max('sort_order')) + 1;
            $categoriesCreated = 0;
            $productsCreated = 0;

            foreach ($selected as $row) {
                $catName = trim(strip_tags((string) ($row['category'] ?? 'Geral'))) ?: 'Geral';
                $catKey = mb_strtolower($catName);

                $category = $existingCats->get($catKey);
                if (! $category) {
                    $category = ProductCategory::withoutGlobalScopes()->create([
                        'company_id' => $company->id,
                        'name' => mb_substr($catName, 0, 80),
                        'active' => true,
                        'sort_order' => $nextCatSort++,
                    ]);
                    $existingCats->put($catKey, $category);
                    $categoriesCreated++;
                }

                Product::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'product_category_id' => $category->id,
                    'name' => mb_substr(trim(strip_tags((string) $row['name'])), 0, 120),
                    'description' => isset($row['description']) && trim((string) $row['description']) !== ''
                        ? mb_substr(trim(strip_tags((string) $row['description'])), 0, 500)
                        : null,
                    'price' => round((float) $row['price'], 2),
                    'active' => true,
                    'available_in_delivery' => true,
                    'available_in_pdv' => (bool) $company->pdv_module_enabled,
                    'available_in_totem' => false,
                    'sort_order' => $nextProdSort++,
                ]);
                $productsCreated++;
            }

            return [
                'categories_created' => $categoriesCreated,
                'products_created' => $productsCreated,
            ];
        });

        rescue(fn () => MenuCache::invalidateCompany($company->id), report: false);

        return $stats;
    }
}

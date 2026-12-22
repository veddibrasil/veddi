<?php

namespace App\Jobs;

use App\Contracts\MenuRecipeAiProviderInterface;
use App\Models\Company;
use App\Models\MenuImportJob;
use App\Models\Product;
use App\Models\StockItem;
use App\Services\Catalog\MenuRecipeReview;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SuggestImportedRecipesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $menuImportJobId)
    {
        $this->onQueue('low');
    }

    public function handle(MenuRecipeAiProviderInterface $provider): void
    {
        $job = MenuImportJob::withoutGlobalScopes()->find($this->menuImportJobId);
        if (! $job
            || $job->status !== MenuImportJob::STATUS_APPLIED
            || $job->recipe_status === MenuImportJob::RECIPE_STATUS_APPLIED) {
            return;
        }

        $job->update([
            'recipe_status' => MenuImportJob::RECIPE_STATUS_GENERATING,
            'recipe_error_message' => null,
        ]);

        try {
            $company = Company::withoutGlobalScopes()->find($job->company_id);
            if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
                throw new RuntimeException('O módulo de Estoque Geral não está ativo para esta empresa.');
            }

            $productIds = array_values(array_unique(array_filter(
                array_map('intval', (array) $job->imported_product_ids),
                static fn (int $id) => $id > 0,
            )));

            if ($productIds === []) {
                throw new RuntimeException('Esta importação não possui produtos vinculados para sugerir fichas técnicas.');
            }

            $productsWithRecipe = DB::table('recipe_lines')
                ->where('company_id', $job->company_id)
                ->whereIn('product_id', $productIds)
                ->whereNull('product_option_id')
                ->pluck('product_id')
                ->map(static fn ($id) => (int) $id)
                ->all();

            $productsTrackingStock = DB::table('branch_product')
                ->whereIn('product_id', $productIds)
                ->where('track_stock', true)
                ->pluck('product_id')
                ->map(static fn ($id) => (int) $id)
                ->all();

            $excluded = array_flip(array_merge($productsWithRecipe, $productsTrackingStock));

            $eligibleProducts = Product::withoutGlobalScopes()
                ->with('category')
                ->where('company_id', $job->company_id)
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->get()
                ->reject(static fn (Product $p) => isset($excluded[$p->id]))
                ->values();

            if ($eligibleProducts->isEmpty()) {
                throw new RuntimeException('Os produtos desta importação já possuem ficha técnica ou controle de estoque por unidade.');
            }

            $productPayload = $eligibleProducts->map(static fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'category' => $p->category?->name ?? 'Geral',
                'description' => (string) ($p->description ?? ''),
            ])->all();

            $existingItems = StockItem::withoutGlobalScopes()
                ->where('company_id', $job->company_id)
                ->where('active', true)
                ->orderBy('name')
                ->get(['name', 'kind', 'unit'])
                ->map(static fn (StockItem $item) => [
                    'name' => $item->name,
                    'kind' => $item->kind,
                    'unit' => $item->unit,
                ])
                ->all();

            $raw = $provider->suggest($productPayload, $existingItems);
            $eligibleIds = $eligibleProducts->pluck('id')->map(static fn ($id) => (int) $id)->all();
            $sanitized = MenuRecipeReview::sanitizePayload($raw, $eligibleIds);

            if ($sanitized['products'] === []) {
                throw new RuntimeException('Não foi possível sugerir insumos para os produtos desta importação.');
            }

            // Garante que todos os produtos elegíveis apareçam na revisão (mesmo itens de revenda com lines: []).
            $byId = collect($sanitized['products'])->keyBy('product_id');
            $complete = [];
            foreach ($eligibleIds as $id) {
                $complete[] = $byId->get($id) ?? ['product_id' => $id, 'lines' => []];
            }

            $job->update([
                'recipe_status' => MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW,
                'recipe_payload' => ['products' => $complete],
                'recipe_error_message' => null,
            ]);
        } catch (Throwable $e) {
            $job->update([
                'recipe_status' => MenuImportJob::RECIPE_STATUS_FAILED,
                'recipe_error_message' => $e instanceof RuntimeException
                    ? mb_substr($e->getMessage(), 0, 500)
                    : 'Não foi possível gerar sugestões de ficha técnica agora. Tente novamente.',
            ]);
            report($e);
        }
    }
}

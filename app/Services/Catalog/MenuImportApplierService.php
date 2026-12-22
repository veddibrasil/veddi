<?php

namespace App\Services\Catalog;

use App\Jobs\ImportMenuPhoto;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MenuImportJob;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductChannelPrice;
use App\Models\ProductOptionGroup;
use App\Services\Supply\BarcodeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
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
     * @param  list<array<string, mixed>>  $rows
     * @return array{categories_created: int, products_created: int}
     */
    public function apply(Company $company, MenuImportJob $job, array $rows, ?int $setupBranchId = null): array
    {
        if ((int) $job->company_id !== (int) $company->id) {
            abort(403);
        }

        // Importação aplicada (ou que nem chegou à revisão) não entra de novo: evita produto duplicado por reenvio.
        if ($job->status !== MenuImportJob::STATUS_READY_FOR_REVIEW) {
            throw ValidationException::withMessages(['rows' => 'Esta importação já foi aplicada ou ainda não está pronta para revisão.']);
        }

        $availability = MenuImportReview::availability($company);
        $channels = MenuImportReview::priceChannels($company, $availability);
        $source = collect($job->extracted_payload['categories'] ?? [])->pluck('products')->flatten(1);
        $selected = [];
        $barcodes = [];
        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(['rows' => 'Item inválido na revisão.']);
            }
            if ($row['selected'] ?? true) {
                $number = (int) $index + 1;
                $product = $this->validateProduct($row, $number, $availability, $channels);
                $code = BarcodeResolver::normalize($product['barcode']);
                if ($code !== '') {
                    if (isset($barcodes[$code]) || app(BarcodeResolver::class)->isProductBarcodeTakenInCompany($company->id, $code)) {
                        throw ValidationException::withMessages(['rows' => "Item {$number} — Código de barras repetido na importação ou já cadastrado na empresa."]);
                    }
                    $barcodes[$code] = true;
                }
                $product['barcode'] = $code !== '' ? $code : null;
                $photo = $source->get($index)['photo_url'] ?? null;
                if (! empty($row['import_photo']) && $job->source_type === 'url' && is_string($photo) && ImportMenuPhoto::allowed($photo)) {
                    if ($photo !== ($row['photo_url'] ?? null)) {
                        throw ValidationException::withMessages(['rows' => "Item {$number} — A imagem mudou. Abra a revisão novamente."]);
                    }
                    $product['photo'] = $photo;
                } elseif ($job->source_type === 'pdf' && ! empty($row['pdf_photo']) && is_string($row['pdf_photo']) && preg_match('/^[a-f0-9]{64}$/D', $row['pdf_photo'])) {
                    $product['photo'] = $row['pdf_photo'];
                }
                $selected[] = $product;
            }
        }
        if ($selected === []) {
            throw ValidationException::withMessages(['rows' => 'Selecione ao menos um item para importar.']);
        }

        $locked = auth()->user()?->lockedBranchId($company);
        abort_if($locked && $setupBranchId && $locked !== $setupBranchId, 403);
        $targetBranchId = $locked ?? $setupBranchId;
        $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)
            ->when($targetBranchId, fn ($query) => $query->whereKey($targetBranchId))->pluck('id')->all();
        abort_if($targetBranchId !== null && (! $targetBranchId || ! $branches), 403);

        $stats = DB::transaction(function () use ($company, $job, $selected, $branches, $targetBranchId) {
            // Reserva a importação com UPDATE condicional: clique duplo não cria produto duas vezes.
            $claimed = MenuImportJob::withoutGlobalScopes()
                ->whereKey($job->id)
                ->where('company_id', $company->id)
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
            $createdProductIds = [];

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

                $product = Product::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'product_category_id' => $category->id,
                    'name' => $row['name'],
                    'description' => $row['description'] ?: null,
                    'barcode' => $row['barcode'],
                    'prep_time_minutes' => $row['prep_time_minutes'] ?: null,
                    'price' => $row['price'],
                    'is_variant' => $row['is_variant'],
                    'promo_price_enabled' => $row['promo_price'] !== null,
                    'promo_price_type' => $row['promo_type'],
                    'promo_price_value' => $row['promo_price'],
                    'active' => $row['active'],
                    'sort_order' => $nextProdSort++,
                ] + $row['flags']);
                if (isset($row['photo'])) {
                    ImportMenuPhoto::dispatch($company->id, $product->id, $row['photo'], $job->source_type === 'pdf' ? $job->id : null)->afterCommit();
                }
                $product->branches()->attach($branches, ['available' => true]);
                foreach ($row['option_groups'] as $i => $data) {
                    $group = ProductOptionGroup::create([
                        'company_id' => $company->id, 'name' => $data['name'],
                        'min_qty' => $data['min'], 'total_qty' => $data['max'],
                        'fixed' => false, 'allow_skip' => (int) $data['min'] === 0, 'sort_order' => $i,
                    ]);
                    $product->optionGroups()->attach($group, ['sort_order' => $i]);
                    foreach ($data['options'] as $j => $option) {
                        $group->options()->create([
                            'name' => $option['name'], 'description' => $option['description'],
                            'additional_price' => $option['price'], 'active' => $option['active'],
                            'default_qty' => 0, 'sort_order' => $j,
                        ]);
                    }
                }
                foreach ($row['channel_prices'] as $channel => $value) {
                    if ($value !== null) {
                        ProductChannelPrice::create([
                            'company_id' => $company->id, 'product_id' => $product->id, 'branch_id' => $targetBranchId,
                            'channel' => $channel, 'mode' => 'fixed', 'value' => $value, 'round_to' => 'none',
                        ]);
                    }
                }
                $createdProductIds[] = $product->id;
                $productsCreated++;
            }

            MenuImportJob::withoutGlobalScopes()
                ->whereKey($job->id)
                ->where('company_id', $company->id)
                ->update(['imported_product_ids' => json_encode($createdProductIds, JSON_THROW_ON_ERROR)]);

            return [
                'categories_created' => $categoriesCreated,
                'products_created' => $productsCreated,
                'product_ids' => $createdProductIds,
            ];
        });

        $job->forceFill([
            'status' => MenuImportJob::STATUS_APPLIED,
            'applied_at' => now(),
            'imported_product_ids' => $stats['product_ids'],
        ])->syncOriginal(['status', 'applied_at', 'imported_product_ids']);
        rescue(fn () => ProductPriceResolver::changed($company->id), report: false);

        return $stats;
    }

    private function validateProduct(array $input, int $number, array $availability, array $channels): array
    {
        $fail = static function (string $message) use ($number): never {
            throw ValidationException::withMessages(['rows' => "Item {$number} — {$message}"]);
        };
        $money = 'numeric|decimal:0,2|between:0.01,999999.99';
        $nameLimit = isset($availability['ifood']) && ! empty($input['availability']['ifood']) ? 100 : 150;
        $percentage = ($input['promo_type'] ?? '') === 'percentage';
        $validator = Validator::make($input, [
            'name' => "required|string|max:$nameLimit",
            'category' => 'nullable|string|max:80',
            'description' => 'nullable|string|max:5000',
            'barcode' => 'nullable|string|max:60',
            'prep_time_minutes' => 'nullable|integer|between:1,1440',
            'availability' => 'array',
            'availability.*' => 'boolean',
            'active' => 'boolean',
            'is_variant' => 'boolean',
            'price' => ! empty($input['is_variant']) ? 'nullable|numeric|max:0|min:0' : "required|$money",
            'promo_type' => 'in:fixed,percentage',
            'promo_price' => $percentage ? 'nullable|numeric|decimal:0,2|between:0.01,99.99' : "nullable|$money|lt:price",
            'channel_prices' => 'array',
            'channel_prices.*' => "nullable|$money",
            'option_groups' => 'array|list',
            'option_groups.*' => 'array',
            'option_groups.*.name' => 'required|string|max:150',
            'option_groups.*.min' => 'required|integer|between:0,65535',
            'option_groups.*.max' => 'required|integer|between:1,65535|gte:option_groups.*.min',
            'option_groups.*.options' => 'required|array|list|min:1',
            'option_groups.*.options.*' => 'array',
            'option_groups.*.options.*.name' => "required|string|max:$nameLimit",
            'option_groups.*.options.*.description' => 'nullable|string|max:2000',
            'option_groups.*.options.*.active' => 'boolean',
            'option_groups.*.options.*.price' => 'required|numeric|decimal:0,2|between:0,999999.99',
        ], [
            'price.*' => 'Confira o preço base. Use zero apenas para variações.',
            'name.max' => "O nome do produto deve ter até {$nameLimit} caracteres.",
            'name.required' => 'Informe o nome do produto.',
            'option_groups.*.options.*.name.max' => "O nome da opção deve ter até {$nameLimit} caracteres.",
            'prep_time_minutes.*' => 'Informe de 1 a 1440 minutos de preparo.',
            'option_groups.*.name.*' => 'Informe o nome do grupo.',
            'option_groups.*.options.*.name.*' => 'Informe o nome das opções.',
            'option_groups.*.options.*.price.*' => 'Confira os preços das opções.',
            'promo_price.*' => $percentage ? 'Use um desconto maior que zero e menor que 100%.' : 'O preço promocional deve ser positivo e menor que o preço base.',
            'channel_prices.*.*' => 'Confira o preço por canal.',
            'option_groups.*.max.gte' => 'O máximo de escolhas deve ser igual ou superior ao mínimo.',
            'option_groups.*.options.required' => 'Inclua ao menos uma opção por grupo.',
        ]);
        if ($validator->fails()) {
            $fail($validator->errors()->first());
        }

        $row = MenuImportReview::product($validator->validated());
        if ($row['name'] === '') {
            $fail('Informe o nome do produto.');
        }
        $row['category'] = MenuImportReview::clean($input['category'] ?? '', 80);
        $row['flags'] = [];
        foreach (ProductBulkUpdateService::CHANNEL_COLUMNS as $column) {
            $channel = substr($column, strlen('available_in_'));
            $row['flags'][$column] = isset($availability[$channel]) &&
                filter_var($input['availability'][$channel] ?? in_array($channel, ['delivery', 'pdv'], true), FILTER_VALIDATE_BOOLEAN);
        }
        $row['channel_prices'] = array_intersect_key($row['channel_prices'], $channels);
        if ($row['is_variant']) {
            $row['price'] = 0;
            $first = $row['option_groups'][0] ?? null;
            if (! $first || (int) $first['min'] !== 1 || (int) $first['max'] !== 1 ||
                collect($first['options'])->contains(fn ($item) => $item['price'] <= 0) ||
                array_filter($row['channel_prices']) || $row['promo_price'] !== null) {
                $fail('Variações exigem uma escolha obrigatória no primeiro grupo e preços positivos nas opções. Remova promoções e preços por canal.');
            }
        }
        foreach ($row['option_groups'] as $group) {
            if ($group['name'] === '' || collect($group['options'])->contains('name', '')) {
                $fail('Preencha os nomes dos grupos e opções.');
            }
            if ($group['min'] > 0 && ! collect($group['options'])->contains('active', true)) {
                $fail('Ative ao menos uma opção em cada grupo obrigatório.');
            }
        }

        return $row;
    }
}

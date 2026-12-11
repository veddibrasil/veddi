<?php

namespace App\Services\ExternalApi;

use App\Models\Product;
use App\Models\ProductOptionGroup;
use Illuminate\Support\Collection;

/**
 * Converte os itens da API (`[{product_id, quantity, notes, options: [{group_id, option_id, quantity}]}]`)
 * para o carrinho que OrderService::createOrder entende. Nenhum preço vem do sistema externo.
 *
 * CartOptionPricing não recusa opção desativada: a recusa fica aqui. Grupo fixo (itens do combo)
 * não é escolha do cliente: entra sempre com as quantidades padrão, como no chat e no totem.
 */
class ApiCartMapper
{
    public function __construct(private ApiCatalog $catalog) {}

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{cart: array<string, array<string, mixed>>, products: Collection<int, Product>, errors: array<int, array<string, mixed>>}
     */
    public function map(array $items): array
    {
        $ids = collect($items)->pluck('product_id')->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $products = $this->catalog->baseQuery()
            ->whereIn('products.id', $ids)
            ->with(['category', 'optionGroups.options'])
            ->get()
            ->filter(fn (Product $product) => (bool) $product->category?->active)
            ->keyBy('id');

        $cart = [];
        $errors = [];

        foreach (array_values($items) as $index => $item) {
            $product = $products->get((int) ($item['product_id'] ?? 0));

            if (! $product) {
                $errors[] = $this->error('product_not_found', 'Produto não encontrado ou indisponível para pedido.', $index, $item);

                continue;
            }

            $options = $this->options($product, (array) ($item['options'] ?? []), $index, $errors);

            if ($options === null) {
                continue;
            }

            $cart["{$product->id}_{$index}"] = array_filter([
                'product_id' => $product->id,
                'name' => $product->name,
                'qty' => (int) ($item['quantity'] ?? 0),
                'notes' => filled($item['notes'] ?? null) ? mb_substr(trim((string) $item['notes']), 0, 500) : null,
                'options' => $options,
            ], fn ($value) => $value !== null && $value !== []);
        }

        return ['cart' => $cart, 'products' => $products, 'errors' => $errors];
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array<int, array<string, mixed>>  $errors
     * @return array<int, array<string, mixed>>|null null quando o item tem opção inválida
     */
    private function options(Product $product, array $raw, int $index, array &$errors): ?array
    {
        $groups = $product->optionGroups->keyBy('id');
        $selected = [];

        foreach ($raw as $selection) {
            $groupId = (int) ($selection['group_id'] ?? 0);
            $optionId = (int) ($selection['option_id'] ?? 0);
            $qty = (int) ($selection['quantity'] ?? 1);
            /** @var ProductOptionGroup|null $group */
            $group = $groups->get($groupId);
            $option = $group?->options->firstWhere('id', $optionId);

            if (! $group || ! $option) {
                $errors[] = $this->error('invalid_options', "Opção #{$optionId} não pertence ao grupo #{$groupId} de \"{$product->name}\".", $index);

                return null;
            }
            if ($group->fixed) {
                continue;
            }
            if (! $option->active) {
                $errors[] = $this->error('option_unavailable', "A opção \"{$option->name}\" de \"{$product->name}\" está indisponível.", $index);

                return null;
            }
            if ($qty < 1) {
                continue;
            }

            $selected[$groupId] ??= ['id' => $groupId, 'group_name' => $group->name, 'selections' => []];
            $current = (int) ($selected[$groupId]['selections'][$optionId]['qty'] ?? 0);
            $selected[$groupId]['selections'][$optionId] = ['id' => $optionId, 'name' => $option->name, 'qty' => $current + $qty];
        }

        foreach ($product->optionGroups as $group) {
            if (! $group->fixed) {
                continue;
            }

            $defaults = $group->options->filter(fn ($option) => $option->active && (int) $option->default_qty > 0);
            if ($defaults->isEmpty()) {
                continue;
            }

            $selected[$group->id] = [
                'id' => $group->id,
                'group_name' => $group->name,
                'selections' => $defaults->mapWithKeys(fn ($option) => [$option->id => ['id' => $option->id, 'name' => $option->name, 'qty' => (int) $option->default_qty]])->all(),
            ];
        }

        // Mesma ordem dos grupos no produto: o primeiro grupo de produto com variação é o de preço.
        return $product->optionGroups->pluck('id')
            ->filter(fn ($id) => isset($selected[$id]))
            ->mapWithKeys(fn ($id) => [$id => $selected[$id]])
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $item
     * @return array<string, mixed>
     */
    private function error(string $code, string $message, int $index, ?array $item = null): array
    {
        return array_filter([
            'code' => $code,
            'message' => $message,
            'item_index' => $index,
            'product_id' => isset($item['product_id']) ? (int) $item['product_id'] : null,
        ], fn ($value) => $value !== null);
    }
}

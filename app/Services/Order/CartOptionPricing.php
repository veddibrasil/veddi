<?php

namespace App\Services\Order;

use App\Exceptions\OrderPlacementException;
use App\Models\Product;
use App\Models\ProductOption;
use Illuminate\Support\Collection;

class CartOptionPricing
{
    /**
     * Resolve option extra price using DB values only.
     * Also returns a normalized options payload with server-side additional_price.
     *
     * Expected $item['options'] shape (tolerant):
     * - array<groupId => ['selections' => array<optionId => ['qty'=>int, 'additional_price'=>mixed]]]>
     * - or array<array{id:int, selections:...}> (some UIs)
     *
     * @param  array<string, mixed>  $item
     * @return array{extra: float, options: array<int, array<string, mixed>>}
     */
    public function resolve(Product $product, array $item): array
    {
        $rawGroups = $item['options'] ?? [];
        if (! is_array($rawGroups) || $rawGroups === []) {
            return ['extra' => 0.0, 'options' => []];
        }

        // Ensure we have the option groups for product (ordering matters for variant pricing).
        if (! $product->relationLoaded('optionGroups')) {
            $product->load('optionGroups');
        }

        /** @var Collection<int, ProductOptionGroup> $productGroups */
        $productGroups = $product->optionGroups->values();
        $productGroupById = $productGroups->keyBy('id');
        $groupIndexById = $productGroups->mapWithKeys(fn ($g, $i) => [$g->id => $i]);

        [$groupIds, $optionIds] = $this->extractIds($rawGroups);

        // Options scoped to valid group IDs prevents cross-company option injection.
        $options = ProductOption::query()
            ->whereIn('id', $optionIds)
            ->whereIn('product_option_group_id', $groupIds)
            ->get()
            ->keyBy('id');

        $extra = 0.0;
        $normalized = [];

        foreach ($this->iterateGroups($rawGroups) as $groupId => $groupData) {
            $groupId = (int) $groupId;
            if (! $productGroupById->has($groupId)) {
                throw new OrderPlacementException("Grupo de opção inválido para o produto #{$product->id}.");
            }

            $group = $productGroupById[$groupId];
            $groupIndex = (int) ($groupIndexById[$groupId] ?? 0);
            $isVariantPriceGroup = (bool) $product->is_variant && $groupIndex === 0;

            $groupNormalized = $groupData;
            $groupNormalized['id'] = $groupId;
            // Cozinha, cupom e acompanhamento leem os nomes daqui; o totem só manda ids e quantidades.
            $groupNormalized['group_name'] ??= $group->name;

            $selections = $groupData['selections'] ?? [];
            if (! is_array($selections)) {
                $selections = [];
            }

            $normSelections = [];

            foreach ($selections as $optionId => $sel) {
                $optionId = (int) (is_int($optionId) || ctype_digit((string) $optionId) ? $optionId : ($sel['id'] ?? 0));
                if ($optionId <= 0 || ! $options->has($optionId)) {
                    throw new OrderPlacementException("Opção inválida no carrinho para o produto #{$product->id}.");
                }

                $opt = $options[$optionId];
                if ((int) $opt->product_option_group_id !== $groupId) {
                    throw new OrderPlacementException("Opção #{$optionId} não pertence ao grupo #{$groupId}.");
                }

                $qty = (int) ($sel['qty'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                if (! $group->fixed && $opt->max_qty !== null && $qty > $opt->max_qty) {
                    throw new OrderPlacementException("Quantidade da opção #{$optionId} excede o máximo permitido ({$opt->max_qty}).");
                }

                $additional = ($isVariantPriceGroup || ! $group->fixed)
                    ? (float) $opt->additional_price
                    : 0.0;

                $extra += $qty * $additional;

                $selNorm = $sel;
                $selNorm['id'] = $optionId;
                $selNorm['name'] ??= $opt->name;
                $selNorm['qty'] = $qty;
                $selNorm['additional_price'] = $additional;
                $normSelections[$optionId] = $selNorm;
            }

            if (! $group->fixed) {
                $groupQty = array_sum(array_column($normSelections, 'qty'));
                if ($groupQty > $group->total_qty) {
                    throw new OrderPlacementException("Quantidade selecionada no grupo \"{$group->name}\" excede o máximo ({$group->total_qty}).");
                }
                // "Não quero" (allow_skip) permite zerar o grupo mesmo com mínimo > 0 — o chat já aceita isso.
                if ($groupQty < $group->min_qty && ! ($group->allow_skip && $groupQty === 0)) {
                    throw new OrderPlacementException("Quantidade selecionada no grupo \"{$group->name}\" é menor que o mínimo ({$group->min_qty}).");
                }
            }

            $groupNormalized['selections'] = $normSelections;
            $normalized[$groupId] = $groupNormalized;
        }

        return ['extra' => round($extra, 2), 'options' => $normalized];
    }

    /**
     * `resolve()` só valida os grupos que vieram no payload; um item enviado sem `options` pulava
     * o mínimo de todos os grupos. Aqui o servidor confere os grupos do produto, um a um.
     *
     * @param  array<int, array<string, mixed>>  $normalizedOptions  o campo `options` devolvido por resolve()
     */
    public function assertRequiredGroupsSelected(Product $product, array $normalizedOptions): void
    {
        if (! $product->relationLoaded('optionGroups')) {
            $product->load('optionGroups');
        }

        foreach ($product->optionGroups as $group) {
            if ($group->fixed || (int) $group->min_qty <= 0) {
                continue;
            }

            $selected = (int) array_sum(array_column($normalizedOptions[$group->id]['selections'] ?? [], 'qty'));

            if ($selected === 0 && $group->allow_skip) {
                continue;
            }

            if ($selected < (int) $group->min_qty) {
                throw new OrderPlacementException("Escolha ao menos {$group->min_qty} opção(ões) em \"{$group->name}\" para \"{$product->name}\".");
            }
        }
    }

    /**
     * Menor preço que uma unidade do produto pode sair, com a mesma régua de resolve(): grupo obrigatório
     * soma o mínimo de escolhas pelas opções mais baratas (2 sabores de R$ 29,95 = R$ 59,90, não R$ 29,95).
     * Usa as opções ativas já carregadas no cardápio.
     */
    public function minimumUnitPrice(Product $product): float
    {
        $total = (float) $product->effective_price;

        foreach ($product->optionGroups->values() as $index => $group) {
            $isVariantPriceGroup = (bool) $product->is_variant && $index === 0;
            $options = $group->activeOptions;

            if ($group->fixed) {
                if ($isVariantPriceGroup) {
                    $total += (float) $options->sum(fn ($o) => (float) $o->additional_price * (int) $o->default_qty);
                }

                continue;
            }

            $remaining = $group->allow_skip ? 0 : (int) $group->min_qty;

            foreach ($options->sortBy(fn ($o) => (float) $o->additional_price) as $option) {
                if ($remaining <= 0) {
                    break;
                }

                $take = $option->max_qty !== null ? min($remaining, (int) $option->max_qty) : $remaining;
                $total += $take * (float) $option->additional_price;
                $remaining -= $take;
            }
        }

        return round($total, 2);
    }

    /**
     * @param  array<mixed>  $rawGroups
     * @return array{0: array<int>, 1: array<int>}
     */
    private function extractIds(array $rawGroups): array
    {
        $groupIds = [];
        $optionIds = [];

        foreach ($this->iterateGroups($rawGroups) as $groupId => $groupData) {
            $gid = (int) $groupId;
            if ($gid > 0) {
                $groupIds[] = $gid;
            } elseif (isset($groupData['id'])) {
                $groupIds[] = (int) $groupData['id'];
            }

            $selections = $groupData['selections'] ?? [];
            if (! is_array($selections)) {
                continue;
            }

            foreach ($selections as $optionId => $sel) {
                $oid = (int) (is_int($optionId) || ctype_digit((string) $optionId) ? $optionId : ($sel['id'] ?? 0));
                if ($oid > 0) {
                    $optionIds[] = $oid;
                }
            }
        }

        return [array_values(array_unique($groupIds)), array_values(array_unique($optionIds))];
    }

    /**
     * Normalizes group iteration for both keyed and list-based payloads.
     *
     * @param  array<mixed>  $rawGroups
     * @return iterable<int, array<string, mixed>>
     */
    private function iterateGroups(array $rawGroups): iterable
    {
        foreach ($rawGroups as $key => $groupData) {
            if (is_array($groupData) && isset($groupData['id']) && ! is_int($key) && ! ctype_digit((string) $key)) {
                // Uncommon, but keep it.
                yield (int) $groupData['id'] => $groupData;

                continue;
            }

            if (is_array($groupData) && isset($groupData['id']) && is_int($key)) {
                // List-based: [{id, selections}]
                yield (int) $groupData['id'] => $groupData;

                continue;
            }

            if (is_array($groupData)) {
                // Keyed: [groupId => {selections}]
                yield (int) $key => $groupData;
            }
        }
    }
}

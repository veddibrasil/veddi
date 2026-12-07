<?php

namespace App\Services\Supply;

use App\Enums\SupplyContext;
use App\Jobs\PauseProductsBySupplyJob;
use App\Models\BranchStockItem;
use App\Models\MarketplaceItemLink;
use App\Models\Order;
use App\Models\OrderSupplyLine;
use App\Models\OrderSupplyRule;
use App\Models\RecipeLine;
use App\Models\StockItemMovement;
use App\Support\OrderSupplyContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SupplyStockService
{
    /**
     * Sincroniza o consumo de insumos do pedido.
     *
     * Idempotente: rodar duas vezes não muda nada. Compara o que o pedido
     * deveria ter consumido com o que já foi lançado e grava só a diferença.
     */
    public function sync(Order $order): void
    {
        DB::transaction(function () use ($order) {
            // Trava o pedido para evitar sync duplo concorrente.
            $order = Order::withoutGlobalScopes()
                ->lockForUpdate()
                ->find($order->id);

            if (! $order) {
                return;
            }

            $company = $order->company ?? \App\Models\Company::withoutGlobalScopes()->find($order->company_id);

            // Sai se o módulo está desligado na empresa ou pedido anterior à ativação.
            if (! $company?->stock_module_enabled) {
                return;
            }

            if ($company->stock_module_enabled_at && $order->created_at < $company->stock_module_enabled_at) {
                return;
            }

            $order->loadMissing(['items.product', 'branch']);

            // Atualiza a foto (order_supply_lines).
            $this->refreshSupplyLines($order);

            // Calcula o desejado por item de estoque.
            $desired = $this->calcDesired($order);

            // Calcula o lançado por item de estoque.
            $launched = $this->calcLaunched($order);

            // Grava a diferença.
            $this->applyDiff($order, $desired, $launched);
        });
    }

    private function refreshSupplyLines(Order $order): void
    {
        $context = OrderSupplyContext::for($order);
        $items = $order->items;

        // Linhas de ficha técnica por item de pedido.
        // Carrega vínculos de itens avulsos de marketplace para esta empresa.
        $marketplaceLinks = $order->isMarketplaceOrder()
            ? MarketplaceItemLink::withoutGlobalScopes()
                ->where('company_id', $order->company_id)
                ->where('channel', $order->channel)
                ->get()
                ->keyBy(fn ($l) => strtolower(trim($l->external_name)))
            : collect();

        foreach ($items as $item) {
            if ($item->product_id === null) {
                // Avulso de marketplace: tenta vincular via MarketplaceItemLink.
                $link = $marketplaceLinks->get(strtolower(trim((string) $item->product_name)));

                if (! $link) {
                    continue; // sem vínculo: não baixa (igual ao MVP)
                }

                // Cria/atualiza linha de supply para o item avulso.
                OrderSupplyLine::withoutGlobalScopes()
                    ->updateOrCreate(
                        [
                            'order_id' => $order->id,
                            'order_item_id' => $item->id,
                            'stock_item_id' => $link->stock_item_id,
                        ],
                        [
                            'company_id' => $order->company_id,
                            'quantity_per_unit' => $link->quantity_per_unit,
                            'units' => $item->quantity,
                            'supply_signature' => null, // avulso não tem assinatura de ficha
                        ]
                    );

                continue;
            }

            $signature = $this->buildSignature($item);

            $existingLines = OrderSupplyLine::withoutGlobalScopes()
                ->where('order_id', $order->id)
                ->where('order_item_id', $item->id)
                ->get();

            if ($existingLines->isNotEmpty() && $existingLines->first()->supply_signature === $signature) {
                // Mesmo produto/opções: só atualiza a quantidade.
                OrderSupplyLine::withoutGlobalScopes()
                    ->where('order_id', $order->id)
                    ->where('order_item_id', $item->id)
                    ->update(['units' => $item->quantity]);

                continue;
            }

            // Remove linhas antigas deste item.
            OrderSupplyLine::withoutGlobalScopes()
                ->where('order_id', $order->id)
                ->where('order_item_id', $item->id)
                ->delete();

            // Monta novas linhas a partir da ficha atual.
            $recipeLines = $this->getRecipeLines($item, $context, $order->company_id);

            foreach ($recipeLines as [$stockItemId, $qtyPerUnit]) {
                OrderSupplyLine::withoutGlobalScopes()->create([
                    'company_id' => $order->company_id,
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'stock_item_id' => $stockItemId,
                    'quantity_per_unit' => $qtyPerUnit,
                    'units' => $item->quantity,
                    'supply_signature' => $signature,
                ]);
            }
        }

        // Remove linhas de itens que sumiram do pedido.
        $currentItemIds = $items->pluck('id')->filter()->all();

        OrderSupplyLine::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereNotNull('order_item_id')
            ->whereNotIn('order_item_id', $currentItemIds ?: [0])
            ->delete();

        // Regras por pedido: aplica uma vez.
        if (! $order->supply_rules_applied_at) {
            $this->applySupplyRules($order, $context);
            $order->timestamps = false;
            $order->updateQuietly(['supply_rules_applied_at' => now()]);
        }
    }

    private function applySupplyRules(Order $order, SupplyContext $context): void
    {
        $rules = OrderSupplyRule::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where(function ($q) use ($order) {
                $q->whereNull('branch_id')
                    ->orWhere('branch_id', $order->branch_id);
            })
            ->get();

        foreach ($rules as $rule) {
            $ruleContext = SupplyContext::tryFrom($rule->context) ?? SupplyContext::Always;
            if (! $context->matches($ruleContext)) {
                continue;
            }

            OrderSupplyLine::withoutGlobalScopes()->create([
                'company_id' => $order->company_id,
                'order_id' => $order->id,
                'order_item_id' => null, // regra por pedido
                'stock_item_id' => $rule->stock_item_id,
                'quantity_per_unit' => $rule->quantity,
                'units' => 1,
                'supply_signature' => null,
            ]);
        }
    }

    private function calcDesired(Order $order): Collection
    {
        // Pedido cancelado ou estornado sem manter consumo → desejado zero.
        $keepStock = $this->shouldKeepStock($order);

        if (! $keepStock && in_array($order->status, ['cancelled', 'refunded'], true)) {
            return collect();
        }

        return OrderSupplyLine::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->selectRaw('stock_item_id, SUM(quantity_per_unit * units) as total')
            ->groupBy('stock_item_id')
            ->get()
            ->pluck('total', 'stock_item_id')
            ->map(fn ($v) => (float) $v);
    }

    private function calcLaunched(Order $order): Collection
    {
        // Negativo do que foi lançado em sale (já descontado), positivo em sale_restore.
        return StockItemMovement::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereIn('type', [StockItemMovement::TYPE_SALE, StockItemMovement::TYPE_SALE_RESTORE])
            ->selectRaw('stock_item_id, -SUM(quantity) as launched')
            ->groupBy('stock_item_id')
            ->get()
            ->pluck('launched', 'stock_item_id')
            ->map(fn ($v) => (float) $v);
    }

    private function applyDiff(Order $order, Collection $desired, Collection $launched): void
    {
        $stockItemIds = $desired->keys()->merge($launched->keys())->unique()->sort()->values();

        foreach ($stockItemIds as $stockItemId) {
            $want = (float) ($desired[$stockItemId] ?? 0);
            $have = (float) ($launched[$stockItemId] ?? 0);
            $diff = round($want - $have, 3);

            if (abs($diff) < 0.001) {
                continue;
            }

            $pivot = BranchStockItem::withoutGlobalScopes()
                ->where('branch_id', $order->branch_id)
                ->where('stock_item_id', $stockItemId)
                ->first();

            if ($diff < 0) {
                // Devolução (sale_restore): insumo volta ao saldo.
                $this->applyMovement($order, $stockItemId, $pivot, abs($diff), StockItemMovement::TYPE_SALE_RESTORE);
            } else {
                // Consumo (sale): insumo sai do saldo.
                $this->applyMovement($order, $stockItemId, $pivot, -$diff, StockItemMovement::TYPE_SALE);
            }
        }

        // Pós-sync: verifica pause_products_when_empty e aplica/remove supply_blocked_at.
        PauseProductsBySupplyJob::dispatch($order->branch_id, $order->company_id)->afterCommit();
    }

    private function applyMovement(Order $order, int $stockItemId, ?BranchStockItem $pivot, float $quantity, string $type): void
    {
        $avgCost = $pivot?->avg_cost;

        // Incremento atômico para venda (sem lockForUpdate para não travar a linha disputada).
        // Entrada, contagem e ajuste usam lockForUpdate com quantity_after.
        if ($pivot) {
            BranchStockItem::withoutGlobalScopes()
                ->where('id', $pivot->id)
                ->update(['quantity' => DB::raw("quantity + ({$quantity})")]);
        } else {
            // Pivot ausente: cria com saldo inicial.
            $pivot = BranchStockItem::withoutGlobalScopes()->create([
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'stock_item_id' => $stockItemId,
                'quantity' => $quantity,
                'avg_cost' => null,
            ]);
        }

        StockItemMovement::withoutGlobalScopes()->create([
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'stock_item_id' => $stockItemId,
            'type' => $type,
            'quantity' => $quantity,
            'quantity_after' => null, // nulo em venda (§3.2)
            'unit_cost' => $avgCost,
            'order_id' => $order->id,
            'user_id' => null,
        ]);

        Log::channel('stock')->debug('Supply movement', [
            'order_id' => $order->id,
            'stock_item_id' => $stockItemId,
            'type' => $type,
            'quantity' => $quantity,
        ]);
    }

    // --- helpers ---

    /** Retorna as linhas de receita aplicáveis ao item no contexto, agrupadas por stock_item_id. */
    private function getRecipeLines(mixed $item, SupplyContext $context, int $companyId): array
    {
        $lines = [];

        // Ficha do produto.
        if ($item->product_id) {
            $productLines = RecipeLine::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('product_id', $item->product_id)
                ->whereNull('product_option_id')
                ->get();

            foreach ($productLines as $line) {
                $lineCtx = SupplyContext::tryFrom($line->context) ?? SupplyContext::Always;
                if ($context->matches($lineCtx)) {
                    $lines[$line->stock_item_id] = ($lines[$line->stock_item_id] ?? 0) + (float) $line->quantity;
                }
            }
        }

        // Ficha dos adicionais selecionados.
        // As opções ficam no JSON order_items.options; extrai os IDs de todas as seleções.
        $optionIds = $this->extractOptionIds($item->options ?? []);

        if (! empty($optionIds)) {
            $optionLines = RecipeLine::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereIn('product_option_id', $optionIds)
                ->get();

            foreach ($optionLines as $line) {
                $lineCtx = SupplyContext::tryFrom($line->context) ?? SupplyContext::Always;
                if (! $context->matches($lineCtx)) {
                    continue;
                }

                // Linha (produto + opção) substitui a linha geral da opção.
                if ($line->product_id && $line->product_id === $item->product_id) {
                    // Linha específica para este produto: substitui a geral.
                    $lines[$line->stock_item_id] = (float) $line->quantity;
                } elseif ($line->product_id === null) {
                    // Linha geral da opção: só aplica se não houver linha específica.
                    if (! isset($lines[$line->stock_item_id])) {
                        $lines[$line->stock_item_id] = (float) $line->quantity;
                    }
                }
            }
        }

        return array_map(null, array_keys($lines), array_values($lines));
    }

    private function buildSignature(mixed $item): string
    {
        $optionIds = $this->extractOptionIds($item->options ?? []);
        sort($optionIds);

        return md5($item->product_id.'|'.implode(',', $optionIds));
    }

    /**
     * Extrai IDs de opções do JSON order_items.options.
     * O formato é: array de grupos, cada grupo tem 'selections' (array de ['id' => x, ...]).
     */
    private function extractOptionIds(array $options): array
    {
        $ids = [];
        foreach ($options as $group) {
            if (! is_array($group)) {
                continue;
            }
            $selections = $group['selections'] ?? ($group['options'] ?? []);
            foreach ($selections as $sel) {
                if (is_array($sel) && isset($sel['id'])) {
                    $ids[] = (int) $sel['id'];
                } elseif (is_int($sel) || (is_string($sel) && ctype_digit($sel))) {
                    $ids[] = (int) $sel;
                }
            }
        }

        return $ids;
    }

    /**
     * Decide se o consumo deve ser mantido no cancelamento (§6.6).
     * Retorna true quando supply_kept_on_cancel = true (decisão já tomada pela UI).
     */
    private function shouldKeepStock(Order $order): bool
    {
        return (bool) $order->supply_kept_on_cancel;
    }
}

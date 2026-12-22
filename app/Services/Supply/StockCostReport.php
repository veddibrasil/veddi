<?php

namespace App\Services\Supply;

use App\Models\Order;
use App\Models\StockItemMovement;
use App\Models\StockMovement;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StockCostReport
{
    public function build(int $companyId, int $branchId, CarbonInterface $from, CarbonInterface $until): array
    {
        $ledger = DB::table('stock_item_movements as movements')
            ->where('movements.company_id', $companyId)
            ->where('movements.branch_id', $branchId);

        $periodLedger = (clone $ledger)
            ->where('movements.created_at', '>=', $from)
            ->where('movements.created_at', '<', $until);

        $orders = DB::table('orders')
            ->where('orders.company_id', $companyId)
            ->where('orders.branch_id', $branchId)
            ->where('orders.created_at', '>=', $from)
            ->where('orders.created_at', '<', $until)
            ->whereIn('orders.status', Order::CONFIRMED_STATUSES)
            ->whereNull('orders.staff_user_id');

        $items = DB::table('stock_items')->where('company_id', $companyId)
            ->get(['id', 'name', 'unit'])->keyBy('id');

        $movements = $this->withOrders(clone $periodLedger);
        [$consumption, $losses] = $this->consumptionAndLosses($movements, $ledger, $items);
        $margins = $this->margins($orders, $ledger, $companyId, $branchId, $until);
        $comparison = $this->compareCosts($ledger, $items, $from, $until);
        $resale = $margins->where('resale_quantity', '>', 0);
        $resaleCost = $resale->isEmpty() || $resale->containsStrict('resale_cost', null)
            ? null
            : $resale->sum('resale_cost');

        return compact('consumption', 'losses', 'margins', 'comparison', 'resaleCost');
    }

    /**
     * Só a margem por produto (vendas confirmadas do período, sem consumo de funcionário), chaveada
     * por product_id: quantity, revenue, cost (nulo quando falta custo), margin, margin_percent.
     * Usada pela engenharia de cardápio (M-Card-1) sem montar o relatório inteiro.
     */
    public function productMargins(int $companyId, int $branchId, CarbonInterface $from, CarbonInterface $until): Collection
    {
        $ledger = DB::table('stock_item_movements as movements')
            ->where('movements.company_id', $companyId)
            ->where('movements.branch_id', $branchId);

        $orders = DB::table('orders')
            ->where('orders.company_id', $companyId)
            ->where('orders.branch_id', $branchId)
            ->where('orders.created_at', '>=', $from)
            ->where('orders.created_at', '<', $until)
            ->whereIn('orders.status', Order::CONFIRMED_STATUSES)
            ->whereNull('orders.staff_user_id');

        return $this->margins($orders, $ledger, $companyId, $branchId, $until);
    }

    private function withOrders(Builder $ledger): Builder
    {
        return $ledger->leftJoin('orders as sale_order', function (JoinClause $join) {
            $join->on('sale_order.id', '=', 'movements.order_id')
                ->on('sale_order.company_id', '=', 'movements.company_id')
                ->on('sale_order.branch_id', '=', 'movements.branch_id');
        });
    }

    private function consumptionAndLosses(Builder $movements, Builder $ledger, Collection $items): array
    {
        $consumption = collect();
        $losses = collect();

        $activity = (clone $movements)->whereIn('movements.type', [
            StockItemMovement::TYPE_SALE,
            StockItemMovement::TYPE_SALE_RESTORE,
            StockItemMovement::TYPE_LOSS,
            StockItemMovement::TYPE_LOSS_REVERSAL,
        ])->whereNull('sale_order.staff_user_id')
            ->select('movements.*', 'sale_order.status as order_status', 'sale_order.supply_kept_on_cancel');

        foreach ($activity->lazyById(1000, 'movements.id', 'id')->chunk(1000) as $chunk) {
            $reversedLossIds = $chunk->where('type', StockItemMovement::TYPE_LOSS_REVERSAL)
                ->map(fn ($movement) => $this->originalLossId($movement->reason))->filter()->all();
            $originalReasons = (clone $ledger)->where('movements.type', StockItemMovement::TYPE_LOSS)
                ->whereIn('movements.id', $reversedLossIds)->pluck('movements.reason', 'movements.id');

            foreach ($chunk as $movement) {
                $item = $items->get($movement->stock_item_id);

                if (! $item) {
                    continue;
                }

                $isLoss = in_array($movement->type, [StockItemMovement::TYPE_LOSS, StockItemMovement::TYPE_LOSS_REVERSAL], true);
                $keptOnCancellation = $movement->supply_kept_on_cancel
                    && in_array($movement->order_status, ['cancelled', 'refunded'], true);

                $reason = match (true) {
                    $keptOnCancellation => 'Cancelamento com consumo mantido',
                    $movement->type === StockItemMovement::TYPE_LOSS_REVERSAL => $originalReasons->get($this->originalLossId($movement->reason)) ?: 'Sem motivo',
                    $isLoss => $movement->reason ?: 'Sem motivo',
                    default => null,
                };

                $rows = $reason === null ? $consumption : $losses;
                $key = $item->id.'|'.$reason;
                $row = $rows->get($key, [
                    'name' => $item->name,
                    'unit' => $item->unit,
                    'reason' => $reason,
                    'quantity' => 0.0,
                    'cost' => 0.0,
                ]);
                $row['quantity'] -= (float) $movement->quantity;

                // Movimentos de perda mais antigos gravavam zero quando o custo médio era ausente.
                $knownCost = $movement->unit_cost !== null && (! $isLoss || (float) $movement->unit_cost > 0);
                $row['cost'] = $knownCost && $row['cost'] !== null
                    ? $row['cost'] - $movement->quantity * $movement->unit_cost
                    : null;

                $rows->put($key, $row);
            }
        }

        return [$consumption->sortBy('name'), $losses->sortBy(['reason', 'name'])];
    }

    private function originalLossId(?string $reason): ?int
    {
        return preg_match('/^Estorno da perda #(\d+)$/', $reason ?? '', $matches)
            ? (int) $matches[1]
            : null;
    }

    private function margins(Builder $orders, Builder $ledger, int $companyId, int $branchId, CarbonInterface $until): Collection
    {
        $saleCosts = (clone $ledger)
            ->whereIn('movements.order_id', (clone $orders)->select('orders.id'))
            ->whereIn('movements.type', [StockItemMovement::TYPE_SALE, StockItemMovement::TYPE_SALE_RESTORE])
            ->selectRaw('movements.order_id, movements.stock_item_id, -SUM(movements.quantity) as quantity')
            ->selectRaw('-SUM(movements.quantity * movements.unit_cost) as amount, COUNT(*) - COUNT(movements.unit_cost) as missing_costs')
            ->groupBy('movements.order_id', 'movements.stock_item_id');

        $recipeCosts = DB::table('order_supply_lines as lines')
            ->join('order_items as items', function (JoinClause $join) {
                $join->on('items.id', '=', 'lines.order_item_id')->on('items.order_id', '=', 'lines.order_id');
            })
            ->leftJoinSub($saleCosts, 'costs', function (JoinClause $join) {
                $join->on('costs.order_id', '=', 'lines.order_id')->on('costs.stock_item_id', '=', 'lines.stock_item_id');
            })
            ->where('lines.company_id', $companyId)
            ->whereIn('lines.order_id', (clone $orders)->select('orders.id'))
            ->whereNotNull('items.product_id')
            ->selectRaw('lines.order_id, items.product_id, COUNT(DISTINCT items.id) as item_count')
            ->selectRaw('SUM(1.0 * lines.quantity_per_unit * lines.units * costs.amount / NULLIF(costs.quantity, 0)) as amount')
            ->selectRaw('SUM(CASE WHEN costs.quantity > 0 AND costs.missing_costs = 0 THEN 0 ELSE 1 END) as missing_costs')
            ->groupBy('lines.order_id', 'items.product_id')
            ->get()->keyBy(fn ($row) => $row->order_id.'|'.$row->product_id);

        $resaleMovements = DB::table('stock_movements')
            ->where('company_id', $companyId)->where('branch_id', $branchId)
            ->whereIn('order_id', (clone $orders)->select('orders.id'))
            ->whereIn('type', [StockMovement::TYPE_ORDER_DEDUCTION, StockMovement::TYPE_ORDER_RESTORE])
            ->selectRaw('order_id, product_id, -SUM(quantity) as quantity')
            ->groupBy('order_id', 'product_id')->havingRaw('SUM(quantity) < 0')
            ->get();

        $resaleCosts = $this->resaleEntryCosts($companyId, $branchId, $until, $resaleMovements->pluck('product_id'));
        $resaleMovements = $resaleMovements->keyBy(fn ($row) => $row->order_id.'|'.$row->product_id);

        $sales = (clone $orders)->join('order_items as items', 'items.order_id', '=', 'orders.id')
            ->whereNotNull('items.product_id')
            ->selectRaw('orders.id as order_id, orders.created_at, items.product_id, MAX(items.product_name) as name')
            ->selectRaw('COUNT(*) as item_count, SUM(items.quantity) as quantity, SUM(items.subtotal) as revenue')
            ->groupBy('orders.id', 'orders.created_at', 'items.product_id')
            ->orderByDesc('orders.created_at')->orderByDesc('orders.id')->orderBy('items.product_id');

        $products = collect();

        foreach ($sales->cursor() as $sale) {
            $key = $sale->order_id.'|'.$sale->product_id;
            $recipe = $recipeCosts->get($key);
            $resale = $resaleMovements->get($key);
            $entry = $resaleCosts->get($sale->product_id)?->first(fn ($cost) => $cost->posted_at <= $sale->created_at);

            $cost = match (true) {
                $recipe && $recipe->item_count == $sale->item_count && (int) $recipe->missing_costs === 0 => (float) $recipe->amount,
                $recipe === null && $resale && $resale->quantity == $sale->quantity && $entry?->unit_cost !== null => $sale->quantity * $entry->unit_cost,
                default => null,
            };

            $row = $products->get($sale->product_id, [
                'name' => $sale->name,
                'quantity' => 0,
                'revenue' => 0.0,
                'cost' => 0.0,
                'resale_cost' => 0.0,
                'resale_quantity' => 0,
            ]);
            $row['quantity'] += (int) $sale->quantity;
            $row['revenue'] += (float) $sale->revenue;
            $row['cost'] = $row['cost'] === null || $cost === null ? null : $row['cost'] + $cost;

            if ($recipe === null && $resale) {
                $row['resale_quantity'] += (int) $sale->quantity;
                $row['resale_cost'] = $row['resale_cost'] === null || $cost === null ? null : $row['resale_cost'] + $cost;
            }

            $products->put($sale->product_id, $row);
        }

        return $products->map(function (array $row) {
            $row['margin'] = $row['cost'] === null ? null : $row['revenue'] - $row['cost'];
            $row['margin_percent'] = $row['margin'] !== null && $row['revenue'] > 0
                ? $row['margin'] / $row['revenue'] * 100
                : null;

            return $row;
        })->sortBy('name');
    }

    private function resaleEntryCosts(int $companyId, int $branchId, CarbonInterface $until, Collection $productIds): Collection
    {
        return DB::table('stock_entry_lines as lines')
            ->join('stock_entries as entries', 'entries.id', '=', 'lines.stock_entry_id')
            ->where('lines.company_id', $companyId)->where('entries.company_id', $companyId)
            ->where('entries.branch_id', $branchId)
            ->where('entries.status', 'posted')->whereNull('entries.deleted_at')
            ->where('entries.entry_date', '<', $until->toDateString())
            ->whereIn('lines.product_id', $productIds->unique())
            ->selectRaw('lines.product_id, entries.entry_date as posted_at')
            ->selectRaw('CASE WHEN COUNT(*) = COUNT(lines.unit_cost) THEN 1.0 * SUM(lines.quantity * lines.unit_cost) / NULLIF(SUM(lines.quantity * lines.purchase_unit_factor), 0) END as unit_cost')
            ->groupBy('lines.product_id', 'entries.entry_date', 'entries.id')
            ->orderByDesc('entries.entry_date')->orderByDesc('entries.id')
            ->get()->groupBy('product_id');
    }

    private function compareCosts(Builder $ledger, Collection $items, CarbonInterface $from, CarbonInterface $until): Collection
    {
        // O movimento de contagem guarda o saldo conciliado e o custo no momento do fechamento.
        $counts = (clone $ledger)
            ->join('stock_counts as counts', function (JoinClause $join) {
                $join->on('counts.id', '=', 'movements.stock_count_id')
                    ->on('counts.company_id', '=', 'movements.company_id')
                    ->on('counts.branch_id', '=', 'movements.branch_id');
            })
            ->where('movements.type', StockItemMovement::TYPE_COUNT)
            ->where('counts.status', 'closed')
            ->where('counts.closed_at', '>=', $from)->where('counts.closed_at', '<', $until)
            ->whereNotNull('movements.quantity_after')
            ->select('movements.id', 'movements.stock_item_id', 'movements.stock_count_id', 'movements.quantity_after', 'movements.unit_cost', 'movements.created_at', 'counts.closed_at')
            ->orderBy('movements.created_at')->orderBy('movements.id')
            ->get()->groupBy('stock_item_id');

        $pairs = $counts->map(fn ($rows) => $rows->unique('stock_count_id'))
            ->filter(fn ($rows, $itemId) => $rows->count() >= 2 && $items->has($itemId))
            ->map(fn ($rows) => [$rows->first(), $rows->last()]);

        $comparison = $pairs->map(function ($pair, $itemId) use ($items) {
            [$opening, $closing] = $pair;
            $openingValue = $this->countValue($opening);
            $closingValue = $this->countValue($closing);

            return [
                'name' => $items[$itemId]->name,
                'from' => $opening->closed_at,
                'to' => $closing->closed_at,
                'real' => $openingValue !== null && $closingValue !== null ? $openingValue - $closingValue : null,
                'theoretical' => 0.0,
            ];
        });

        if ($pairs->isEmpty()) {
            return $comparison;
        }

        $activity = $this->withOrders(clone $ledger)
            ->whereIn('movements.stock_item_id', $pairs->keys())
            ->whereBetween('movements.created_at', [
                $pairs->min(fn ($pair) => $pair[0]->created_at),
                $pairs->max(fn ($pair) => $pair[1]->created_at),
            ])
            ->where(function (Builder $query) {
                $query->whereIn('movements.type', [
                    StockItemMovement::TYPE_PURCHASE,
                    StockItemMovement::TYPE_PURCHASE_REVERSAL,
                    StockItemMovement::TYPE_TRANSFER_IN,
                    StockItemMovement::TYPE_TRANSFER_OUT,
                ])
                    ->orWhere(function (Builder $query) {
                        $query->whereIn('movements.type', [StockItemMovement::TYPE_SALE, StockItemMovement::TYPE_SALE_RESTORE])
                            ->whereIn('sale_order.status', Order::CONFIRMED_STATUSES)->whereNull('sale_order.staff_user_id');
                    });
            })
            ->select('movements.id', 'movements.stock_item_id', 'movements.quantity', 'movements.unit_cost', 'movements.type', 'movements.created_at');

        foreach ($activity->lazyById(1000, 'movements.id', 'id') as $movement) {
            [$opening, $closing] = $pairs[$movement->stock_item_id];
            $position = [$movement->created_at, $movement->id];

            if ($position <= [$opening->created_at, $opening->id] || $position >= [$closing->created_at, $closing->id]) {
                continue;
            }

            $row = $comparison[$movement->stock_item_id];
            $isNetInflow = in_array($movement->type, [
                StockItemMovement::TYPE_PURCHASE,
                StockItemMovement::TYPE_PURCHASE_REVERSAL,
                StockItemMovement::TYPE_TRANSFER_IN,
                StockItemMovement::TYPE_TRANSFER_OUT,
            ], true);
            $metric = $isNetInflow ? 'real' : 'theoretical';
            $row[$metric] = $row[$metric] !== null && $movement->unit_cost !== null
                ? $row[$metric] + $movement->quantity * $movement->unit_cost * ($isNetInflow ? 1 : -1)
                : null;
            $comparison[$movement->stock_item_id] = $row;
        }

        return $comparison->sortBy('name');
    }

    private function countValue(object $count): ?float
    {
        if ((float) $count->quantity_after === 0.0) {
            return 0.0;
        }

        // Contagens antigas gravavam zero quando o custo médio era ausente.
        return (float) $count->unit_cost > 0 ? $count->quantity_after * $count->unit_cost : null;
    }
}

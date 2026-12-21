<?php

namespace App\Services\Supply;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Order;
use App\Models\StockItemMovement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Previsão de consumo por dia da semana nas últimas 8 semanas (M-Est-3, onda 4).
 * Peso 2 para últimas 4 semanas, peso 1 para semanas 5–8; ignora dias sem operação na filial.
 */
class ConsumptionForecastService
{
    private const DAY_NAMES = [
        0 => 'domingos',
        1 => 'segundas',
        2 => 'terças',
        3 => 'quartas',
        4 => 'quintas',
        5 => 'sextas',
        6 => 'sábados',
    ];

    /**
     * @return Collection<int, array{
     *   stock_item_id: int,
     *   name: string,
     *   unit: string,
     *   purchase_unit_name: string,
     *   purchase_unit_factor: float,
     *   current_qty: float,
     *   min_qty: float,
     *   projected_consumption: float,
     *   suggested_buy_base: float,
     *   suggested_buy_purchase: float,
     *   explanation: string
     * }>
     */
    public function forecastForBranch(Branch $branch, int $horizonDays = 7, ?CarbonImmutable $today = null): Collection
    {
        $horizonDays = max(1, min(30, $horizonDays));
        $refDate = ($today ?? CarbonImmutable::now())->startOfDay();
        $since = $refDate->subWeeks(8);
        $recentCutoff = $refDate->subWeeks(4);

        // Dias em que a filial efetivamente operou (teve pedidos ou baixas de venda).
        $orderDates = Order::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('created_at', '>=', $since)
            ->where('created_at', '<', $refDate)
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->get(['created_at'])
            ->map(fn ($o) => Carbon::parse($o->created_at)->toDateString())
            ->unique()
            ->flip()
            ->all();

        $movements = StockItemMovement::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereIn('type', [StockItemMovement::TYPE_SALE, StockItemMovement::TYPE_SALE_RESTORE])
            ->where('created_at', '>=', $since)
            ->where('created_at', '<', $refDate)
            ->get(['stock_item_id', 'quantity', 'created_at']);

        // Consumo líquido por (stock_item_id, date). `sale` é negativo, `sale_restore` positivo.
        $dailyNetByItem = [];
        $activeDates = $orderDates;

        foreach ($movements as $m) {
            $dateStr = Carbon::parse($m->created_at)->toDateString();
            $activeDates[$dateStr] = true;
            $dailyNetByItem[$m->stock_item_id][$dateStr] = ($dailyNetByItem[$m->stock_item_id][$dateStr] ?? 0.0) - (float) $m->quantity;
        }

        // Dias operacionais por dia da semana com respectivos pesos (últimas 4 sem = 2, 5–8 = 1).
        $weightedDaysByDow = [];
        for ($d = 0; $d <= 6; $d++) {
            $weightedDaysByDow[$d] = [];
        }

        foreach (array_keys($activeDates) as $dateStr) {
            $dt = CarbonImmutable::parse($dateStr);
            $weight = $dt->greaterThanOrEqualTo($recentCutoff) ? 2.0 : 1.0;
            $weightedDaysByDow[$dt->dayOfWeek][$dateStr] = $weight;
        }

        $pivots = BranchStockItem::withoutGlobalScopes()
            ->with('stockItem')
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereHas('stockItem', fn ($q) => $q->where('active', true)->whereNull('deleted_at'))
            ->get();

        $results = collect();

        foreach ($pivots as $pivot) {
            $item = $pivot->stockItem;
            if (! $item) {
                continue;
            }

            $itemDaily = $dailyNetByItem[$item->id] ?? [];
            $dowAvg = [];
            for ($d = 0; $d <= 6; $d++) {
                $weightSum = 0.0;
                $weightedCons = 0.0;
                foreach ($weightedDaysByDow[$d] as $dateStr => $w) {
                    $cons = max(0.0, (float) ($itemDaily[$dateStr] ?? 0.0));
                    $weightedCons += $cons * $w;
                    $weightSum += $w;
                }
                $dowAvg[$d] = $weightSum > 0 ? $weightedCons / $weightSum : 0.0;
            }

            $projected = 0.0;
            $peakDow = 0;
            $peakVal = -1.0;
            for ($offset = 0; $offset < $horizonDays; $offset++) {
                $dow = $refDate->addDays($offset)->dayOfWeek;
                $projected += $dowAvg[$dow];
                if ($dowAvg[$dow] > $peakVal) {
                    $peakVal = $dowAvg[$dow];
                    $peakDow = $dow;
                }
            }

            $projected = round($projected, 3);
            $current = (float) $pivot->quantity;
            $minQty = (float) ($pivot->min_quantity ?? 0);
            $suggestedBase = round(max(0.0, $projected + $minQty - $current), 3);
            $factor = max(0.001, (float) ($item->purchase_unit_factor ?: 1.0));
            $suggestedPurchase = $suggestedBase > 0 ? round($suggestedBase / $factor, 2) : 0.0;

            $peakLabel = self::DAY_NAMES[$peakDow];
            $explanation = $projected > 0
                ? sprintf('Previsto %s %s em %dd (pico às %s: %s %s/dia).', number_format($projected, 2, ',', '.'), $item->unit, $horizonDays, $peakLabel, number_format($peakVal, 2, ',', '.'), $item->unit)
                : 'Sem consumo registrado nas últimas 8 semanas.';

            $results->push([
                'stock_item_id' => $item->id,
                'name' => $item->name,
                'unit' => $item->unit,
                'purchase_unit_name' => $item->purchase_unit_name ?: $item->unit,
                'purchase_unit_factor' => $factor,
                'current_qty' => $current,
                'min_qty' => $minQty,
                'projected_consumption' => $projected,
                'suggested_buy_base' => $suggestedBase,
                'suggested_buy_purchase' => $suggestedPurchase,
                'explanation' => $explanation,
            ]);
        }

        return $results->sortByDesc('suggested_buy_base')->values();
    }
}

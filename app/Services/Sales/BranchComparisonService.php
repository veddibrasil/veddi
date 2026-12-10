<?php

namespace App\Services\Sales;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Comparativo de vendas entre as filiais da empresa, para o dashboard de quem enxerga a rede
 * inteira. Faturamento e ticket usam a mesma regra do relatório de pedidos
 * (Order::CONFIRMED_STATUSES, sem consumo de funcionário). Cada período é comparado com o
 * anterior de mesmo tamanho até o mesmo horário (hoje x ontem até agora, 7 dias x 7 anteriores).
 */
class BranchComparisonService
{
    public const PERIODS = [
        'today' => ['days' => 1, 'label' => 'Hoje', 'previous' => 'ontem até agora'],
        '7d' => ['days' => 7, 'label' => '7 dias', 'previous' => '7 dias anteriores'],
        '30d' => ['days' => 30, 'label' => '30 dias', 'previous' => '30 dias anteriores'],
    ];

    /**
     * @return array{
     *     period: string,
     *     start: CarbonImmutable,
     *     end: CarbonImmutable,
     *     rows: list<array{branch_id: int, name: string, active: bool, revenue: float, orders: int, average_ticket: float, cancelled: int, share: float, previous_revenue: float, change: ?float}>,
     *     totals: array{revenue: float, orders: int, average_ticket: float, cancelled: int, previous_revenue: float, change: ?float}
     * }
     */
    public function compare(Company $company, string $period): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : '7d';

        return Cache::remember(
            "dashboard:branches:{$company->id}:{$period}",
            now()->addMinute(),
            fn () => $this->calculate($company, $period, CarbonImmutable::now()),
        );
    }

    /** Sem cache: usado pelo compare() e pelos testes com horário fixo. */
    public function calculate(Company $company, string $period, CarbonImmutable $now): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : '7d';
        $days = self::PERIODS[$period]['days'];
        $start = $now->startOfDay()->subDays($days - 1);
        $previousStart = $start->subDays($days);
        $previousEnd = $now->subDays($days);

        $format = 'Y-m-d H:i:s';
        $confirmed = Order::CONFIRMED_STATUSES;
        $in = implode(',', array_fill(0, count($confirmed), '?'));

        // Uma consulta para os dois períodos: o anterior termina antes do início do atual.
        $aggregates = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->excludingStaffConsumption()
            ->whereNotNull('branch_id')
            ->whereBetween('created_at', [$previousStart->format($format), $now->format($format)])
            ->selectRaw('branch_id')
            ->selectRaw("SUM(CASE WHEN created_at >= ? AND status IN ($in) THEN total ELSE 0 END) AS revenue", [$start->format($format), ...$confirmed])
            ->selectRaw("SUM(CASE WHEN created_at >= ? AND status IN ($in) THEN 1 ELSE 0 END) AS orders_count", [$start->format($format), ...$confirmed])
            ->selectRaw("SUM(CASE WHEN created_at >= ? AND status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count", [$start->format($format)])
            ->selectRaw("SUM(CASE WHEN created_at <= ? AND status IN ($in) THEN total ELSE 0 END) AS previous_revenue", [$previousEnd->format($format), ...$confirmed])
            ->groupBy('branch_id')
            ->get()
            ->keyBy('branch_id');

        // Filiais ativas aparecem mesmo sem venda; inativas só se venderam no intervalo.
        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where(fn ($q) => $q->where('active', true)->orWhereIn('id', $aggregates->keys()->all()))
            ->orderBy('name')
            ->get(['id', 'name', 'active']);

        $rows = $branches->map(function (Branch $branch) use ($aggregates) {
            $row = $aggregates->get($branch->id);
            $revenue = round((float) ($row->revenue ?? 0), 2);
            $orders = (int) ($row->orders_count ?? 0);
            $previous = round((float) ($row->previous_revenue ?? 0), 2);

            return [
                'branch_id' => $branch->id,
                'name' => $branch->name,
                'active' => (bool) $branch->active,
                'revenue' => $revenue,
                'orders' => $orders,
                'average_ticket' => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
                'cancelled' => (int) ($row->cancelled_count ?? 0),
                'share' => 0.0,
                'previous_revenue' => $previous,
                'change' => self::change($revenue, $previous),
            ];
        });

        $totalRevenue = round($rows->sum('revenue'), 2);
        $totalOrders = (int) $rows->sum('orders');
        $totalPrevious = round($rows->sum('previous_revenue'), 2);

        $rows = $rows
            ->map(fn (array $row) => [...$row, 'share' => $totalRevenue > 0 ? round($row['revenue'] / $totalRevenue * 100, 1) : 0.0])
            ->sortBy([['revenue', 'desc'], ['name', 'asc']])
            ->values()
            ->all();

        return [
            'period' => $period,
            'start' => $start,
            'end' => $now,
            'rows' => $rows,
            'totals' => [
                'revenue' => $totalRevenue,
                'orders' => $totalOrders,
                'average_ticket' => $totalOrders > 0 ? round($totalRevenue / $totalOrders, 2) : 0.0,
                'cancelled' => (int) collect($rows)->sum('cancelled'),
                'previous_revenue' => $totalPrevious,
                'change' => self::change($totalRevenue, $totalPrevious),
            ],
        ];
    }

    /** Variação percentual sobre o período anterior; sem base anterior não há percentual. */
    private static function change(float $current, float $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null;
    }
}

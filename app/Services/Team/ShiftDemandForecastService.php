<?php

namespace App\Services\Team;

use App\Models\Branch;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * Mapa de calor de demanda por dia da semana × hora nas últimas 8 semanas (N7, onda 4).
 */
class ShiftDemandForecastService
{
    /**
     * @return array{days: array<int, string>, hours: list<int>, matrix: array<int, array<int, float>>, max: float}
     */
    public function heatmapFor(Branch $branch, int $weeks = 8): array
    {
        $since = now()->subWeeks(max(1, $weeks))->startOfDay();

        $orders = Order::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('created_at', '>=', $since)
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->get(['created_at']);

        $counts = [];
        for ($d = 0; $d <= 6; $d++) {
            for ($h = 0; $h <= 23; $h++) {
                $counts[$d][$h] = 0;
            }
        }

        foreach ($orders as $order) {
            $dt = Carbon::parse($order->created_at);
            $counts[$dt->dayOfWeek][$dt->hour]++;
        }

        $matrix = [];
        $max = 0.0;
        for ($d = 0; $d <= 6; $d++) {
            for ($h = 0; $h <= 23; $h++) {
                $avg = round($counts[$d][$h] / max(1, $weeks), 1);
                $matrix[$d][$h] = $avg;
                if ($avg > $max) {
                    $max = $avg;
                }
            }
        }

        return [
            'days' => [
                0 => 'Dom',
                1 => 'Seg',
                2 => 'Ter',
                3 => 'Qua',
                4 => 'Qui',
                5 => 'Sex',
                6 => 'Sáb',
            ],
            'hours' => range(8, 23),
            'matrix' => $matrix,
            'max' => $max,
        ];
    }
}

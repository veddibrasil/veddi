<?php

namespace App\Services\Ai\Tools;

use App\Enums\OrderChannel;
use App\Models\Company;
use App\Models\Order;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonInterface as Carbon;

/** Vendas confirmadas, ticket médio e divisão por canal. */
class SalesSummaryTool extends ReportTool
{
    protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        $rows = $this->orders($company, $branch, $from, $until)
            ->whereIn('status', Order::CONFIRMED_STATUSES)
            ->get(['total', 'order_type', 'channel']);

        $sum = fn ($orders) => $orders->sum(fn ($order) => Money::toCents($order->total));
        $total = $sum($rows);
        $count = $rows->count();

        $data = [
            'Pedidos' => $count,
            'Vendas (centavos)' => $total,
            'Ticket médio (centavos)' => $count ? intdiv($total + intdiv($count, 2), $count) : 0,
        ];

        $byChannel = $rows->groupBy(fn ($order) => $order->order_type === 'pdv'
            ? 'PDV'
            : (OrderChannel::tryFrom((string) $order->channel)?->label() ?? 'Chat'));

        foreach ($byChannel as $label => $orders) {
            $data[$label.' (centavos)'] = $sum($orders);
        }

        return $data;
    }
}

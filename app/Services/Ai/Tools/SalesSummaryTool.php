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
        return $this->summary($company, $branch, $from, $until)['data'];
    }

    protected function summary(Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        $orders = $this->orders($company, $branch, $from, $until);
        $rows = (clone $orders)->whereIn('status', Order::CONFIRMED_STATUSES)
            ->selectRaw('order_type, channel, COUNT(*) as quantity, SUM(total) as amount')
            ->groupBy('order_type', 'channel')
            ->toBase()->get();

        $total = $rows->sum(fn ($row) => Money::toCents($row->amount));
        $count = (int) $rows->sum('quantity');
        $data = [
            'Pedidos' => $count,
            'Vendas (centavos)' => $total,
            'Ticket médio (centavos)' => $count ? intdiv($total + intdiv($count, 2), $count) : 0,
            'Pedidos cancelados' => $orders->where('status', 'cancelled')->count(),
        ];

        // Compara dias de calendário com o mesmo horário de corte, inclusive para hoje.
        $days = max(1, (int) ceil($from->diffInDays($until)));
        $previous = $this->orders($company, $branch, $from->copy()->subDays($days), $until->copy()->subDays($days))
            ->whereIn('status', Order::CONFIRMED_STATUSES)->sum('total');
        $period = $days === 1 ? 'no dia anterior' : "nos {$days} dias anteriores";
        $cutoff = $until->isStartOfDay() ? '' : ' até '.$until->format('H:i');
        $data["Vendas {$period}{$cutoff} (centavos)"] = Money::toCents($previous);

        foreach ($rows as $row) {
            $label = $row->order_type === 'pdv'
                ? 'PDV'
                : (OrderChannel::tryFrom((string) $row->channel)?->label() ?? 'Chat');
            $data[$label.' (centavos)'] = ($data[$label.' (centavos)'] ?? 0) + Money::toCents($row->amount);
            $data['Pedidos · '.$label] = ($data['Pedidos · '.$label] ?? 0) + (int) $row->quantity;
        }

        return ['data' => $data, 'previous' => Money::toCents($previous)];
    }
}

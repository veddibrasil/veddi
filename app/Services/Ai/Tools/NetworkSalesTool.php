<?php

namespace App\Services\Ai\Tools;

use App\Livewire\Admin\BranchComparison;
use App\Models\Company;
use App\Models\Order;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonInterface as Carbon;

final class NetworkSalesTool extends ReportTool
{
    protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        abort_unless(BranchComparison::canView($user, $company), 403);

        $branches = $company->branches()->get(['id', 'name', 'active'])->keyBy('id');
        $rows = Order::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereIn('branch_id', $branches->keys())->excludingStaffConsumption()
            ->whereIn('status', Order::CONFIRMED_STATUSES)
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->selectRaw('branch_id, COUNT(*) as quantity, SUM(total) as amount')
            ->groupBy('branch_id')->toBase()->get()->keyBy('branch_id');

        $total = $rows->sum(fn ($row) => Money::toCents($row->amount));
        $orders = (int) $rows->sum('quantity');
        $data = [
            'Faturamento da rede (centavos)' => $total,
            'Pedidos confirmados' => $orders,
            'Ticket médio (centavos)' => $orders ? (int) round($total / $orders) : 0,
        ];

        $rank = 0;
        foreach ($branches->sortByDesc(fn ($unit) => $rows->get($unit->id)?->amount ?? 0) as $unit) {
            $row = $rows->get($unit->id);
            if (! $unit->active && ! $row) {
                continue;
            }
            $amount = Money::toCents($row?->amount ?? 0);
            $share = $total ? round(100 * $amount / $total, 1) : 0;
            $data[++$rank.'. '.$unit->name] = Money::format($amount).' · '.($row?->quantity ?? 0).' pedido(s) · '.number_format($share, 1, ',', '.').'%';
        }

        return $data;
    }
}

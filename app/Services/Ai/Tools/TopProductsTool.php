<?php

namespace App\Services\Ai\Tools;

use App\Models\Company;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Sales\MenuEngineeringService;
use Carbon\CarbonInterface as Carbon;

/** Mais vendidos com margem e produtos que pararam de vender frente ao período anterior. */
class TopProductsTool extends ReportTool
{
    protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        abort_unless($user->hasPermission('orders.report', $company), 403);

        $rows = collect(app(MenuEngineeringService::class)->analyze($company->id, $branch, $from, $until)['items']);

        $data = [];
        foreach ($rows->sortByDesc('quantity')->take(10) as $row) {
            $data[$row['name'].' · unidades'] = $row['quantity'];
            $data[$row['name'].' · margem (centavos)'] = $row['margin_cents'];
        }

        [$beforeFrom, $beforeUntil] = $this->previous($from, $until);
        $before = $this->orders($company, $branch, $beforeFrom, $beforeUntil)->whereIn('status', Order::CONFIRMED_STATUSES);
        $now = $this->orders($company, $branch, $from, $until)->whereIn('status', Order::CONFIRMED_STATUSES);

        $stopped = Product::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('id', OrderItem::whereIn('order_id', $before->select('id'))->select('product_id'))
            ->whereNotIn('id', OrderItem::whereIn('order_id', $now->select('id'))->whereNotNull('product_id')->select('product_id'))
            ->limit(10)
            ->pluck('name');

        foreach ($stopped as $name) {
            $data[$name.' · parou de vender'] = 0;
        }

        return $data;
    }
}

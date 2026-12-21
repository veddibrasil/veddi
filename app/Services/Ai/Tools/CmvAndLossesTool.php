<?php

namespace App\Services\Ai\Tools;

use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\User;
use App\Services\Supply\StockCostReport;
use App\Support\Money;
use App\Support\Stock\StockNavigation;
use Carbon\CarbonInterface as Carbon;

/** CMV e perdas do período contra o anterior, e itens abaixo do mínimo. */
class CmvAndLossesTool extends ReportTool
{
    protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        abort_unless(StockNavigation::canViewCostReports($user, $company), 403);

        $report = app(StockCostReport::class);
        $data = [];

        foreach (['Atual' => [$from, $until], 'Anterior' => $this->previous($from, $until)] as $label => [$start, $end]) {
            $rows = $report->build($company->id, $branch, $start, $end);

            foreach (['margins' => 'CMV', 'losses' => 'Perdas'] as $key => $metric) {
                $data["$label · $metric (centavos)"] = $rows[$key]->containsStrict('cost', null)
                    ? 'Custo incompleto'
                    : $rows[$key]->sum(fn ($row) => Money::toCents($row['cost']));
            }
        }

        $data['Itens abaixo do mínimo'] = BranchStockItem::withoutGlobalScopes()
            ->join('stock_items', 'stock_items.id', '=', 'branch_stock_item.stock_item_id')
            ->where('branch_stock_item.company_id', $company->id)
            ->where('branch_stock_item.branch_id', $branch)
            ->where('stock_items.active', true)
            ->whereNull('stock_items.deleted_at')
            ->where(fn ($q) => $q
                ->where('branch_stock_item.quantity', '<', 0)
                ->orWhere(fn ($min) => $min->where('branch_stock_item.min_quantity', '>', 0)->whereColumn('branch_stock_item.quantity', '<=', 'branch_stock_item.min_quantity')))
            ->count();

        return $data;
    }
}

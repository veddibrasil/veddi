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
            ->where('company_id', $company->id)
            ->where('branch_id', $branch)
            ->whereColumn('quantity', '<=', 'min_quantity')
            ->count();

        return $data;
    }
}

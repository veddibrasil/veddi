<?php

namespace App\Services\Ai\Tools;

use App\Models\Company;
use App\Models\User;
use App\Services\Finance\ChannelProfitabilityService;
use App\Services\Finance\FinanceReportService;
use Carbon\CarbonInterface as Carbon;
use Illuminate\Support\Carbon as LaravelCarbon;

/** DRE, saldo e margem de contribuição por canal (exige o módulo financeiro na filial). */
class FinanceSnapshotTool extends ReportTool
{
    protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        abort_unless(
            $company->hasFinanceModule()
                && $user->hasPermission('finance.reports', $company)
                && $company->branches()->whereKey($branch)->withModule('finance')->exists(),
            403,
        );

        $from = LaravelCarbon::instance($from);
        $to = LaravelCarbon::instance($until)->subSecond();
        $report = app(FinanceReportService::class);

        $data = [];
        foreach ($report->dre($company, $from, $to, branchId: $branch)['subtotals'] as $key => $value) {
            $data["DRE $key (centavos)"] = $value;
        }

        $data['Saldo final (centavos)'] = $report->cashFlow($company, $from, $to, branchId: $branch)['closing'];

        $channels = app(ChannelProfitabilityService::class)->build($company, $from, $to, $branch);
        foreach (collect($channels['rows'])->sortByDesc('contribution_margin_cents') as $row) {
            $data[$row['label'].' · margem de contribuição (centavos)'] = $row['contribution_margin_cents'];
        }

        return $data;
    }
}

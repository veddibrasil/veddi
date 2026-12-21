<?php

namespace App\Services\Ai\Tools;

use App\Models\Branch;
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
                && Branch::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($branch)->withModule('finance')->exists(),
            403,
        );

        $from = LaravelCarbon::instance($from);
        $to = LaravelCarbon::instance($until)->subSecond();
        $report = app(FinanceReportService::class);

        $dreLabels = [
            'gross_revenue' => 'Receita bruta',
            'deductions' => 'Deduções',
            'net_revenue' => 'Receita líquida',
            'cmv' => 'CMV',
            'gross_profit' => 'Lucro bruto',
            'variable_expenses' => 'Despesas variáveis',
            'contribution_margin' => 'Margem de contribuição',
            'fixed_expenses' => 'Despesas fixas',
            'operating_result' => 'Resultado operacional',
            'ebitda' => 'EBITDA',
            'result_before_tax' => 'Resultado antes de impostos',
            'taxes' => 'Impostos',
            'net_result' => 'Resultado líquido',
        ];

        $data = [];
        foreach ($report->dre($company, $from, $to, branchId: $branch)['subtotals'] as $key => $value) {
            $label = $dreLabels[$key] ?? $key;
            $data["DRE · {$label} (centavos)"] = $value;
        }

        $data['Saldo final (centavos)'] = $report->cashFlow($company, $from, $to, branchId: $branch)['closing'];

        $channels = app(ChannelProfitabilityService::class)->build($company, $from, $to, $branch);
        foreach (collect($channels['rows'])->sortByDesc('contribution_margin_cents') as $row) {
            $data[$row['label'].' · margem de contribuição (centavos)'] = $row['contribution_margin_cents'];
        }

        return $data;
    }
}

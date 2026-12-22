<?php

namespace App\Livewire\Admin\Finance;

use App\Models\Branch;
use App\Services\Finance\Accountant\CsvBuilder;
use App\Services\Finance\ChannelProfitabilityService;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

class ChannelResults extends Component
{
    use ChecksReportPeriod;
    use ReportNavigation;

    #[Url(as: 'de')]
    public string $from = '';

    #[Url(as: 'ate')]
    public string $to = '';

    #[Url(as: 'filial')]
    public string $branchFilter = '';

    #[Url]
    public string $basis = 'accrual';

    public function mount(): void
    {
        abort_unless(app()->bound('current.company'), 403);

        $company = app('current.company');

        abort_unless(auth()->user()->hasPermission('finance.view', $company) && auth()->user()->hasPermission('finance.reports', $company), 403);

        app(FinanceSetupService::class)->ensure($company);

        $this->from = $this->from !== '' ? $this->from : now()->startOfMonth()->toDateString();
        $this->to = $this->to !== '' ? $this->to : now()->toDateString();
    }

    public function preset(string $name): void
    {
        [$this->from, $this->to] = match ($name) {
            'last_7d' => [now()->subDays(6)->toDateString(), now()->toDateString()],
            'last_30d' => [now()->subDays(29)->toDateString(), now()->toDateString()],
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            default => [now()->startOfMonth()->toDateString(), now()->toDateString()],
        };
    }

    public function exportCsv(ChannelProfitabilityService $service)
    {
        abort_unless(app()->bound('current.company'), 403);

        $company = app('current.company');
        abort_unless(auth()->user()->hasPermission('finance.view', $company) && auth()->user()->hasPermission('finance.reports', $company), 403);

        if ($this->periodError($this->from, $this->to)) {
            return;
        }

        ['from' => $from, 'to' => $to, 'branchId' => $branchId, 'basis' => $basis] = $this->resolvedFilters($company);
        $report = $service->build($company, $from, $to, $branchId, $basis);

        $header = ['Canal', 'Pedidos', 'Faturamento', 'Descontos', 'Taxas', 'Taxas %', 'CMV', 'CMV %', 'Margem de contribuição', 'Margem %', 'Sobra por R$ 100'];
        $rows = array_map(fn (array $row) => [
            $row['label'],
            $row['orders_count'],
            number_format(Money::toFloat($row['gross_cents']), 2, ',', ''),
            number_format(Money::toFloat($row['discounts_cents']), 2, ',', ''),
            number_format(Money::toFloat($row['fees_cents']), 2, ',', ''),
            number_format($row['fee_pct'], 1, ',', '').'%',
            $report['cmv_enabled'] ? number_format(Money::toFloat($row['cmv_cents']), 2, ',', '') : 'N/A',
            $report['cmv_enabled'] ? number_format($row['cmv_pct'], 1, ',', '').'%' : 'N/A',
            number_format(Money::toFloat($row['contribution_margin_cents']), 2, ',', ''),
            number_format($row['margin_pct'], 1, ',', '').'%',
            number_format(Money::toFloat($row['net_per_100_cents']), 2, ',', ''),
        ], $report['rows']);

        $csv = new CsvBuilder($header);
        foreach ($rows as $row) {
            $csv->add($row);
        }
        $filename = "resultado-por-canal-{$report['from']}-a-{$report['to']}.csv";

        return response()->streamDownload(function () use ($csv) {
            echo $csv->toString();
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{periodError?: string, from?: Carbon, to?: Carbon, branchId?: ?int, basis?: string, branches: \Illuminate\Support\Collection, locked: bool} */
    private function resolvedFilters(\App\Models\Company $company): array
    {
        $locked = auth()->user()->lockedBranchId($company);

        $branches = Branch::query()->where('active', true)
            ->when($locked, fn ($q) => $q->whereKey($locked))
            ->orderBy('name')
            ->get(['id', 'name']);

        $branchId = $this->reportBranch($branches, $locked);

        $periodError = $this->periodError($this->from, $this->to);
        if ($periodError) {
            return ['periodError' => $periodError, 'branches' => $branches, 'locked' => $locked !== null];
        }

        $from = Carbon::parse($this->from);
        $to = Carbon::parse($this->to);
        $basis = $this->basis === 'cash' ? 'cash' : 'accrual';

        return compact('from', 'to', 'branchId', 'basis', 'branches') + ['locked' => $locked !== null];
    }

    /** @return array{periodError: ?string, report?: array<string, mixed>, previous?: array<string, mixed>, dreGross?: int, branches: \Illuminate\Support\Collection, locked: bool} */
    private function data(ChannelProfitabilityService $service): array
    {
        $company = app('current.company');
        $filters = $this->resolvedFilters($company);
        if (isset($filters['periodError'])) {
            return $filters;
        }

        ['from' => $from, 'to' => $to, 'branchId' => $branchId, 'basis' => $basis, 'branches' => $branches, 'locked' => $locked] = $filters;

        $report = $service->build($company, $from, $to, $branchId, $basis);
        $previous = $service->build($company, $from->copy()->subDays((int) $from->diffInDays($to) + 1), $from->copy()->subDay(), $branchId, $basis);
        $dre = app(\App\Services\Finance\FinanceReportService::class)->dre($company, $from, $to, $basis, $branchId);
        $dreGross = collect($dre['sections'])->firstWhere('key', 'gross_revenue')['total'] ?? 0;

        return [
            'periodError' => null,
            'report' => $report,
            'previous' => $previous,
            'dreGross' => $dreGross,
            'branches' => $branches,
            'locked' => $locked,
        ];
    }

    public function render(ChannelProfitabilityService $service)
    {
        return view('livewire.admin.finance.channel-results', $this->data($service))
            ->layout('layouts.app', ['title' => 'Resultado por canal']);
    }
}

<?php

namespace App\Livewire\Admin\Finance;

use App\Models\Branch;
use App\Models\FinanceAccount;
use App\Services\Finance\Accountant\CsvBuilder;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\FinanceSetupService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Fluxo de caixa (docs/plano-modulo-financeiro.md §9.3): realizado até hoje e previsto depois,
 * com saldo corrente e o primeiro dia negativo. Só leitura.
 */
class CashFlow extends Component
{
    #[Url(as: 'de')]
    public string $from = '';

    #[Url(as: 'ate')]
    public string $to = '';

    #[Url(as: 'por')]
    public string $granularity = 'day';

    #[Url(as: 'conta')]
    public string $accountFilter = '';

    #[Url(as: 'filial')]
    public string $branchFilter = '';

    public function mount(): void
    {
        $company = app('current.company');

        abort_unless(auth()->user()->hasPermission('finance.view', $company) && auth()->user()->hasPermission('finance.reports', $company), 403);

        app(FinanceSetupService::class)->ensure($company);

        $this->from = $this->validDate($this->from) ?? now()->subDays(7)->toDateString();
        $this->to = $this->validDate($this->to) ?? now()->addDays(30)->toDateString();
        $this->granularity = in_array($this->granularity, ['day', 'week', 'month'], true) ? $this->granularity : 'day';
    }

    private function validDate(string $value): ?string
    {
        try {
            return $value === '' ? null : Carbon::createFromFormat('Y-m-d', $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{flow:array, accounts:\Illuminate\Support\Collection, branches:\Illuminate\Support\Collection, locked:bool} */
    private function data(FinanceReportService $reports): array
    {
        $company = app('current.company');
        $locked = auth()->user()->lockedBranchId($company);

        $branches = Branch::query()->where('active', true)
            ->when($locked, fn ($q) => $q->whereKey($locked))->orderBy('name')->get(['id', 'name']);
        $branchId = $locked ?: ($this->branchFilter !== '' && $branches->contains('id', (int) $this->branchFilter) ? (int) $this->branchFilter : null);

        $accounts = FinanceAccount::query()->where('active', true)->whereNotIn('type', ['vindi', 'marketplace'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('name')->get(['id', 'name']);
        $accountId = $this->accountFilter !== '' && $accounts->contains('id', (int) $this->accountFilter) ? (int) $this->accountFilter : null;

        $from = $this->validDate($this->from) ?? now()->subDays(7)->toDateString();
        $to = $this->validDate($this->to) ?? now()->addDays(30)->toDateString();

        $granularity = in_array($this->granularity, ['day', 'week', 'month'], true) ? $this->granularity : 'day';

        return [
            'flow' => $reports->cashFlow($company, Carbon::parse($from), Carbon::parse($to), $granularity, $accountId, $branchId),
            'accounts' => $accounts, 'branches' => $branches, 'locked' => (bool) $locked,
        ];
    }

    public function exportCsv(FinanceReportService $reports)
    {
        $flow = $this->data($reports)['flow'];
        $csv = new CsvBuilder(['Período', 'Início', 'Fim', 'Entrou', 'Saiu', 'A entrar', 'A sair', 'Saldo do período', 'Saldo acumulado']);

        foreach ($flow['rows'] as $row) {
            $csv->add([
                $row['label'], $row['start'], $row['end'],
                CsvBuilder::money($row['realized_in']), CsvBuilder::money($row['realized_out']),
                CsvBuilder::money($row['projected_in']), CsvBuilder::money($row['projected_out']),
                CsvBuilder::money($row['net']), CsvBuilder::money($row['balance']),
            ]);
        }

        $first = $flow['rows'][0]['start'] ?? now()->toDateString();
        $last = $flow['rows'][count($flow['rows']) - 1]['end'] ?? $first;

        return response()->streamDownload(fn () => print ($csv->toString()), "fluxo-de-caixa-{$first}-a-{$last}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function render(FinanceReportService $reports)
    {
        return view('livewire.admin.finance.cash-flow', $this->data($reports))->layout('layouts.app', ['title' => 'Fluxo de caixa']);
    }
}

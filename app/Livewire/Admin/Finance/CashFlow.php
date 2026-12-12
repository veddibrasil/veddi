<?php

namespace App\Livewire\Admin\Finance;

use App\Models\Branch;
use App\Models\FinanceAccount;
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

    public function render(FinanceReportService $reports)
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

        $flow = $reports->cashFlow($company, Carbon::parse($from), Carbon::parse($to), $this->granularity, $accountId, $branchId);

        return view('livewire.admin.finance.cash-flow', [
            'flow' => $flow,
            'accounts' => $accounts,
            'branches' => $branches,
            'locked' => (bool) $locked,
        ])->layout('layouts.app', ['title' => 'Fluxo de caixa']);
    }
}

<?php

namespace App\Livewire\Admin\Finance;

use App\Models\Branch;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\FinanceSetupService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * DRE gerencial (docs/plano-modulo-financeiro.md §9). Só leitura: consolidado ou por filial, por
 * competência ou por caixa. Gerente de filial só vê a própria filial.
 */
class Dre extends Component
{
    #[Url(as: 'de')]
    public string $from = '';

    #[Url(as: 'ate')]
    public string $to = '';

    #[Url(as: 'base')]
    public string $basis = FinanceReportService::BASIS_ACCRUAL;

    #[Url(as: 'filial')]
    public string $branchFilter = '';

    public function mount(): void
    {
        $company = app('current.company');

        abort_unless(auth()->user()->hasPermission('finance.view', $company) && auth()->user()->hasPermission('finance.reports', $company), 403);

        app(FinanceSetupService::class)->ensure($company);

        $this->from = $this->validDate($this->from) ?? now()->startOfMonth()->toDateString();
        $this->to = $this->validDate($this->to) ?? now()->toDateString();
        $this->basis = $this->basis === FinanceReportService::BASIS_CASH ? FinanceReportService::BASIS_CASH : FinanceReportService::BASIS_ACCRUAL;
    }

    public function preset(string $name): void
    {
        [$this->from, $this->to] = match ($name) {
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'year' => [now()->startOfYear()->toDateString(), now()->toDateString()],
            default => [now()->startOfMonth()->toDateString(), now()->toDateString()],
        };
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

        $from = $this->validDate($this->from) ?? now()->startOfMonth()->toDateString();
        $to = $this->validDate($this->to) ?? now()->toDateString();
        if ($to < $from) {
            $to = $from;
        }

        $dre = $reports->dre($company, Carbon::parse($from), Carbon::parse($to), $this->basis, $branchId);

        return view('livewire.admin.finance.dre', [
            'dre' => $dre,
            'branches' => $branches,
            'locked' => (bool) $locked,
        ])->layout('layouts.app', ['title' => 'DRE']);
    }
}

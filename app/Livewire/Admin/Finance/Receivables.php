<?php

namespace App\Livewire\Admin\Finance;

use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Recebíveis das vendas (docs/plano-modulo-financeiro.md §6 e §12): os agregados diários por conta
 * (Vindi, maquininha, marketplaces, caixa), com taxa e líquido previstos. Só leitura; baixa e conciliação
 * ficam em Contas a receber e, depois, na conciliação.
 */
class Receivables extends Component
{
    use WithPagination;

    #[Url(as: 'conta')]
    public string $accountFilter = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'open';

    public string $dueFrom = '';

    public string $dueTo = '';

    public function mount(): void
    {
        $company = app('current.company');

        abort_unless(auth()->user()->hasPermission('finance.view', $company), 403);

        app(FinanceSetupService::class)->ensure($company);

        $this->dueFrom = now()->subDays(7)->toDateString();
        $this->dueTo = now()->addDays(30)->toDateString();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['accountFilter', 'statusFilter', 'dueFrom', 'dueTo'], true)) {
            $this->resetPage();
        }
    }

    private function base()
    {
        $branchId = auth()->user()->lockedBranchId(app('current.company'));

        return FinanceEntry::query()
            ->where('direction', 'in')->where('source_type', 'daily_receivable')
            ->where('status', '!=', FinanceEntry::STATUS_CANCELLED)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));
    }

    public function render()
    {
        $today = now()->toDateString();
        $accounts = FinanceAccount::query()->where('active', true)->orderBy('name')->get(['id', 'name']);

        // Líquido ainda por receber (em aberto ou parcial), por janela de vencimento.
        $pending = fn () => $this->base()->whereIn('status', [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL]);
        $net = fn ($q) => Money::toCents($q->sum('expected_net')) - Money::toCents($q->sum('settled_amount'));
        $summary = [
            'overdue' => $net($pending()->where('due_date', '<', $today)),
            'today' => $net($pending()->where('due_date', $today)),
            'week' => $net($pending()->whereBetween('due_date', [$today, now()->addDays(7)->toDateString()])),
            'month' => $net($pending()->whereBetween('due_date', [$today, now()->addDays(30)->toDateString()])),
        ];

        $entries = $this->base()
            ->with(['account:id,name,type', 'branch:id,name'])
            ->when($this->accountFilter !== '', fn ($q) => $q->where('account_id', (int) $this->accountFilter))
            ->when($this->statusFilter === 'open', fn ($q) => $q->whereIn('status', [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL]))
            ->when($this->statusFilter === 'received', fn ($q) => $q->where('status', FinanceEntry::STATUS_SETTLED))
            ->when($this->dueFrom !== '', fn ($q) => $q->where('due_date', '>=', $this->dueFrom))
            ->when($this->dueTo !== '', fn ($q) => $q->where('due_date', '<=', $this->dueTo))
            ->orderBy('due_date')->orderBy('id')
            ->paginate(20);

        return view('livewire.admin.finance.receivables', [
            'entries' => $entries,
            'accounts' => $accounts,
            'summary' => $summary,
            'today' => $today,
            'vindiPortalUrl' => config('payments.vindi_portal_url'),
        ])->layout('layouts.app', ['title' => 'Recebíveis']);
    }
}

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
    use ChecksReportPeriod;
    use WithPagination;

    #[Url(as: 'conta')]
    public string $accountFilter = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'open';

    #[Url(as: 'de')]
    public string $dueFrom = '';

    #[Url(as: 'ate')]
    public string $dueTo = '';

    public function mount(): void
    {
        $company = app('current.company');

        abort_unless(auth()->user()->hasPermission('finance.view', $company), 403);

        app(FinanceSetupService::class)->ensure($company);

        if (! request()->has('de') && ! request()->has('ate')) {
            $this->dueFrom = now()->subDays(7)->toDateString();
            $this->dueTo = now()->addDays(30)->toDateString();
        }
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
            ->when($this->accountFilter !== '', fn ($q) => $q->where('account_id', (int) $this->accountFilter))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));
    }

    public function render()
    {
        $today = now()->toDateString();
        $periodError = $this->periodError($this->dueFrom, $this->dueTo, optional: true);
        $branchId = auth()->user()->lockedBranchId(app('current.company'));
        $accounts = FinanceAccount::query()->where('active', true)
            ->when($branchId, fn ($q) => $q->where(fn ($scope) => $scope->whereNull('branch_id')->orWhere('branch_id', $branchId)))
            ->orderBy('name')->get(['id', 'name']);

        // Líquido ainda por receber (em aberto ou parcial), por janela de vencimento.
        $pending = fn () => $this->base()->whereIn('status', [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL]);
        $net = fn ($q) => Money::toCents($q->sum(\Illuminate\Support\Facades\DB::raw(
            "CASE WHEN status = 'open' THEN COALESCE(expected_net, amount) ELSE amount - settled_amount END"
        )));
        $summary = [
            'overdue' => $net($pending()->whereDate('due_date', '<', $today)),
            'today' => $net($pending()->whereDate('due_date', $today)),
            'week' => $net($pending()->whereDate('due_date', '>=', $today)->whereDate('due_date', '<=', now()->addDays(7)->toDateString())),
            'month' => $net($pending()->whereDate('due_date', '>=', $today)->whereDate('due_date', '<=', now()->addDays(30)->toDateString())),
        ];

        $entries = $this->base()
            ->with(['account:id,name,type', 'branch:id,name'])
            ->when($periodError, fn ($q) => $q->whereRaw('1 = 0'))
            ->when($this->statusFilter === 'open', fn ($q) => $q->whereIn('status', [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL]))
            ->when($this->statusFilter === 'received', fn ($q) => $q->where('status', FinanceEntry::STATUS_SETTLED))
            ->when(! $periodError && $this->dueFrom !== '', fn ($q) => $q->whereDate('due_date', '>=', $this->dueFrom))
            ->when(! $periodError && $this->dueTo !== '', fn ($q) => $q->whereDate('due_date', '<=', $this->dueTo))
            ->orderBy('due_date')->orderBy('id')
            ->paginate(20);

        return view('livewire.admin.finance.receivables', [
            'periodError' => $periodError,
            'entries' => $entries,
            'accounts' => $accounts,
            'summary' => $summary,
            'today' => $today,
            'vindiPortalUrl' => config('payments.vindi_portal_url'),
        ])->layout('layouts.app', ['title' => 'Recebíveis']);
    }
}

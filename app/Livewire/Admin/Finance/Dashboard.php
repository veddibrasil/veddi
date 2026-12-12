<?php

namespace App\Livewire\Admin\Finance;

use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Livewire\Component;

/** Painel do módulo Financeiro: saldos das contas e o que vence nos próximos dias. DRE e fluxo ficam nas telas próprias. */
class Dashboard extends Component
{
    public function mount(): void
    {
        $user = auth()->user();
        $company = app('current.company');

        abort_unless($user->hasPermission('finance.view', $company), 403);

        app(FinanceSetupService::class)->ensure($company);
    }

    public function render()
    {
        $ledger = app(FinanceLedger::class);
        $user = auth()->user();
        $scopedBranchId = $user->lockedBranchId(app('current.company'));

        $accounts = FinanceAccount::query()
            ->where('active', true)
            ->when($scopedBranchId, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->orderBy('type')->orderBy('name')
            ->get()
            ->map(fn (FinanceAccount $account) => [
                'name' => $account->name,
                'type' => FinanceAccount::TYPES[$account->type] ?? $account->type,
                'balance' => Money::format($ledger->balance($account)),
            ]);

        // Recebível de maquininha/marketplace sem taxa cadastrada: o líquido mostrado está sem desconto.
        $missingFees = FinanceEntry::query()
            ->where('source_type', 'daily_receivable')->where('status', '!=', FinanceEntry::STATUS_CANCELLED)
            ->where('meta->fee_rule_missing', true)
            ->when($scopedBranchId, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->count();

        $company = app('current.company');
        $canReports = $user->hasPermission('finance.reports', $company);

        return view('livewire.admin.finance.dashboard', [
            'due' => app(FinanceReportService::class)->dueSummary($company, $scopedBranchId ?: null),
            'canReports' => $canReports,
            'accounts' => $accounts,
            'missingFees' => $missingFees,
            'canManage' => $user->hasPermission('finance.manage', app('current.company')) && ! $scopedBranchId,
        ])
            ->layout('layouts.app', ['title' => 'Financeiro']);
    }
}

<?php

namespace App\Livewire\Admin;

use App\Models\Company;
use App\Services\Sales\BranchComparisonService;
use Livewire\Component;

/**
 * Card do dashboard que compara as filiais lado a lado (faturamento, pedidos, ticket médio e
 * variação contra o período anterior). Só para quem enxerga a rede inteira e vê receita:
 * papel preso a uma filial e caixa nunca abrem.
 */
class BranchComparison extends Component
{
    public string $period = '7d';

    public function mount(): void
    {
        abort_unless(self::canView(auth()->user(), $this->company()), 403);
    }

    public function updatedPeriod(): void
    {
        if (! array_key_exists($this->period, BranchComparisonService::PERIODS)) {
            $this->period = '7d';
        }
    }

    /** Mesma regra usada pelo Dashboard para decidir se o card aparece. */
    public static function canView($user, ?Company $company): bool
    {
        if (! $user || ! $company || $user->isSuperAdmin()) {
            return false;
        }

        return $user->canAccessDashboard($company)
            && $user->hasPermission('orders.view', $company)
            && $user->roleForCompany($company) !== 'caixa'
            && $user->lockedBranchId($company) === null;
    }

    private function company(): ?Company
    {
        return app()->bound('current.company') ? app('current.company') : null;
    }

    public function render()
    {
        $company = $this->company();
        $user = auth()->user();

        // Revalida a cada requisição: permissão pode mudar com o card aberto.
        abort_unless(self::canView($user, $company), 403);

        $comparison = app(BranchComparisonService::class)->compare($company, $this->period);

        return view('livewire.admin.branch-comparison', [
            'comparison' => $comparison,
            'periods' => BranchComparisonService::PERIODS,
            'canOpenReport' => $user->hasPermission('orders.report', $company),
        ]);
    }
}

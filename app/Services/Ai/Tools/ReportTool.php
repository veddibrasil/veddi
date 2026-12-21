<?php

namespace App\Services\Ai\Tools;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use App\Models\User;
use App\Support\CompanyFeature;
use Carbon\CarbonInterface as Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ferramenta só de leitura da Veddi IA (N4): devolve números agregados de uma filial, nunca dado
 * pessoal de consumidor. Cada ferramenta confere a própria permissão além desta base.
 */
abstract class ReportTool
{
    final public function run(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        abort_unless(
            CompanyFeature::enabled('ai', $company->id)
                && $user->canAccessDashboard($company)
                && $user->hasPermission('orders.view', $company)
                && $user->canAccessBranch($company, $branch)
                && Branch::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($branch)->exists(),
            403,
        );

        return $this->report($user, $company, $branch, $from, $until);
    }

    protected function orders(Company $company, int $branch, Carbon $from, Carbon $until): Builder
    {
        // Pode rodar no agendador (resumo diário): empresa sempre explícita.
        return Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch)
            ->excludingStaffConsumption()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until);
    }

    /** Mesmo intervalo, imediatamente antes de $from. */
    protected function previous(Carbon $from, Carbon $until): array
    {
        return [$from->copy()->subSeconds((int) $from->diffInSeconds($until)), $from];
    }

    abstract protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array;
}

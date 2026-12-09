<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;

trait HasBranchContext
{
    /**
     * Filial fixa do usuário > última filial escolhida nesta sessão > primeira
     * filial ativa da empresa (fallback). Sem o passo de sessão, um operador sem
     * filial fixa (ex.: company_admin cobrindo mais de uma filial) sempre caía na
     * filial de menor id a cada recarga da página, mesmo tendo selecionado outra
     * manualmente antes — o que fazia a taxa de entrega ser calculada contra as
     * coordenadas da filial errada.
     */
    private function resolveInitialBranch(Company $company, User $user): ?Branch
    {
        $lockedBranchId = $user->lockedBranchId($company);

        if ($lockedBranchId !== null) {
            return Branch::where('company_id', $company->id)->where('active', true)->find($lockedBranchId);
        }

        $userBranchId = $user->branchIdForCompany($company);

        if ($userBranchId) {
            $branch = Branch::where('company_id', $company->id)->where('active', true)->find($userBranchId);
            if ($branch) {
                return $branch;
            }
        }

        $sessionBranchId = session("pdv.branch_id.{$company->id}");
        if ($sessionBranchId) {
            $branch = Branch::where('company_id', $company->id)->where('active', true)->find($sessionBranchId);
            if ($branch) {
                return $branch;
            }
        }

        return Branch::where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('id')
            ->first();
    }

    private function rememberSelectedBranch(int $companyId): void
    {
        session(["pdv.branch_id.{$companyId}" => $this->selectedBranchId]);
    }

    /**
     * `selectedBranchId` é propriedade pública Livewire (settable via payload do
     * client) — nunca confiar que ela ainda aponta pra uma filial da empresa do
     * operador antes de usá-la para buscar produto/estoque/pedido. Usuário preso a
     * uma filial (caixa, garçom, gerente...) também não pode operar outra da mesma
     * empresa: o select some da tela pra ele, mas o payload continua forjável.
     */
    private function assertSelectedBranchBelongsToCurrentCompany(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company || ! $this->selectedBranchId) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $belongs = Branch::withoutGlobalScopes()
            ->where('id', $this->selectedBranchId)
            ->where('company_id', $company->id)
            ->exists();

        if (! $belongs) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $user = auth()->user();
        $fixedBranchId = $user && $user->isBranchScoped($company) ? $user->branchIdForCompany($company) : null;

        if ($fixedBranchId && (int) $fixedBranchId !== (int) $this->selectedBranchId) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }
    }
}

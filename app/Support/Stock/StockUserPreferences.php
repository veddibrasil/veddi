<?php

namespace App\Support\Stock;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Collection;

class StockUserPreferences
{
    public static function sessionKey(User $user, Company $company): string
    {
        return "stock_last_branch_id.{$company->id}.{$user->id}";
    }

    public static function rememberBranchId(?User $user, ?Company $company, ?int $branchId): void
    {
        if (! $user || ! $company || ! $branchId) {
            return;
        }

        if ($user->lockedBranchId($company) !== null) {
            return;
        }

        session()->put(self::sessionKey($user, $company), $branchId);
    }

    /**
     * Resolve a filial padrão para formulários:
     * 1. Filial travada do papel (lockedBranchId).
     * 2. Filial única ativa da empresa.
     * 3. Última filial usada pelo usuário nesta empresa (se ainda ativa).
     * 4. Primeira filial ativa como fallback.
     */
    public static function defaultBranchId(?User $user, ?Company $company, Collection $activeBranches): ?int
    {
        if (! $company || $activeBranches->isEmpty()) {
            return null;
        }

        if ($user && ($locked = $user->lockedBranchId($company)) !== null) {
            return $activeBranches->contains('id', $locked) ? $locked : null;
        }

        if ($activeBranches->count() === 1) {
            return (int) $activeBranches->first()->id;
        }

        if ($user) {
            $remembered = (int) session()->get(self::sessionKey($user, $company), 0);
            if ($remembered > 0 && $activeBranches->contains('id', $remembered)) {
                return $remembered;
            }
        }

        return (int) $activeBranches->first()->id;
    }
}

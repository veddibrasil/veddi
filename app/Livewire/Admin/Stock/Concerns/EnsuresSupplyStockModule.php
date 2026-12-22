<?php

namespace App\Livewire\Admin\Stock\Concerns;

use App\Models\Branch;
use App\Models\Company;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Collection;

/**
 * Unifica guarda de módulo Estoque Geral (empresa + filial vinculada) e escopo de filiais
 * para os componentes Livewire do módulo de estoque (M2.3).
 */
trait EnsuresSupplyStockModule
{
    public function hydrateEnsuresSupplyStockModule(): void
    {
        $this->ensureSupplyStockModule();
    }

    protected function ensureSupplyStockModule(): Company
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);

        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        if ($lockedBranchId !== null && ! app(ModuleAccess::class)->has($lockedBranchId, 'stock')) {
            abort(403);
        }

        return $company;
    }

    /**
     * Filiais ativas da empresa com módulo `stock` que o usuário atual pode operar.
     *
     * @return Collection<int, Branch>
     */
    protected function stockEnabledBranches(?Company $company = null): Collection
    {
        $company ??= app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get();
    }

    /**
     * Resolve uma filial filtrada respeitando lockedBranchId e posse na empresa com módulo `stock`.
     */
    protected function resolveScopedStockBranchId(Company $company, ?int $requestedBranchId = null): ?int
    {
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $candidate = $lockedBranchId ?? $requestedBranchId;

        if ($candidate === null) {
            return null;
        }

        $exists = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->whereKey($candidate)
            ->exists();

        return $exists ? $candidate : null;
    }
}

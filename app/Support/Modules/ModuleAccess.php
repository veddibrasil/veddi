<?php

namespace App\Support\Modules;

use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\Company;
use Illuminate\Support\Collection;

/**
 * Leitura dos módulos por filial, com memo por request (bind `scoped`). A cobrança e o acesso
 * partem daqui; quem escreve é o BranchModuleService.
 */
class ModuleAccess
{
    /** @var array<int, array<string, bool>> filial => módulo => cortesia */
    private array $branches = [];

    /** @var array<int, Collection<int, Branch>> empresa => filiais ativas */
    private array $companies = [];

    /** @return array<string, bool> módulo contratado na filial => é cortesia */
    public function modulesOf(int $branchId): array
    {
        return $this->branches[$branchId] ??= BranchModule::withoutGlobalScopes()
            ->where('branch_id', $branchId)
            ->get(['module', 'complimentary'])
            ->mapWithKeys(fn (BranchModule $row) => [$row->module => $row->complimentary])
            ->all();
    }

    public function has(Branch|int $branch, string $module): bool
    {
        $modules = $this->modulesOf($branch instanceof Branch ? $branch->id : $branch);

        return array_key_exists($module, $modules) || ($module === 'stock' && self::stockIncluded($modules));
    }

    /**
     * Estoque Geral sai de graça na filial que tem PDV e Fiscal.
     *
     * @param  array<string, mixed>  $modules  módulos contratados na filial, indexados pelo nome
     */
    public static function stockIncluded(array $modules): bool
    {
        return array_key_exists('pdv', $modules) && array_key_exists('fiscal', $modules);
    }

    /** @return Collection<int, Branch> filiais ativas da empresa com o módulo */
    public function branchesWith(Company $company, string $module): Collection
    {
        return $this->activeBranches($company)->filter(fn (Branch $branch) => $this->has($branch, $module))->values();
    }

    /** @return Collection<int, Branch> */
    public function activeBranches(Company $company): Collection
    {
        // Fora do tenant (job, super admin): empresa sempre explícita.
        return $this->companies[$company->id] ??= Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('id')
            ->get();
    }

    public function flush(): void
    {
        $this->branches = [];
        $this->companies = [];
    }
}

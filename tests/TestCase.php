<?php

namespace Tests;

use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\Company;
use App\Services\Company\AddonModulePricing;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Muitos testes ligam o módulo direto na coluna da empresa. Isto espelha a coluna nas
     * filiais, como o BranchModuleService deixaria. Testes de módulo por filial desligam.
     */
    public static bool $mirrorCompanyModules = true;

    protected function setUp(): void
    {
        parent::setUp();

        static::$mirrorCompanyModules = true;

        Company::saved(function (Company $company) {
            if (! static::$mirrorCompanyModules) {
                return;
            }

            foreach (AddonModulePricing::MODULES as $module => $definition) {
                if (! $company->wasRecentlyCreated && ! $company->wasChanged($definition['column'])) {
                    continue;
                }

                if (! $company->{$definition['column']}) {
                    BranchModule::withoutGlobalScopes()
                        ->where('company_id', $company->id)
                        ->where('module', $module)
                        ->get()
                        ->each->delete();

                    continue;
                }

                Branch::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('id')->get()
                    ->each(fn (Branch $branch) => $this->mirrorModule($branch, $module));
            }
        });

        Branch::created(function (Branch $branch) {
            if (! static::$mirrorCompanyModules || ! ($company = Company::find($branch->company_id))) {
                return;
            }

            foreach (AddonModulePricing::MODULES as $module => $definition) {
                if ($company->{$definition['column']}) {
                    $this->mirrorModule($branch, $module);
                }
            }
        });
    }

    /** A 1ª filial da empresa com o módulo paga; as demais ficam de cortesia. */
    private function mirrorModule(Branch $branch, string $module): void
    {
        $rows = BranchModule::withoutGlobalScopes()->where('company_id', $branch->company_id)->where('module', $module);

        if ((clone $rows)->where('branch_id', $branch->id)->exists()) {
            return;
        }

        BranchModule::withoutGlobalScopes()->create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'module' => $module,
            'complimentary' => $rows->exists(),
            'enabled_at' => now(),
        ]);
    }
}

<?php

namespace App\Services\Company;

use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\Company;
use App\Services\Order\StockService;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Única porta de escrita dos módulos por filial. Cada alteração recalcula o agregado em
 * `companies` (menus, permissões e marketplaces continuam lendo de lá). Não cobra nada:
 * a cobrança é do SubscriptionBillingService.
 *
 * Um "plano" de remoção é `['remove' => [filial => [módulos]], 'promote' => [filial => [módulos]]]`:
 * o mesmo plano serve para simular a fatura (overrides) e para gravar.
 */
class BranchModuleService
{
    public function __construct(private readonly ModuleAccess $access) {}

    public function enable(Branch $branch, string $module, bool $complimentary = false): void
    {
        abort_if($module === 'delivery' && ! \App\Support\CompanyFeature::enabled('delivery', $branch->company_id), 403);
        $this->assertModule($module);

        if ($module === 'waiter' && ! $this->access->has($branch, 'pdv')) {
            throw new InvalidArgumentException('O módulo Garçom exige o módulo PDV na filial.');
        }

        DB::transaction(function () use ($branch, $module, $complimentary) {
            $row = BranchModule::withoutGlobalScopes()
                ->firstOrNew(['branch_id' => $branch->id, 'module' => $module]);

            $row->company_id = $branch->company_id;
            $row->complimentary = $complimentary;
            $row->enabled_at ??= now();
            $row->save();

            $company = $this->company($branch);
            $this->coverComboBranchesWithStock($company);
            $this->syncCompanyFlags($company);
        });
    }

    /** Módulo contratado: completar o combo PDV + Fiscal na filial libera o Estoque Geral junto. */
    public function contract(Branch $branch, string $module): void
    {
        DB::transaction(function () use ($branch, $module) {
            $this->enable($branch, $module);

            if (in_array($module, ['pdv', 'fiscal'], true)) {
                $modules = $this->access->modulesOf($branch->id);

                if (ModuleAccess::stockIncluded($modules) && ! array_key_exists('stock', $modules)) {
                    $this->enable($branch, 'stock');
                }
            }
        });
    }

    /**
     * Desliga o módulo na filial, levando o que depende dele: sem PDV não há Garçom, e sem PDV
     * ou Fiscal o Estoque Geral que era de graça pelo combo sai junto (não passa a ser cobrado).
     */
    public function disable(Branch $branch, string $module, bool $promote = false): void
    {
        $this->apply($branch, $this->planDisable($branch, $module, $promote));
    }

    /**
     * @return array{remove: array<int, list<string>>, promote: array<int, list<string>>}
     */
    public function planDisable(Branch $branch, string $module, bool $promote = true): array
    {
        $this->assertModule($module);

        $mine = $this->access->modulesOf($branch->id);
        $remove = [$module];

        if ($module === 'pdv') {
            $remove[] = 'waiter';
        }

        if (in_array($module, ['pdv', 'fiscal'], true) && ModuleAccess::stockIncluded($mine)) {
            $remove[] = 'stock';
        }

        return $this->plan($branch, array_values(array_intersect($remove, array_keys($mine))), $promote);
    }

    /**
     * Tudo que sai da fatura quando a filial é desativada ou excluída.
     *
     * @return array{remove: array<int, list<string>>, promote: array<int, list<string>>}
     */
    public function planRemoveBranch(Branch $branch): array
    {
        return $this->plan($branch, array_keys($this->access->modulesOf($branch->id)), true);
    }

    /** Tira os módulos da filial que está saindo de operação. */
    public function release(Branch $branch): void
    {
        $this->access->flush();
        $plan = $this->planRemoveBranch($branch);

        if ($plan['remove'] !== []) {
            $this->apply($branch, $plan);
        }
    }

    /**
     * Mesmo plano no formato de AddonModulePricing: filial => módulo => contratado e pago.
     *
     * @param  array{remove: array<int, list<string>>, promote: array<int, list<string>>}  $plan
     * @return array<int, array<string, bool>>
     */
    public static function overrides(array $plan): array
    {
        $overrides = [];

        foreach (['remove' => false, 'promote' => true] as $key => $value) {
            foreach ($plan[$key] as $branchId => $modules) {
                foreach ($modules as $module) {
                    $overrides[$branchId][$module] = $value;
                }
            }
        }

        return $overrides;
    }

    /**
     * @param  array{remove: array<int, list<string>>, promote: array<int, list<string>>}  $plan
     */
    public function apply(Branch $branch, array $plan): void
    {
        DB::transaction(function () use ($branch, $plan) {
            $stockRemovedBranchIds = [];

            foreach ($plan['remove'] as $branchId => $modules) {
                $this->rows($branch->company_id, $branchId, $modules)->delete();

                if (in_array('stock', $modules, true)) {
                    $stockRemovedBranchIds[] = (int) $branchId;
                }
            }

            foreach ($plan['promote'] as $branchId => $modules) {
                $this->rows($branch->company_id, $branchId, $modules)->update(['complimentary' => false]);
            }

            $this->access->flush();
            $this->syncCompanyFlags($this->company($branch));

            $stockService = app(StockService::class);
            foreach (array_unique($stockRemovedBranchIds) as $removedBranchId) {
                if (! $this->access->has($removedBranchId, 'stock')) {
                    $stockService->unblockAllBySupplyForBranch($branch->company_id, $removedBranchId);
                }
            }
        });
    }

    /**
     * Módulos selecionáveis para uma empresa existente (ou para um novo cadastro quando `$company === null`),
     * respeitando os feature flags da plataforma.
     *
     * @return list<string>
     */
    public static function availableModulesFor(?Company $company = null): array
    {
        $modules = [];

        foreach (array_keys(AddonModulePricing::MODULES) as $module) {
            $allowed = match ($module) {
                'stock' => $company
                    ? $company->canUseSupplyStock()
                    : ((bool) config('stock.enabled') && (array) config('stock.company_ids', []) === []),
                'delivery' => $company
                    ? \App\Support\CompanyFeature::enabled('delivery', $company->id)
                    : ((bool) config('delivery.enabled') && (array) config('delivery.company_ids', []) === []),
                'finance' => $company
                    ? $company->canUseFinance()
                    : ((bool) config('finance.enabled') && (array) config('finance.company_ids', []) === []),
                default => true,
            };

            if ($allowed) {
                $modules[] = $module;
            }
        }

        return $modules;
    }

    /**
     * Normaliza uma lista plana de módulos (ex.: escolhidos no /cadastro para a filial inicial).
     * Aplica feature flags, dependência Garçom -> PDV e combo grátis PDV + Fiscal -> Estoque Geral.
     *
     * @param  array<int, mixed>  $selected
     * @return list<string>
     */
    public static function normalizeModuleList(array $selected, ?Company $company = null): array
    {
        $available = self::availableModulesFor($company);
        $picked = array_values(array_intersect(
            $available,
            array_values(array_filter($selected, 'is_string')),
        ));

        if (! in_array('pdv', $picked, true)) {
            $picked = array_values(array_diff($picked, ['waiter']));
        }

        if (in_array('pdv', $picked, true)
            && in_array('fiscal', $picked, true)
            && in_array('stock', $available, true)
            && ! in_array('stock', $picked, true)) {
            $picked[] = 'stock';
        }

        return array_values(array_intersect(array_keys(AddonModulePricing::MODULES), $picked));
    }

    /**
     * Normaliza uma grade filial × módulo escolhida na ativação da conta (permite contratar vários
     * módulos novos de uma vez por filial). Respeita feature flags, cortesia já concedida,
     * dependência Garçom -> PDV e combo grátis PDV + Fiscal -> Estoque Geral.
     *
     * @param  array<int|string, array<string, mixed>>  $grid  filial => módulo => bool|off|paid|complimentary
     * @return array{grid: array<int, array<string, string>>, overrides: array<int, array<string, bool|string>>}
     */
    public function normalizeActivationSelection(Company $company, array $grid): array
    {
        $this->access->flush();
        $available = self::availableModulesFor($company);
        $result = ['grid' => [], 'overrides' => []];

        foreach ($this->access->activeBranches($company) as $branch) {
            $contracted = $this->access->modulesOf($branch->id);
            $requested = (array) ($grid[$branch->id] ?? []);
            $states = [];

            foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                $isAvailable = in_array($module, $available, true);
                $alreadyContracted = array_key_exists($module, $contracted);

                if (! $isAvailable && ! $alreadyContracted) {
                    continue;
                }

                $raw = $requested[$module] ?? null;

                if ($raw === null) {
                    $states[$module] = match (true) {
                        ! $alreadyContracted => 'off',
                        $contracted[$module] === true => 'complimentary',
                        default => 'paid',
                    };

                    continue;
                }

                $enabled = $raw === true || $raw === 'paid' || $raw === 'complimentary' || $raw === '1' || $raw === 1;

                if (! $enabled) {
                    $states[$module] = 'off';
                } elseif ($alreadyContracted && $contracted[$module] === true) {
                    $states[$module] = 'complimentary';
                } else {
                    $states[$module] = 'paid';
                }
            }

            if (($states['pdv'] ?? 'off') === 'off' && isset($states['waiter'])) {
                $states['waiter'] = 'off';
            }

            // O estoque que veio de graça pelo combo sai junto se o combo for desfeito, a menos
            // que o usuário volte a marcá-lo avulso.
            if (isset($states['stock']) && ModuleAccess::stockIncluded($contracted)
                && (($states['pdv'] ?? 'off') === 'off' || ($states['fiscal'] ?? 'off') === 'off')) {
                $states['stock'] = 'off';
            }

            if (($states['pdv'] ?? 'off') !== 'off'
                && ($states['fiscal'] ?? 'off') !== 'off'
                && in_array('stock', $available, true)) {
                $states['stock'] = ($states['stock'] ?? 'off') === 'complimentary' ? 'complimentary' : 'paid';
            }

            $result['grid'][$branch->id] = $states;
            $result['overrides'][$branch->id] = array_map(fn (string $state) => match ($state) {
                'off' => false,
                'complimentary' => 'complimentary',
                default => true,
            }, $states);
        }

        return $result;
    }

    /**
     * Ajusta a grade filial × módulo escolhida na migração de plano. Só entram filiais ativas da
     * empresa e módulos que a filial já tem (contratar módulo novo cobra proporcional e fica no
     * fluxo de módulos). Cortesia só quando quem escolhe é a plataforma.
     *
     * @param  array<int|string, array<string, mixed>>  $grid  filial => módulo => off|paid|complimentary
     * @return array{grid: array<int, array<string, string>>, overrides: array<int, array<string, bool|string>>}
     */
    public function normalizeSelection(Company $company, array $grid, bool $allowComplimentary = false): array
    {
        $this->access->flush();
        $result = ['grid' => [], 'overrides' => []];

        foreach ($this->access->activeBranches($company) as $branch) {
            $contracted = $this->access->modulesOf($branch->id);
            $states = [];

            foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                if (! array_key_exists($module, $contracted)) {
                    continue;
                }

                $state = $grid[$branch->id][$module] ?? 'paid';
                $states[$module] = match (true) {
                    $state === 'off' => 'off',
                    $state === 'complimentary' && $allowComplimentary => 'complimentary',
                    default => 'paid',
                };
            }

            if ($states === []) {
                continue;
            }

            $withoutPdv = ($states['pdv'] ?? 'off') === 'off';

            if ($withoutPdv && isset($states['waiter'])) {
                $states['waiter'] = 'off';
            }

            // O estoque que era de graça pelo combo sai junto quando o combo se desfaz.
            if (isset($states['stock']) && ModuleAccess::stockIncluded($contracted)
                && ($withoutPdv || ($states['fiscal'] ?? 'off') === 'off')) {
                $states['stock'] = 'off';
            }

            $result['grid'][$branch->id] = $states;
            $result['overrides'][$branch->id] = array_map(fn (string $state) => match ($state) {
                'off' => false,
                'complimentary' => 'complimentary',
                default => true,
            }, $states);
        }

        return $result;
    }

    /**
     * Grava a grade filial × módulo sem cobrar nada: quem chama cuida da assinatura. Só filiais
     * ativas desta empresa são lidas; módulo fora da grade fica como está.
     *
     * @param  array<int|string, array<string, string>>  $grid  filial => módulo => off|paid|complimentary
     */
    public function applySelection(Company $company, array $grid): void
    {
        $this->access->flush();

        foreach ($this->access->activeBranches($company) as $branch) {
            $desired = $grid[$branch->id] ?? null;

            if ($desired === null) {
                continue;
            }

            $disable = function () use ($branch, $desired) {
                foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                    if (($desired[$module] ?? null) === 'off' && array_key_exists($module, $this->access->modulesOf($branch->id))) {
                        $this->disable($branch, $module);
                    }
                }
            };

            $disable();

            // PDV vem antes do Garçom na lista de módulos, que depende dele.
            foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                $state = $desired[$module] ?? 'off';

                if ($state !== 'off' && ($this->access->modulesOf($branch->id)[$module] ?? null) !== ($state === 'complimentary')) {
                    $this->enable($branch, $module, $state === 'complimentary');
                }
            }

            // O combo PDV + Fiscal religa o estoque sozinho; o que foi desmarcado continua desligado.
            $disable();
        }
    }

    public function inheritCompanyModules(Branch $branch): void
    {
        $company = Company::find($branch->company_id);

        if (! $company || ! $branch->active) {
            return;
        }

        foreach (AddonModulePricing::MODULES as $module => $definition) {
            if (! $company->{$definition['column']}) {
                continue;
            }

            $exists = BranchModule::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('module', $module)
                ->exists();

            if (! $exists) {
                BranchModule::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'module' => $module,
                    'enabled_at' => now(),
                ]);
            }
        }
    }

    /** Liga o módulo na filial principal (a mais antiga ativa). */
    public function enableOnMainBranch(Company $company, string $module): void
    {
        $this->access->flush();
        $branch = $this->access->activeBranches($company)->first();

        if ($branch && ! array_key_exists($module, $this->access->modulesOf($branch->id))) {
            $this->enable($branch, $module);
        }
    }

    public function disableEverywhere(Company $company, string $module): void
    {
        $this->access->flush();

        foreach ($this->access->activeBranches($company) as $branch) {
            $this->disable($branch, $module);
        }

        $this->syncCompanyFlags($company);
    }

    /**
     * Recalcula as colunas de módulo da empresa a partir das filiais ativas, com os efeitos de
     * ligar/desligar: permissão do PDV, carimbo do estoque e desbloqueio de produtos.
     */
    public function syncCompanyFlags(Company $company): void
    {
        $this->access->flush();

        $enabled = BranchModule::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('branch_id', $this->access->activeBranches($company)->pluck('id'))
            ->distinct()
            ->pluck('module')
            ->all();

        $company->refresh();
        $changed = [];

        foreach (AddonModulePricing::MODULES as $module => $definition) {
            $value = in_array($module, $enabled, true);

            if ((bool) $company->{$definition['column']} !== $value) {
                $changed[$definition['column']] = $value;
            }
        }

        if ($changed === []) {
            return;
        }

        // Carimbo novo a cada religada: sem ele o estoque baixaria pedidos antigos.
        if (($changed['stock_module_enabled'] ?? false) === true) {
            $changed['stock_module_enabled_at'] = now();
        }

        $company->update($changed);

        $newlyEnabled = [];
        foreach (AddonModulePricing::MODULES as $module => $definition) {
            if (($changed[$definition['column']] ?? null) === true) {
                $newlyEnabled[] = $module;
            }
        }

        if ($newlyEnabled !== []) {
            app(SetupProgress::class)->unskipForModules($company, $newlyEnabled);
        }

        if (array_key_exists('pdv_module_enabled', $changed)) {
            $changed['pdv_module_enabled']
                ? UserPermissionService::grantPdvPermissions($company)
                : UserPermissionService::revokePdvPermissions($company);
        }

        if (($changed['stock_module_enabled'] ?? null) === false) {
            app(StockService::class)->unblockAllBySupplyForCompany($company->id);
        }
    }

    /** Com o estoque ligado, toda filial do combo PDV + Fiscal o tem (de graça). */
    private function coverComboBranchesWithStock(Company $company): void
    {
        $this->access->flush();

        $hasStock = BranchModule::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('module', 'stock')
            ->exists();

        if (! $hasStock) {
            return;
        }

        foreach ($this->access->activeBranches($company) as $branch) {
            $modules = $this->access->modulesOf($branch->id);

            if (ModuleAccess::stockIncluded($modules) && ! array_key_exists('stock', $modules)) {
                BranchModule::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'module' => 'stock',
                    'enabled_at' => now(),
                ]);
            }
        }
    }

    /**
     * Cortesia herdada não vira brecha: ao sair uma linha cobrada, uma cortesia do mesmo módulo
     * em outra filial passa a ser a cobrada, e a mensalidade fica igual.
     *
     * @param  list<string>  $remove
     * @return array{remove: array<int, list<string>>, promote: array<int, list<string>>}
     */
    private function plan(Branch $branch, array $remove, bool $promote): array
    {
        $plan = ['remove' => $remove === [] ? [] : [$branch->id => $remove], 'promote' => []];

        if (! $promote) {
            return $plan;
        }

        $mine = $this->access->modulesOf($branch->id);
        $company = $this->company($branch);

        foreach ($remove as $module) {
            if (! $this->billable($module, $mine)) {
                continue;
            }

            $candidate = $this->access->activeBranches($company)->first(function (Branch $other) use ($branch, $module) {
                $modules = $this->access->modulesOf($other->id);

                return $other->id !== $branch->id
                    && ($modules[$module] ?? false) === true
                    && ! ($module === 'stock' && ModuleAccess::stockIncluded($modules));
            });

            if ($candidate) {
                $plan['promote'][$candidate->id][] = $module;
            }
        }

        return $plan;
    }

    /** @param  array<string, bool>  $modules */
    private function billable(string $module, array $modules): bool
    {
        return ($modules[$module] ?? true) === false
            && ! ($module === 'stock' && ModuleAccess::stockIncluded($modules));
    }

    /** @param  list<string>  $modules */
    private function rows(int $companyId, int $branchId, array $modules): \Illuminate\Database\Eloquent\Builder
    {
        return BranchModule::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->whereIn('module', $modules);
    }

    private function company(Branch $branch): Company
    {
        return Company::findOrFail($branch->company_id);
    }

    private function assertModule(string $module): void
    {
        if (! array_key_exists($module, AddonModulePricing::MODULES)) {
            throw new InvalidArgumentException("Módulo desconhecido: {$module}");
        }
    }
}

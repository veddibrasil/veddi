<?php

namespace App\Services\Company;

use App\Enums\Plan;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PaymentTerminal;
use App\Support\Modules\ModuleAccess;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Preço mensal do que soma ao plano: módulos (PDV, Fiscal, Garçom, Totem e Estoque Geral), uma vez
 * por filial que o contrata, filiais extras e maquininhas vinculadas. Fonte única para a tela de assinatura e para o
 * CreateAsaasSubscription — o valor sempre vem do config, nunca do cliente.
 */
class AddonModulePricing
{
    /** módulo => [coluna em companies, chave de config, rótulo na fatura] */
    public const MODULES = [
        'pdv' => ['column' => 'pdv_module_enabled', 'config' => 'pdv.addon_monthly_price', 'default' => 99.00, 'label' => 'Módulo PDV'],
        'fiscal' => ['column' => 'fiscal_notes_enabled', 'config' => 'fiscal.addon_monthly_price', 'default' => 149.00, 'label' => 'Módulo Fiscal'],
        'waiter' => ['column' => 'waiter_module_enabled', 'config' => 'waiter.addon_monthly_price', 'default' => 99.00, 'label' => 'Módulo Garçom'],
        // Preço por filial (não por aparelho); o limite de totens por filial fica em kiosk.max_per_branch.
        'kiosk' => ['column' => 'kiosk_module_enabled', 'config' => 'kiosk.addon_monthly_price', 'default' => 199.00, 'label' => 'Módulo Totem'],
        // Avulso R$ 49,00/mês; incluso gratuitamente para quem tem Módulo PDV + Módulo Fiscal ativos.
        'stock' => ['column' => 'stock_module_enabled', 'config' => 'stock.addon_monthly_price', 'default' => 49.00, 'label' => 'Módulo Estoque Geral'],
        // Financeiro do lojista (docs/plano-modulo-financeiro.md §15): por filial, como os outros.
        'delivery' => ['column' => 'delivery_module_enabled', 'config' => 'delivery.addon_monthly_price', 'default' => 49.00, 'label' => 'Entregas próprias'],
        'finance' => ['column' => 'finance_module_enabled', 'config' => 'finance.addon_monthly_price', 'default' => 49.00, 'label' => 'Módulo Financeiro'],
    ];

    public static function price(string $module): float
    {
        $definition = self::MODULES[$module];

        return (float) config($definition['config'], $definition['default']);
    }

    /**
     * Estoque Geral incluso de graça em alguma filial (PDV + Fiscal na mesma filial).
     */
    public static function isIncludedByBundle(string $module, Company $company): bool
    {
        return $module === 'stock' && $company->hasStockIncludedByBundle();
    }

    /** Preço do módulo numa filial desta empresa (R$ 0,00 quando incluso em combo). */
    public static function effectivePrice(string $module, Company $company): float
    {
        return self::isIncludedByBundle($module, $company) ? 0.0 : self::price($module);
    }

    /** Alguma filial tem o módulo (contratado ou incluso por combo). */
    public static function hasAccess(string $module, Company $company): bool
    {
        return (bool) $company->{self::MODULES[$module]['column']} || self::isIncludedByBundle($module, $company);
    }

    /**
     * Agregado da empresa: o módulo está ligado em alguma filial.
     *
     * @return array<string, bool>
     */
    public static function enabledModules(Company $company): array
    {
        return array_map(fn (array $definition) => (bool) $company->{$definition['column']}, self::MODULES);
    }

    /**
     * Módulos das filiais ativas, com sobrescritas para simular a fatura depois de contratar ou
     * cancelar: filial => módulo => true (contratado e pago) | 'complimentary' (cortesia) |
     * false (sem o módulo).
     *
     * @param  array<int, array<string, bool|string>>  $overrides
     * @return array<int, array<string, bool>> filial => módulo => é cortesia
     */
    public static function branchState(Company $company, array $overrides = []): array
    {
        $access = app(ModuleAccess::class);
        $state = [];

        foreach ($access->activeBranches($company) as $branch) {
            $modules = $access->modulesOf($branch->id);

            foreach ($overrides[$branch->id] ?? [] as $module => $enabled) {
                if ($enabled === 'complimentary') {
                    $modules[$module] = true;
                } elseif ($enabled) {
                    $modules[$module] = false;
                } else {
                    unset($modules[$module]);
                }
            }

            $state[$branch->id] = $modules;
        }

        return $state;
    }

    /**
     * Quantas filiais pagam cada módulo (fora cortesia e estoque incluso por combo).
     *
     * @param  array<int, array<string, bool|string>>  $overrides
     * @param  array<string, array<string, bool>>  $plannedBranchModules  filial planejada => módulo => é cortesia
     * @return array<string, int>
     */
    public static function billableCounts(Company $company, array $overrides = [], array $plannedBranchModules = []): array
    {
        $counts = array_fill_keys(array_keys(self::MODULES), 0);

        foreach ([...array_values(self::branchState($company, $overrides)), ...array_values($plannedBranchModules)] as $modules) {
            foreach ($modules as $module => $complimentary) {
                if (! array_key_exists($module, $counts) || $complimentary || ($module === 'stock' && ModuleAccess::stockIncluded($modules))) {
                    continue;
                }

                $counts[$module]++;
            }
        }

        return $counts;
    }

    public static function terminalPrice(): float
    {
        return (float) config('connecttef.monthly_price', 60);
    }

    /** Maquininhas cobradas da empresa (de uma filial só, quando informada). */
    public static function billableTerminalCount(Company $company, ?int $branchId = null): int
    {
        return PaymentTerminal::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->billable()
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->count();
    }

    /**
     * Tudo que soma à mensalidade base: módulos de cada filial, filiais além das inclusas no plano e
     * maquininhas. `$plan`, `$activeBranches`, `$terminals` e `$plannedBranchModules` simulam a fatura
     * de outro plano ou de outra quantidade de filiais, módulos ou maquininhas.
     *
     * @param  array<int, array<string, bool|string>>  $overrides
     * @param  array<string, array<string, bool>>  $plannedBranchModules
     * @return array{amount: float, description: string}
     */
    public static function extraFor(
        Company $company,
        array $overrides = [],
        ?Plan $plan = null,
        ?int $activeBranches = null,
        ?int $terminals = null,
        array $plannedBranchModules = [],
    ): array {
        $amount = 0.0;
        $parts = [];

        foreach (self::billableCounts($company, $overrides, $plannedBranchModules) as $module => $count) {
            if ($count === 0) {
                continue;
            }

            $amount += $count * self::price($module);
            $parts[] = self::MODULES[$module]['label'].($count > 1 ? " x {$count}" : '');
        }

        $extraBranches = self::extraBranches($company, $plan, $activeBranches);

        if ($extraBranches > 0) {
            $amount += $extraBranches * (float) ($plan ?? $company->plan)->extraBranchPrice();
            $parts[] = "Filiais extras x {$extraBranches}";
        }

        $terminals ??= self::billableTerminalCount($company);

        if ($terminals > 0 && self::terminalPrice() > 0) {
            $amount += $terminals * self::terminalPrice();
            $parts[] = "Maquininhas x {$terminals}";
        }

        return ['amount' => round($amount, 2), 'description' => implode(' + ', $parts)];
    }

    /** Filiais ativas cobradas à parte (só no plano que vende filial extra). */
    public static function extraBranches(Company $company, ?Plan $plan = null, ?int $activeBranches = null): int
    {
        $plan ??= $company->plan;

        if (! $plan instanceof Plan || $plan->extraBranchPrice() === null) {
            return 0;
        }

        return max(0, ($activeBranches ?? self::activeBranchCount($company)) - $plan->includedBranches());
    }

    public static function activeBranchCount(Company $company): int
    {
        // Fora do tenant (job, super admin): empresa sempre explícita.
        return Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)->count();
    }

    /**
     * Valor de uma mensalidade proporcional aos dias que faltam até o próximo
     * vencimento da assinatura (o ciclo é o mês que termina nesse vencimento).
     */
    public static function prorate(float $monthlyAmount, CarbonInterface $today, CarbonInterface $nextDueDate): float
    {
        $dueDate = CarbonImmutable::instance($nextDueDate)->startOfDay();
        $cycleDays = max(1, (int) round($dueDate->subMonthNoOverflow()->diffInDays($dueDate)));
        $remainingDays = (int) round(CarbonImmutable::instance($today)->startOfDay()->diffInDays($dueDate, false));
        $remainingDays = max(0, min($cycleDays, $remainingDays));

        return round($monthlyAmount * $remainingDays / $cycleDays, 2);
    }
}

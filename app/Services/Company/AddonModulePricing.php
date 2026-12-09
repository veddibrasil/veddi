<?php

namespace App\Services\Company;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Preço mensal dos módulos adicionais (PDV, Fiscal, Garçom, Totem e Estoque Geral) cobrados na
 * mesma fatura da assinatura do plano. Fonte única para a tela de assinatura e para o
 * CreateAsaasSubscription — o valor sempre vem do config, nunca do cliente.
 */
class AddonModulePricing
{
    /** módulo => [coluna em companies, chave de config, rótulo na fatura] */
    public const MODULES = [
        'pdv' => ['column' => 'pdv_module_enabled', 'config' => 'pdv.addon_monthly_price', 'default' => 99.00, 'label' => 'Módulo PDV'],
        'fiscal' => ['column' => 'fiscal_notes_enabled', 'config' => 'fiscal.addon_monthly_price', 'default' => 149.00, 'label' => 'Módulo Fiscal'],
        'waiter' => ['column' => 'waiter_module_enabled', 'config' => 'waiter.addon_monthly_price', 'default' => 99.00, 'label' => 'Módulo Garçom'],
        // Preço por empresa (não por aparelho); o limite de totens fica em kiosk.max_per_company.
        'kiosk' => ['column' => 'kiosk_module_enabled', 'config' => 'kiosk.addon_monthly_price', 'default' => 199.00, 'label' => 'Módulo Totem'],
        // Avulso R$ 49,00/mês; incluso gratuitamente para quem tem Módulo PDV + Módulo Fiscal ativos.
        'stock' => ['column' => 'stock_module_enabled', 'config' => 'stock.addon_monthly_price', 'default' => 49.00, 'label' => 'Módulo Estoque Geral'],
    ];

    public static function price(string $module): float
    {
        $definition = self::MODULES[$module];

        return (float) config($definition['config'], $definition['default']);
    }

    public static function moduleAmount(string $module): float
    {
        return self::price($module);
    }

    public static function override(string $module): bool
    {
        return true;
    }

    /**
     * Indica se o módulo está incluso gratuitamente por combinação de outros módulos
     * (atualmente: Estoque Geral é grátis quando PDV + Fiscal estão ativos).
     *
     * @param  array<string, bool|int>  $overrides
     */
    public static function isIncludedByBundle(string $module, Company $company, array $overrides = []): bool
    {
        return self::isIncludedInState($module, self::enabledModules($company, $overrides));
    }

    /**
     * Preço efetivo do módulo para a empresa (R$ 0,00 quando incluso em combo).
     *
     * @param  array<string, bool|int>  $overrides
     */
    public static function effectivePrice(string $module, Company $company, array $overrides = []): float
    {
        return self::isIncludedByBundle($module, $company, $overrides) ? 0.0 : self::price($module);
    }

    /**
     * Indica se a empresa tem direito ao módulo (contratado diretamente ou incluso por combo).
     *
     * @param  array<string, bool|int>  $overrides
     */
    public static function hasAccess(string $module, Company $company, array $overrides = []): bool
    {
        $enabled = self::enabledModules($company, $overrides);

        return ($enabled[$module] ?? false) || self::isIncludedInState($module, $enabled);
    }

    /**
     * Módulos ativos da empresa, com sobrescritas para simular a fatura depois
     * de ativar ou cancelar algum deles.
     *
     * @param  array<string, bool|int>  $overrides
     * @return array<string, bool>
     */
    public static function enabledModules(Company $company, array $overrides = []): array
    {
        $enabled = [];

        foreach (self::MODULES as $module => $definition) {
            $enabled[$module] = array_key_exists($module, $overrides)
                ? (bool) $overrides[$module]
                : (bool) $company->{$definition['column']};
        }

        return $enabled;
    }

    /**
     * @param  array<string, bool|int>  $overrides
     * @return array{amount: float, description: string}
     */
    public static function extraFor(Company $company, array $overrides = []): array
    {
        $enabled = self::enabledModules($company, $overrides);
        $amount = 0.0;
        $parts = [];

        foreach ($enabled as $module => $isEnabled) {
            if (! $isEnabled || self::isIncludedInState($module, $enabled)) {
                continue;
            }

            $amount += self::price($module);
            $parts[] = self::MODULES[$module]['label'];
        }

        return ['amount' => $amount, 'description' => implode(' + ', $parts)];
    }

    /**
     * @param  array<string, bool>  $enabled
     */
    private static function isIncludedInState(string $module, array $enabled): bool
    {
        return $module === 'stock'
            && ($enabled['pdv'] ?? false)
            && ($enabled['fiscal'] ?? false);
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

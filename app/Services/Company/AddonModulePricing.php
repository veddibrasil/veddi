<?php

namespace App\Services\Company;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Preço mensal dos módulos adicionais (PDV, Fiscal, Garçom, Maquininha Integrada) cobrados na
 * mesma fatura da assinatura do plano. Fonte única para a tela de assinatura e para o
 * CreateAsaasSubscription — o valor sempre vem do config, nunca do cliente.
 *
 * A Maquininha Integrada é o único módulo com quantidade: a base inclui uma maquininha e cada
 * licença extra soma `card_terminal.extra_terminal_price`. Nos overrides, ela aceita um int (licenças)
 * no lugar do bool dos demais.
 */
class AddonModulePricing
{
    public const CARD_TERMINAL = 'card_terminal';

    /** módulo => [coluna em companies, chave de config, rótulo na fatura] */
    public const MODULES = [
        'pdv' => ['column' => 'pdv_module_enabled', 'config' => 'pdv.addon_monthly_price', 'default' => 99.00, 'label' => 'Módulo PDV'],
        'fiscal' => ['column' => 'fiscal_notes_enabled', 'config' => 'fiscal.addon_monthly_price', 'default' => 149.00, 'label' => 'Módulo Fiscal'],
        'waiter' => ['column' => 'waiter_module_enabled', 'config' => 'waiter.addon_monthly_price', 'default' => 99.00, 'label' => 'Módulo Garçom'],
        'card_terminal' => ['column' => 'card_terminal_module_enabled', 'config' => 'card_terminal.addon_monthly_price', 'default' => 59.90, 'label' => 'Módulo Maquininha Integrada'],
    ];

    public static function price(string $module): float
    {
        $definition = self::MODULES[$module];

        return (float) config($definition['config'], $definition['default']);
    }

    /**
     * Valor do módulo sozinho. Para a maquininha, depende das licenças (base + extras).
     */
    public static function moduleAmount(string $module, int $licenses = 1): float
    {
        if ($module !== self::CARD_TERMINAL) {
            return self::price($module);
        }

        return self::cardTerminalAmount($licenses);
    }

    /** Base + licenças acima das incluídas no plano. */
    public static function cardTerminalAmount(int $licenses): float
    {
        $included = (int) config('card_terminal.included_terminals', 1);
        $extraTerminals = max(0, $licenses - $included);

        return round(self::price(self::CARD_TERMINAL) + $extraTerminals * (float) config('card_terminal.extra_terminal_price', 29.90), 2);
    }

    /** Valor de override que liga o módulo: int (licenças) para a maquininha, true para os demais. */
    public static function override(string $module, int $licenses = 1): bool|int
    {
        return $module === self::CARD_TERMINAL ? $licenses : true;
    }

    /**
     * Módulos ativos da empresa, com sobrescritas para simular a fatura depois
     * de ativar (true / licenças) ou cancelar (false / 0) algum deles.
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
     * Licenças da maquininha que valem na simulação: 0 com o módulo desligado, senão as informadas
     * (no override ou as da empresa), com mínimo de 1.
     *
     * @param  array<string, bool|int>  $overrides
     */
    public static function licensesFor(Company $company, array $overrides = []): int
    {
        if (! self::enabledModules($company, $overrides)[self::CARD_TERMINAL]) {
            return 0;
        }

        $licenses = array_key_exists(self::CARD_TERMINAL, $overrides) && is_int($overrides[self::CARD_TERMINAL])
            ? $overrides[self::CARD_TERMINAL]
            : (int) $company->card_terminal_licenses;

        return max(1, $licenses);
    }

    /**
     * @param  array<string, bool|int>  $overrides
     * @return array{amount: float, description: string}
     */
    public static function extraFor(Company $company, array $overrides = []): array
    {
        $amount = 0.0;
        $parts = [];

        foreach (self::enabledModules($company, $overrides) as $module => $enabled) {
            if (! $enabled) {
                continue;
            }

            if ($module === self::CARD_TERMINAL) {
                $licenses = self::licensesFor($company, $overrides);
                $amount += self::cardTerminalAmount($licenses);
                $parts[] = self::MODULES[$module]['label']." ({$licenses} ".($licenses === 1 ? 'maquininha' : 'maquininhas').')';

                continue;
            }

            $amount += self::price($module);
            $parts[] = self::MODULES[$module]['label'];
        }

        return ['amount' => $amount, 'description' => implode(' + ', $parts)];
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

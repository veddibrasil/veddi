<?php

namespace App\Support\Finance;

use App\Http\Middleware\CheckCompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Support\Navigation\NavigationGroups;

/**
 * Abas do módulo Financeiro que o usuário realmente pode abrir (mesmas regras das rotas e das telas).
 * Par do StockNavigation: a sidebar tem um único item "Financeiro" e as abas ficam dentro das telas.
 */
class FinanceNavigation
{
    /**
     * Agrupamento das abas em dois níveis (grupo → abas). A ordem plana das abas é a ordem dos grupos.
     *
     * @var array<string, array{label: string, icon: string, keys: list<string>}>
     */
    private const GROUPS = [
        'overview' => ['label' => 'Visão geral', 'icon' => 'chart-pie', 'keys' => ['dashboard']],
        'daily' => ['label' => 'Dia a dia', 'icon' => 'arrows-right-left', 'keys' => ['payables', 'receivables', 'sales-receivables']],
        'banks' => ['label' => 'Bancos', 'icon' => 'building-library', 'keys' => ['accounts', 'reconciliation', 'marketplace-settlements']],
        'reports' => ['label' => 'Resultados', 'icon' => 'chart-bar', 'keys' => ['dre', 'cash-flow', 'channel-results']],
        'tax' => ['label' => 'Impostos e contador', 'icon' => 'receipt-percent', 'keys' => ['taxes', 'accountant']],
        'settings' => ['label' => 'Configuração', 'icon' => 'adjustments-horizontal', 'keys' => ['settings']],
    ];

    /**
     * Abas agrupadas (só grupos com ao menos uma aba liberada ao usuário).
     *
     * @return array<string, array{label: string, icon: string, tabs: array<string, array{label: string, route: string, icon: string}>}>
     */
    public static function groups(?User $user, ?Company $company): array
    {
        return NavigationGroups::build(self::GROUPS, self::tabs($user, $company));
    }

    /**
     * @return array<string, array{label: string, route: string, icon: string}>
     */
    public static function tabs(?User $user, ?Company $company): array
    {
        if (! $user || ! $company || ! $company->hasFinanceModule()) {
            return [];
        }

        $isSuperAdmin = $user->isSuperAdmin();
        $can = fn (string $perm): bool => $isSuperAdmin || $user->hasPermission($perm, $company);

        if (! $can('finance.view')) {
            return [];
        }

        if (! $isSuperAdmin && ! CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager', 'contador'])) {
            return [];
        }

        $companyWide = $isSuperAdmin || ! $user->lockedBranchId($company);

        $tabs = [
            'dashboard' => ['label' => 'Painel', 'route' => 'admin.finance.dashboard', 'icon' => 'chart-pie'],
            'payables' => ['label' => 'Contas a pagar', 'route' => 'admin.finance.payables', 'icon' => 'arrow-up-tray'],
            'receivables' => ['label' => 'Contas a receber', 'route' => 'admin.finance.receivables', 'icon' => 'arrow-down-tray'],
            'sales-receivables' => ['label' => 'Recebíveis', 'route' => 'admin.finance.sales-receivables', 'icon' => 'banknotes'],
            'accounts' => ['label' => 'Contas', 'route' => 'admin.finance.accounts', 'icon' => 'building-library'],
        ];

        if ($can('finance.reconcile')) {
            $tabs['reconciliation'] = ['label' => 'Conciliação', 'route' => 'admin.finance.reconciliation', 'icon' => 'scale'];
            if ($companyWide) {
                $tabs['marketplace-settlements'] = ['label' => 'Repasses', 'route' => 'admin.finance.marketplace-settlements', 'icon' => 'receipt-refund'];
            }
        }

        if ($can('finance.reports')) {
            $tabs['dre'] = ['label' => 'DRE', 'route' => 'admin.finance.dre', 'icon' => 'chart-bar'];
            $tabs['cash-flow'] = ['label' => 'Fluxo de caixa', 'route' => 'admin.finance.cash-flow', 'icon' => 'presentation-chart-line'];
            $tabs['channel-results'] = ['label' => 'Por canal', 'route' => 'admin.finance.channel-results', 'icon' => 'squares-2x2'];

            if ($companyWide) {
                $tabs['taxes'] = ['label' => 'Impostos', 'route' => 'admin.finance.taxes', 'icon' => 'receipt-percent'];
            }
        }

        if ($can('finance.export') && $companyWide) {
            $tabs['accountant'] = ['label' => 'Contador', 'route' => 'admin.finance.accountant', 'icon' => 'briefcase'];
        }

        if ($can('finance.manage') && $companyWide) {
            $tabs['settings'] = ['label' => 'Taxas e repasses', 'route' => 'admin.finance.settings', 'icon' => 'adjustments-horizontal'];
        }

        return $tabs;
    }

    /** Primeira tela que o usuário abre (link único da sidebar). */
    public static function primaryRoute(?User $user, ?Company $company): ?string
    {
        $tabs = self::tabs($user, $company);

        return $tabs === [] ? null : reset($tabs)['route'];
    }
}

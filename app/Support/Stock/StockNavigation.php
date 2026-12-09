<?php

namespace App\Support\Stock;

use App\Http\Middleware\CheckCompanyRole;
use App\Models\Company;
use App\Models\User;

class StockNavigation
{
    /**
     * Abas operacionais do módulo de estoque que o usuário realmente pode abrir
     * (mesmas regras de papel das rotas e de permissão dos componentes).
     *
     * @return array<string, array{label: string, route: string, icon: string}>
     */
    public static function tabs(?User $user, ?Company $company): array
    {
        if (! $user || ! $company) {
            return [];
        }

        $isSuperAdmin = $user->isSuperAdmin();
        $isCompanyAdmin = $isSuperAdmin || $user->isCompanyAdmin($company);
        $can = fn (string $perm): bool => $isSuperAdmin || $user->hasPermission($perm, $company);

        $allowsAdminOrManager = $isSuperAdmin || CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager']);
        $allowsCountOrLoss = $isSuperAdmin || CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager', 'cozinha', 'bar']);
        $allowsMovements = $isSuperAdmin || CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager', 'caixa']);
        $hasSupplyModule = $company->canUseSupplyStock() && $company->stock_module_enabled;

        $tabs = [];

        if (! $hasSupplyModule) {
            if ($allowsAdminOrManager && $can('stock.view')) {
                $tabs['products'] = [
                    'label' => 'Produtos',
                    'route' => 'admin.stock.index',
                    'icon' => 'shopping-bag',
                ];
            }

            if ($isCompanyAdmin && $company->canUseSupplyStock()) {
                $tabs['settings'] = [
                    'label' => 'Ajustes',
                    'route' => 'admin.stock.settings',
                    'icon' => 'cog-6-tooth',
                ];
            }

            return $tabs;
        }

        if ($allowsAdminOrManager && ($can('supplies.manage') || $can('supplies.view') || $can('stock.view'))) {
            $tabs['items'] = [
                'label' => 'Itens',
                'route' => 'admin.stock.index',
                'icon' => 'archive-box',
            ];
        }

        if ($allowsAdminOrManager && $can('stock.view')) {
            $tabs['products'] = [
                'label' => 'Revenda',
                'route' => 'admin.stock.products',
                'icon' => 'shopping-bag',
            ];
        }

        if ($allowsAdminOrManager && $can('supplies.view')) {
            $tabs['suppliers'] = [
                'label' => 'Fornecedores',
                'route' => 'admin.stock.suppliers',
                'icon' => 'truck',
            ];
        }

        if ($allowsAdminOrManager && ($can('supplies.receive') || $can('supplies.view'))) {
            $tabs['entries'] = [
                'label' => 'Entradas',
                'route' => 'admin.stock.entries',
                'icon' => 'inbox-arrow-down',
            ];
        }

        if ($allowsAdminOrManager && $can('supplies.view')) {
            $tabs['shopping'] = [
                'label' => 'Lista de compras',
                'route' => 'admin.stock.shopping',
                'icon' => 'shopping-cart',
            ];
        }

        if ($allowsCountOrLoss && ($can('supplies.count') || $can('supplies.view'))) {
            $tabs['counts'] = [
                'label' => 'Contagem',
                'route' => 'admin.stock.counts',
                'icon' => 'calculator',
            ];
        }

        if ($allowsCountOrLoss && ($can('supplies.loss') || $can('supplies.view'))) {
            $tabs['losses'] = [
                'label' => 'Perdas',
                'route' => 'admin.stock.losses',
                'icon' => 'trash',
            ];
        }

        if ($allowsMovements && $can('supplies.view')) {
            $tabs['movements'] = [
                'label' => 'Extrato',
                'route' => 'admin.stock.movements',
                'icon' => 'list-bullet',
            ];
        }

        if ($allowsAdminOrManager && $can('supplies.view')) {
            $tabs['coverage'] = [
                'label' => 'Fichas pendentes',
                'route' => 'admin.stock.coverage',
                'icon' => 'clipboard-document-check',
            ];
        }

        if (self::canViewCostReports($user, $company)) {
            $tabs['cost-reports'] = [
                'label' => 'Relatórios de custo',
                'route' => 'admin.stock.cost-reports',
                'icon' => 'chart-bar',
            ];
        }

        if ($isCompanyAdmin) {
            $tabs['settings'] = [
                'label' => 'Ajustes',
                'route' => 'admin.stock.settings',
                'icon' => 'cog-6-tooth',
            ];
        }

        return $tabs;
    }

    /**
     * Primeira rota operacional de estoque acessível ao usuário (link principal da sidebar).
     */
    public static function primaryRoute(?User $user, ?Company $company): ?string
    {
        $tabs = self::tabs($user, $company);

        if ($tabs === []) {
            return null;
        }

        return reset($tabs)['route'];
    }

    /**
     * Segundo link opcional na sidebar: Relatórios de custo (E5).
     */
    public static function canViewCostReports(?User $user, ?Company $company): bool
    {
        if (! $user || ! $company) {
            return false;
        }

        if (! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
            return false;
        }

        if (! $user->isSuperAdmin() && ! CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager'])) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->hasPermission('supplies.manage', $company)
            || $user->hasPermission('supplies.receive', $company);
    }
}

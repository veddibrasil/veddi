<?php

namespace App\Support\Stock;

use App\Http\Middleware\CheckCompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Support\Modules\ModuleAccess;
use App\Support\Navigation\NavigationGroups;

class StockNavigation
{
    /**
     * Agrupamento das abas em dois níveis (grupo → abas). A ordem plana das abas é a ordem dos grupos.
     *
     * @var array<string, array{label: string, icon: string, keys: list<string>}>
     */
    private const GROUPS = [
        'catalog' => ['label' => 'Cadastros', 'icon' => 'archive-box', 'keys' => ['items', 'products', 'suppliers']],
        'purchasing' => ['label' => 'Compras', 'icon' => 'shopping-cart', 'keys' => ['entries', 'shopping', 'quotes']],
        'control' => ['label' => 'Controle', 'icon' => 'clipboard-document-check', 'keys' => ['counts', 'losses', 'movements', 'coverage']],
        'costs' => ['label' => 'Custos', 'icon' => 'chart-bar', 'keys' => ['cost-reports']],
        'settings' => ['label' => 'Ajustes', 'icon' => 'cog-6-tooth', 'keys' => ['settings']],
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
     * Abas operacionais do módulo de estoque que o usuário realmente pode abrir
     * (mesmas regras de papel das rotas e de permissão dos componentes).
     *
     * @return array<string, array{label: string, route: string, icon: string, also?: list<string>}>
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
        $lockedBranchId = $user->lockedBranchId($company);
        $hasBranchSupplyModule = $lockedBranchId === null || app(ModuleAccess::class)->has($lockedBranchId, 'stock');
        $hasSupplyModule = $company->canUseSupplyStock() && $company->stock_module_enabled && $hasBranchSupplyModule;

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

            if (config('stock.quotes_enabled', true)) {
                $tabs['quotes'] = [
                    'label' => 'Cotações',
                    'route' => 'admin.stock.quotes',
                    'icon' => 'document-text',
                ];
            }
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

        $lockedBranchId = $user->lockedBranchId($company);
        if ($lockedBranchId !== null && ! app(ModuleAccess::class)->has($lockedBranchId, 'stock')) {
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

<?php

namespace App\Support\Navigation;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Finance\FinanceNavigation;
use App\Support\Stock\StockNavigation;
use Illuminate\Support\Collection;

/**
 * Telas que a sidebar não lista (abas do Financeiro e do Estoque, seções de cada filial, atalhos de criação)
 * mas que a busca do painel (Ctrl+K) precisa achar. Usa as mesmas regras de acesso da navegação.
 */
class PaletteIndex
{
    /**
     * @param  Collection<int, Branch>  $branches  filiais que a sidebar já deixaria o usuário abrir
     * @return list<array{label: string, url: string}>
     */
    public static function entries(User $user, Company $company, Collection $branches, bool $canCreateBranch = false, bool $canImportMenu = false): array
    {
        $entries = [];

        foreach (FinanceNavigation::tabs($user, $company) as $tab) {
            $entries[] = ['label' => 'Financeiro › '.$tab['label'], 'url' => route($tab['route'])];
        }

        foreach (StockNavigation::tabs($user, $company) as $tab) {
            $entries[] = ['label' => 'Estoque › '.$tab['label'], 'url' => route($tab['route'])];
        }

        foreach ($branches as $branch) {
            foreach (BranchSections::items($branch) as $section => $item) {
                $entries[] = ['label' => $branch->name.' › '.$item['label'], 'url' => route('admin.branches.'.$section, $branch)];
            }
        }

        if ($canCreateBranch) {
            $entries[] = ['label' => 'Nova filial', 'url' => route('admin.branches.create')];
        }

        if ($canImportMenu) {
            $entries[] = ['label' => 'Importar cardápio', 'url' => route('admin.products.import')];
        }

        if (\App\Support\CompanyFeature::enabled('delivery', $company->id)
            && $user->canAccessDashboard($company)
            && $user->hasPermission('orders.update', $company)
            && $user->canReachModule($company, 'delivery')) {
            $entries[] = ['label' => 'Despacho', 'url' => route('admin.delivery.dispatch')];
        }

        if (\App\Support\CompanyFeature::enabled('reviews', $company->id)
            && $user->canAccessDashboard($company)
            && $user->hasPermission('orders.view', $company)) {
            $entries[] = ['label' => 'Avaliações', 'url' => route('admin.reviews.index')];
        }

        if (\App\Support\CompanyFeature::enabled('manager', $company->id)
            && $user->canAccessDashboard($company)
            && $user->hasPermission('orders.view', $company)) {
            $entries[] = ['label' => 'App do gestor', 'url' => route('manager.home')];
        }

        if (\App\Support\CompanyFeature::enabled('kds', $company->id)
            && $user->hasPermission('orders.update', $company)
            && $user->roleForCompany($company) !== 'entrega') {
            $role = $user->roleForCompany($company);
            foreach (in_array($role, ['cozinha', 'bar'], true) ? [$role] : ['cozinha', 'bar'] as $station) {
                $entries[] = ['label' => 'TV · '.ucfirst($station), 'url' => route('admin.orders.kds', $station)];
            }
        }

        return $entries;
    }
}

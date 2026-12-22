<?php

namespace App\Services\Ai;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\Crm\CrmAccess;
use App\Support\CompanyFeature;
use App\Support\Finance\FinanceNavigation;
use App\Support\Navigation\BranchSections;
use App\Support\Stock\StockNavigation;

/** Só as telas autorizadas podem fornecer diagnósticos privados ou atalhos ao histórico. */
final class GuideAccess
{
    // ai_messages.tool tem 30 caracteres.
    public static function topic(string $screen): string
    {
        return $screen === 'finance.marketplace-settlements' ? 'finance.settlements' : $screen;
    }

    public static function links(User $user, Company $company, Branch $branch): array
    {
        if ((int) $branch->company_id !== (int) $company->id || ! $user->canAccessBranch($company, $branch->id)) {
            return [];
        }

        $admin = $user->isCompanyAdmin($company);
        $can = fn ($permission) => $user->hasPermission($permission, $company);
        $feature = fn ($name) => CompanyFeature::enabled($name, $company->id);
        $pdv = $company->pdv_module_enabled && $branch->hasModule('pdv');
        $links = ['orders.index' => route('admin.orders.index')];
        $screens = [
            'orders.report' => $can('orders.report'),
            'reports.chat-funnel' => $can('orders.report'),
            'reports.menu-engineering' => $can('orders.report'),
            'reports.sold-items' => $admin && $can('orders.report'),
            'reservations.index' => $feature('reservations'),
            'reviews.index' => $feature('reviews'),
            'delivery.dispatch' => $feature('delivery') && $can('orders.update') && $branch->hasModule('delivery'),
            'products.pauses' => $user->canPauseProducts($company),
            'pdv' => $pdv && ($can('pdv.operate') || $can('pdv.sell')),
            'pdv.report' => $pdv && $can('pdv.operate'),
            'pdv.service-charges' => $pdv && ($can('pdv.operate') || $can('finance.manage')),
            'pdv.tabs' => $pdv && ($can('pdv.operate') || ($can('pdv.waiter_operate') && $branch->hasModule('waiter'))),
            'pdv.checkout' => $pdv && ($can('pdv.operate') || $can('pdv.sell')),
            'fiscal.notes' => $company->canUseFiscalNotes() && $branch->hasModule('fiscal') && $can('fiscal.view'),
        ];
        if (! $user->isBranchScoped($company) || $user->isBranchManager($company)) {
            foreach (['products', 'categories', 'coupons'] as $module) {
                $screens[$module.'.index'] = $can($module.'.view');
            }
            $screens['products.import'] = $can('products.create');
            $screens['products.bulk-edit'] = $screens['products.channel-prices'] = $can('products.update');
        }
        if ($admin) {
            $screens += [
                'crm.customers' => CrmAccess::enabledFor($company) && $can('crm.view'),
                'crm.campaigns' => CrmAccess::enabledFor($company) && $can('crm.campaigns'),
                'settings' => $can('company.settings'),
                'settings.api' => $company->canUseExternalApi(),
                'settings.whatsapp' => true,
                'integrations.index' => $company->canUseMarketplaceIntegrations(),
                'settings.ifood' => $company->canUseIfoodIntegration(),
                'settings.99food' => $company->canUseFood99Integration(),
                'settings.keeta' => $company->canUseKeetaIntegration(),
                'kiosks.index' => $company->canUseKiosk() && $branch->hasModule('kiosk'),
                'users.index' => $can('users.view'),
                'roles.index' => $can('roles.manage'),
                'team.schedules' => $feature('team') && $can('users.manage'),
                'billing' => true,
            ];
        }
        foreach (array_filter($screens) as $screen => $_) {
            $links[$screen] = $screen === 'pdv.service-charges'
                ? route('admin.pdv.service-charges', ['branch' => $branch->id])
                : route('admin.'.$screen);
        }
        if (ContextualHelp::canInspect($user, $company, $branch)) {
            foreach (BranchSections::items($branch) as $section => $_) {
                $links['branches.'.$section] = route('admin.branches.'.$section, $branch);
            }
        }
        foreach ([FinanceNavigation::tabs($user, $company), StockNavigation::tabs($user, $company)] as $tabs) {
            foreach ($tabs as $tab) {
                $screen = substr($tab['route'], 6);
                if (str_starts_with($screen, 'finance.') && ! $branch->hasModule('finance')) {
                    continue;
                }
                $links[self::topic($screen)] = route($tab['route']);
            }
        }

        foreach (['orders.cancel' => 'orders.index', 'pdv.split' => 'pdv.tabs', 'products.options' => 'products.index'] as $key => $parent) {
            if (isset($links[$parent])) {
                $links[$key] = $links[$parent];
            }
        }

        return $links;
    }
}

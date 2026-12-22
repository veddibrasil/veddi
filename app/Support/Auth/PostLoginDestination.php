<?php

namespace App\Support\Auth;

use App\Http\Middleware\CheckCompanyRole;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Para onde levar o usuário depois de autenticar (login, 2FA, verificação de e-mail).
 *
 * Vale a URL que ele tentou abrir antes do login (intended) só se o papel dele puder abri-la;
 * senão vai para a tela principal do papel (User::homeRouteName). Sem isso, um link antigo
 * ou favorito do dashboard levava a cozinha para uma tela que ela não pode ver.
 */
class PostLoginDestination
{
    public static function for(User $user, Request $request): string
    {
        $home = route($user->homeRouteName());
        $intended = $request->session()->pull('url.intended');

        if (! is_string($intended) || $intended === '' || ! self::canReach($user, $request, $intended)) {
            return $home;
        }

        return $intended;
    }

    public static function canReach(User $user, Request $request, string $url): bool
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return false;
        }

        // Só endereços do próprio site (nunca redirecionar para fora).
        if (isset($parts['host']) && strcasecmp($parts['host'], $request->getHost()) !== 0) {
            return false;
        }

        try {
            $route = app('router')->getRoutes()->match(Request::create($parts['path'] ?? '/', 'GET'));
        } catch (HttpException) {
            return false;
        }

        // Só telas (componentes Livewire ou ponto de entrada do estoque): endpoint de JSON, PDF ou
        // impressão que uma aba velha chamou sem sessão não pode virar o destino do login.
        $action = $route->getActionName();
        $controller = is_string($action) ? strtok($action, '@') : '';
        $isScreen = $controller !== '' && (
            is_subclass_of($controller, \Livewire\Component::class)
            || $controller === \App\Http\Controllers\Admin\StockEntrypointController::class
        );
        if (! $isScreen) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $company = $user->homeCompany();

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if ($middleware === 'super.admin') {
                return false;
            }

            if ($middleware === 'stock.supply') {
                if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
                    return false;
                }
            }

            if (str_starts_with($middleware, 'company.role:')) {
                $roles = explode(',', substr($middleware, strlen('company.role:')));

                if (! $company || ! CheckCompanyRole::allows($user, $company, $roles)) {
                    return false;
                }
            }
        }

        $routeName = (string) $route->getName();

        if (! $company) {
            return ! str_starts_with($routeName, 'admin.');
        }

        // O grupo de rotas é mais amplo que os papéis autorizados a pausar produtos.
        if ($routeName === 'admin.products.pauses') {
            return $user->canPauseProducts($company);
        }

        if ($routeName === 'admin.dashboard') {
            return $user->canAccessDashboard($company);
        }

        // Rotas de PDV não usam company.role; checa módulo e permissão fina.
        if (str_starts_with($routeName, 'admin.pdv')) {
            if (! $user->canReachModule($company, 'pdv')) {
                return false;
            }

            $waiter = $user->canReachModule($company, 'waiter');

            return match ($routeName) {
                'admin.pdv' => $user->hasPermission('pdv.operate', $company)
                    || $user->hasPermission('pdv.sell', $company)
                    || ($waiter && $user->hasPermission('pdv.waiter_operate', $company)),
                'admin.pdv.checkout' => $user->hasPermission('pdv.operate', $company)
                    || $user->hasPermission('pdv.sell', $company),
                'admin.pdv.tabs' => $user->hasPermission('pdv.operate', $company)
                    || ($waiter && $user->hasPermission('pdv.waiter_operate', $company)),
                'admin.pdv.report' => $user->hasPermission('pdv.operate', $company),
                'admin.pdv.card-reconcile' => $user->isCompanyAdmin($company)
                    || $user->hasPermission('pdv.card_terminal_reconcile', $company),
                default => false,
            };
        }

        // Permissões finas dentro de grupos amplos: evita cair direto em 403 pós-login.
        $roleSlug = $user->roleForCompany($company);

        return match ($routeName) {
            'admin.orders.index', 'admin.orders.show' => $user->hasPermission('orders.view', $company),
            'admin.orders.kds' => \App\Support\CompanyFeature::enabled('kds', $company->id)
                && $user->hasPermission('orders.update', $company)
                && $roleSlug !== 'entrega'
                && (! in_array($roleSlug, ['cozinha', 'bar'], true) || ($route->parameter('station') ?? 'cozinha') === $roleSlug),
            'admin.orders.report' => $user->hasPermission('orders.report', $company),
            'admin.reviews.index' => \App\Support\CompanyFeature::enabled('reviews', $company->id)
                && $user->hasPermission('orders.view', $company),
            'admin.delivery.dispatch' => \App\Support\CompanyFeature::enabled('delivery', $company->id)
                && $user->canAccessDashboard($company)
                && $user->canReachModule($company, 'delivery')
                && $user->hasPermission('orders.update', $company),
            'manager.home' => \App\Support\CompanyFeature::enabled('manager', $company->id)
                && $user->canAccessDashboard($company)
                && $user->hasPermission('orders.view', $company),
            'driver.home' => \App\Support\CompanyFeature::enabled('delivery', $company->id)
                && $roleSlug === 'entrega'
                && $user->canReachModule($company, 'delivery')
                && \App\Models\DeliveryDriver::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('user_id', $user->id)
                    ->where('active', true)
                    ->exists(),
            'admin.kiosks.counter' => ! in_array($roleSlug, ['cozinha', 'bar', 'entrega'], true)
                && $user->hasPermission('orders.update', $company),
            'admin.categories.index' => $user->hasPermission('categories.view', $company),
            'admin.products.index', 'admin.products.edit' => $user->hasPermission('products.view', $company),
            'admin.products.create' => $user->hasPermission('products.create', $company),
            'admin.products.recipe' => $user->hasPermission('supplies.manage', $company),
            'admin.branches.index', 'admin.branches.edit' => $user->hasPermission('branches.view', $company),
            'admin.branches.create' => $user->hasPermission('branches.create', $company),
            'admin.coupons.index' => $user->hasPermission('coupons.view', $company),
            'admin.fiscal.control' => $company->canUseFiscalNotes() && $user->hasPermission('fiscal.view', $company),
            'admin.fiscal.notes' => $company->canUseFiscalNotes()
                && ($user->hasPermission('fiscal.view', $company) || $user->hasPermission('fiscal.issue', $company)),
            'admin.fiscal.config' => $company->canUseFiscalNotes() && $user->hasPermission('fiscal.settings', $company),
            'admin.fiscal.templates' => $company->canUseFiscalNotes()
                && \App\Support\Fiscal\FiscalCorrectionLinks::canEditProducts($user, $company),
            'admin.stock.index' => ($company->canUseSupplyStock() && $company->stock_module_enabled)
                ? ($user->hasPermission('stock.view', $company)
                    || $user->hasPermission('supplies.view', $company)
                    || $user->hasPermission('supplies.manage', $company))
                : $user->hasPermission('stock.view', $company),
            'admin.stock.products' => $user->hasPermission('stock.view', $company),
            'admin.stock.suppliers', 'admin.stock.coverage', 'admin.stock.shopping', 'admin.stock.movements' => $user->hasPermission('supplies.view', $company),
            'admin.stock.entries' => $user->hasPermission('supplies.receive', $company) || $user->hasPermission('supplies.view', $company),
            'admin.stock.counts' => $user->hasPermission('supplies.count', $company) || $user->hasPermission('supplies.view', $company),
            'admin.stock.losses' => $user->hasPermission('supplies.loss', $company) || $user->hasPermission('supplies.view', $company),
            'admin.stock.cost-reports' => \App\Support\Stock\StockNavigation::canViewCostReports($user, $company),
            default => true,
        };
    }
}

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

        // Só telas (componentes Livewire): endpoint de JSON, PDF ou impressão que uma aba velha
        // chamou sem sessão não pode virar o destino do login.
        $action = $route->getActionName();
        if (! is_string($action) || ! is_subclass_of($action, \Livewire\Component::class)) {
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

            if (str_starts_with($middleware, 'company.role:')) {
                $roles = explode(',', substr($middleware, strlen('company.role:')));

                if (! $company || ! CheckCompanyRole::allows($user, $company, $roles)) {
                    return false;
                }
            }
        }

        // Pausar produtos é só de caixa, cozinha e bar: o grupo de rotas é mais largo que a tela.
        if ($route->getName() === 'admin.products.pauses' && (! $company || ! $user->canPauseProducts($company))) {
            return false;
        }

        if ($route->getName() === 'admin.dashboard' && (! $company || ! $user->canAccessDashboard($company))) {
            return false;
        }

        return true;
    }
}

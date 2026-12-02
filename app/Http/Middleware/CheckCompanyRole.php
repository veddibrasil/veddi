<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckCompanyRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $user) {
            abort(401);
        }

        // Super admins bypass all role checks
        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        if (! $company) {
            abort(403, 'Acesso não autorizado.');
        }

        if (! self::allows($user, $company, $roles)) {
            abort(403, 'Acesso não autorizado.');
        }

        $userRole = $user->roleForCompany($company);

        // Papéis travados na própria filial: bind da filial no container
        if (in_array($userRole, ['branch_manager', 'cozinha', 'caixa', 'bar', 'entrega'])) {
            $branchId = $user->branchIdForCompany($company);
            if ($branchId) {
                app()->instance('current.branch', Branch::find($branchId));
            }
        }

        return $next($request);
    }

    /**
     * O papel do usuário na empresa está entre os aceitos pela rota? Tipos criados pela empresa
     * valem onde a rota aceita branch_manager (a permissão fina é conferida na própria tela).
     * Compartilhado com a validação do destino pós-login (ver User::canReachUrl).
     *
     * @param  list<string>  $roles
     */
    public static function allows(User $user, Company $company, array $roles): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $userRole = $user->roleForCompany($company);

        if (! $userRole) {
            return false;
        }

        if (in_array($userRole, $roles, true)) {
            return true;
        }

        return in_array('branch_manager', $roles, true) && $user->isCustomRole($company);
    }
}

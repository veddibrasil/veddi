<?php

namespace App\Http\Middleware;

use App\Support\Modules\ModuleAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSupplyStockEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
            abort(403, 'O módulo Estoque Geral não está ativo para esta empresa.');
        }

        $lockedBranchId = $request->user()?->lockedBranchId($company);
        if ($lockedBranchId !== null && ! app(ModuleAccess::class)->has($lockedBranchId, 'stock')) {
            abort(403, 'O módulo Estoque Geral não está ativo para esta filial.');
        }

        return $next($request);
    }
}

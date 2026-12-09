<?php

namespace App\Http\Middleware;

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

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFinanceEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company || ! $company->hasFinanceModule()) {
            abort(403, 'O módulo Financeiro não está ativo para esta empresa.');
        }

        return $next($request);
    }
}

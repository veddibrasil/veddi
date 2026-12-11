<?php

namespace App\Http\Middleware;

use App\Exceptions\ExternalApiException;
use App\Models\Company;
use App\Services\ExternalApi\ApiCredentialService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica o sistema externo (API de pedidos e MCP) pela chave Bearer e fixa o tenant:
 * `current.company`, `current.api_credential` e `current.branch` vêm do token, nunca da
 * requisição. Sem sessão. Chave por filial: `current.branch` é a filial da credencial.
 */
class AuthenticateApiCredential
{
    public function __construct(private ApiCredentialService $credentials) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) $request->bearerToken();
        $credential = $plain !== '' ? $this->credentials->findUsable($plain) : null;

        if (! $credential) {
            Log::channel('external_api')->info('API: chave ausente ou inválida', ['ip' => $request->ip()]);

            return ExternalApiException::response('unauthenticated', 'Chave de API ausente, inválida ou revogada.', 401);
        }

        $company = Company::find($credential->company_id);

        if (! $company || ! $company->canUseExternalApi()) {
            return ExternalApiException::response('forbidden', 'A API de pedidos não está liberada para esta empresa.', 403);
        }

        if (! $company->active || (! $company->isActive() && ! $company->isOverdue())) {
            return ExternalApiException::response('company_inactive', 'Esta loja não está ativa no momento.', 403);
        }

        if ($credential->last_used_at === null || $credential->last_used_at->lt(now()->subMinute())) {
            $credential->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        app()->instance('current.company', $company);
        app()->instance('current.api_credential', $credential);

        // Chave por filial: fixa current.branch para que os controllers não precisem de branch_id.
        if ($credential->branch_id && $credential->relationLoaded('branch') && $credential->branch) {
            app()->instance('current.branch', $credential->branch);
        }

        return $next($request);
    }
}

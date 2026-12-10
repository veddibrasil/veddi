<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\Kiosk;
use App\Services\Kiosk\KioskPairingService;
use App\Support\Modules\ModuleAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica o aparelho do totem (cookie ou Bearer com o token pareado) e fixa o tenant:
 * `current.company` e `current.kiosk` vêm do token, nunca da requisição.
 */
class EnsureKioskDevice
{
    public function __construct(private KioskPairingService $pairing) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) ($request->cookie(config('kiosk.token.cookie')) ?: $request->bearerToken());
        $token = $plain !== '' ? $this->pairing->findUsableToken($plain) : null;

        $kiosk = $token ? Kiosk::withoutGlobalScopes()->find($token->kiosk_id) : null;
        $company = $kiosk ? Company::find($kiosk->company_id) : null;

        if (! $kiosk || ! $company || ! $kiosk->isActive() || ! $company->canUseKiosk()
            || ! app(ModuleAccess::class)->has((int) $kiosk->branch_id, 'kiosk')
            || (! $company->isActive() && ! $company->isOverdue())) {
            return $this->deny($request);
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        app()->instance('current.company', $company);
        app()->instance('current.kiosk', $kiosk);
        view()->share('currentCompany', $company);

        return $next($request);
    }

    private function deny(Request $request): Response
    {
        // Sem aparelho válido o app volta para o pareamento (401); página aberta à mão cai na tela de pareamento.
        if ($request->expectsJson() || $request->is('totem/api/*')) {
            return response()->json(['message' => 'Totem não pareado.'], 401);
        }

        return redirect()->route('kiosk.pair');
    }
}

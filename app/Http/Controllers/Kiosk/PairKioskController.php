<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use App\Services\Kiosk\KioskPairingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;

class PairKioskController extends Controller
{
    public function show()
    {
        return view('kiosk.pair');
    }

    public function store(Request $request, KioskPairingService $pairing)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);

        $config = config('kiosk.pairing');
        // Limite por IP e por código digitado (hash: o código nunca fica em chave de cache legível).
        $keys = ['kiosk-pair:ip:'.$request->ip(), 'kiosk-pair:code:'.KioskPairingService::hash($pairing->normalize($data['code']))];

        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, (int) $config['max_attempts'])) {
                return $this->failure($request, 'Muitas tentativas. Aguarde alguns minutos.', 429);
            }
        }

        $paired = $pairing->redeem($data['code']);

        if (! $paired) {
            foreach ($keys as $key) {
                RateLimiter::hit($key, (int) $config['decay_minutes'] * 60);
            }

            return $this->failure($request, 'Código inválido ou vencido.', 422);
        }

        $cookie = Cookie::make(
            name: config('kiosk.token.cookie'),
            value: $paired['token'],
            minutes: (int) config('kiosk.token.ttl_days', 365) * 1440,
            path: '/',
            domain: null,
            secure: $request->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: 'strict',
        );

        // O app nativo guarda o token (Bearer); o navegador usa o cookie HttpOnly.
        return ($request->expectsJson()
            ? response()->json(['token' => $paired['token'], 'kiosk' => $paired['kiosk']->name])
            : redirect()->route('kiosk.app'))->withCookie($cookie);
    }

    private function failure(Request $request, string $message, int $status)
    {
        return $request->expectsJson()
            ? response()->json(['message' => $message], $status)
            : back()->withErrors(['code' => $message]);
    }
}

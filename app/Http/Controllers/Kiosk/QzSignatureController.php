<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use App\Support\Printing\QzSigner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * QZ Tray na máquina do totem (impressão sem diálogo, como no PDV). Só aparelho pareado e configurado
 * para imprimir na própria impressora (middleware kiosk.device fixa current.kiosk).
 */
class QzSignatureController extends Controller
{
    private const SIGN_MAX_PER_MINUTE = 60;

    public function certificate(QzSigner $signer)
    {
        $this->authorizeKiosk();

        $certificate = $signer->certificate();

        abort_unless($certificate !== null, 404);

        return response($certificate, 200, ['Content-Type' => 'text/plain']);
    }

    public function sign(Request $request, QzSigner $signer)
    {
        $this->authorizeKiosk();

        $rateLimitKey = 'qz-sign:kiosk:'.app('current.kiosk')->id;
        abort_if(RateLimiter::tooManyAttempts($rateLimitKey, self::SIGN_MAX_PER_MINUTE), 429);
        RateLimiter::hit($rateLimitKey, 60);

        $toSign = $request->input('request', '');
        abort_unless(is_string($toSign), 422);

        $signature = $signer->sign($toSign);

        abort_unless($signature !== null, 404);

        return response($signature, 200, ['Content-Type' => 'text/plain']);
    }

    private function authorizeKiosk(): void
    {
        abort_unless(app('current.kiosk')->printer_mode === 'device', 403);
    }
}

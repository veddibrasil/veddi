<?php

namespace App\Http\Controllers\Admin\Pdv;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * QZ Tray exige que o site assine cada requisição de impressão com uma chave
 * RSA própria, pra não exibir o prompt de "site não confiável" a cada cupom.
 * O par de chaves não é gerado por este código — precisa existir em
 * storage/app/private/qz/ (private-key.pem + digital-certificate.txt), gerado
 * uma vez por ambiente, de preferência como certificado de ENTIDADE FINAL
 * (CA:FALSE + keyUsage=digitalSignature — formato correto de certificado de
 * assinatura, mesmo não sendo isso que resolve o popup do QZ Tray, ver
 * docs/qz-tray-setup.md) — ex.:
 * `openssl req -x509 -newkey rsa:2048 -keyout storage/app/private/qz/private-key.pem
 * -out storage/app/private/qz/digital-certificate.txt -days 3650 -nodes
 * -subj "/CN=Sua Empresa QZ Tray" -addext "basicConstraints=critical,CA:FALSE"
 * -addext "keyUsage=critical,digitalSignature"`
 * OU via QZ_PRIVATE_KEY/QZ_CERTIFICATE (conteudo em base64) em ambientes sem
 * acesso a shell/filesystem persistente pra rodar o openssl (ex.: Laravel
 * Cloud) — env tem prioridade sobre o arquivo.
 * Sem nenhuma das duas fontes, os dois endpoints retornam 404 e o front
 * trata como "QZ Tray indisponível" sem quebrar o PDV.
 */
class QzTraySignatureController extends Controller
{
    /**
     * Quem imprime pelo QZ Tray: caixa/PDV, garçom (tickets de comanda) e
     * cozinha/bar/entrega (impressão automática de pedidos, via orders.view).
     */
    private const SIGN_PERMISSIONS = ['pdv.operate', 'pdv.waiter_operate', 'orders.view'];

    // O QZ pede uma assinatura por chamada à API (conectar, achar impressora,
    // imprimir): folga para rajada de pedidos, mas sem virar oráculo de assinatura.
    private const SIGN_MAX_PER_MINUTE = 120;

    public function certificate(Request $request)
    {
        // Certificado é público por natureza, mas só quem imprime precisa dele (mesma regra da assinatura).
        $user = $request->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($user && $company && $this->canSign($user, $company), 403);

        $certificate = $this->certificateContents();

        abort_unless($certificate !== null, 404);

        return response($certificate, 200, [
            'Content-Type' => 'text/plain',
            'Content-Disposition' => 'attachment; filename="override.crt"',
        ]);
    }

    public function sign(Request $request)
    {
        // A chave é da plataforma (a mesma para todas as empresas): só assina para
        // quem opera impressão na empresa atual. Antes bastava estar autenticado,
        // inclusive conta sem empresa nenhuma.
        $user = $request->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($user && $company && $this->canSign($user, $company), 403);

        $rateLimitKey = 'qz-sign:'.$user->id;
        abort_if(RateLimiter::tooManyAttempts($rateLimitKey, self::SIGN_MAX_PER_MINUTE), 429);
        RateLimiter::hit($rateLimitKey, 60);

        $toSign = $request->input('request', '');
        abort_unless(is_string($toSign), 422);

        $privateKey = $this->privateKeyContents();

        abort_unless($privateKey !== null, 404);

        $privateKey = openssl_pkey_get_private($privateKey);

        abort_if($privateKey === false, 500, 'Chave privada do QZ Tray inválida.');

        openssl_sign($toSign, $signature, $privateKey, OPENSSL_ALGO_SHA512);

        return response(base64_encode($signature), 200, ['Content-Type' => 'text/plain']);
    }

    private function canSign(User $user, Company $company): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach (self::SIGN_PERMISSIONS as $permission) {
            if ($user->hasPermission($permission, $company)) {
                return true;
            }
        }

        return false;
    }

    private function privateKeyContents(): ?string
    {
        if ($encoded = config('services.qz.private_key')) {
            return base64_decode($encoded);
        }

        $path = storage_path('app/private/qz/private-key.pem');

        return is_readable($path) ? file_get_contents($path) : null;
    }

    private function certificateContents(): ?string
    {
        if ($encoded = config('services.qz.certificate')) {
            return base64_decode($encoded);
        }

        $path = storage_path('app/private/qz/digital-certificate.txt');

        return is_readable($path) ? file_get_contents($path) : null;
    }
}

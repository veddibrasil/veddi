<?php

namespace App\Support\Printing;

/**
 * Certificado e assinatura do QZ Tray (chave única da plataforma, ver docs/qz-tray-setup.md). Quem pode
 * pedir é decidido por cada controller (PDV por permissão do usuário, totem pelo aparelho pareado).
 */
class QzSigner
{
    public function certificate(): ?string
    {
        return $this->contents('services.qz.certificate', 'digital-certificate.txt');
    }

    /** Assinatura em base64; null quando não há chave configurada. */
    public function sign(string $request): ?string
    {
        $contents = $this->contents('services.qz.private_key', 'private-key.pem');

        if ($contents === null) {
            return null;
        }

        $privateKey = openssl_pkey_get_private($contents);

        abort_if($privateKey === false, 500, 'Chave privada do QZ Tray inválida.');

        openssl_sign($request, $signature, $privateKey, OPENSSL_ALGO_SHA512);

        return base64_encode($signature);
    }

    private function contents(string $configKey, string $file): ?string
    {
        if ($encoded = config($configKey)) {
            return base64_decode($encoded);
        }

        $path = storage_path('app/private/qz/'.$file);

        return is_readable($path) ? file_get_contents($path) : null;
    }
}

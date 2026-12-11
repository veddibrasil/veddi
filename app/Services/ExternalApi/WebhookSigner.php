<?php

namespace App\Services\ExternalApi;

/**
 * Assinatura dos webhooks: `X-Veddi-Signature: sha256=HMAC_SHA256(segredo, "{timestamp}.{corpo}")`.
 * O parceiro recalcula com o segredo da tela e recusa timestamp com mais de 5 minutos.
 */
class WebhookSigner
{
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function verify(string $secret, int $timestamp, string $body, string $signature, int $tolerance = 300): bool
    {
        return abs(time() - $timestamp) <= $tolerance
            && hash_equals(self::sign($secret, $timestamp, $body), $signature);
    }
}

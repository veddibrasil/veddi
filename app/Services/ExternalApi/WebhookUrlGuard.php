<?php

namespace App\Services\ExternalApi;

/**
 * Contra SSRF: o webhook da API só vai para https público. IP privado, loopback, link-local e
 * reservado são recusados (na gravação e de novo a cada envio, contra troca de DNS). Fora de
 * produção, `external_api.webhooks.allow_private_hosts` libera http local para teste.
 */
class WebhookUrlGuard
{
    /** Motivo da recusa, ou null quando a URL pode receber webhook. */
    public function refusal(?string $url): ?string
    {
        $url = trim((string) $url);
        $parts = parse_url($url);
        $allowPrivate = (bool) config('external_api.webhooks.allow_private_hosts');

        if ($url === '' || ! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return 'URL inválida.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'A URL não pode ter usuário e senha.';
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && ! ($allowPrivate && $scheme === 'http')) {
            return 'Use uma URL https.';
        }
        if ($allowPrivate) {
            return null;
        }

        $host = trim($parts['host'], '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);

        if ($ips === []) {
            return 'Não foi possível resolver o endereço da URL.';
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return 'A URL aponta para um endereço interno.';
            }
        }

        return null;
    }

    /** @return array<int, string> */
    protected function resolve(string $host): array
    {
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique([...$v4, ...$v6]));
    }
}

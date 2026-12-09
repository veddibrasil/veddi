<?php

namespace App\Services\Payment\Terminal;

use App\Exceptions\ConnectTefException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente HTTP da API Smart POS do ConnectTEF. Só fala HTTP: regra de negócio fica no gateway e nos
 * services. Não loga corpo de requisição nem a chave (ver regras de log do projeto).
 */
class ConnectTefClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $timeout,
    ) {}

    /** @return array<string, mixed> */
    public function post(string $path, array $body): array
    {
        try {
            $response = $this->request()->post($path, $body);
        } catch (ConnectionException) {
            throw new ConnectTefException('CONEXAO', 'Não foi possível falar com o ConnectTEF.', 0, retryable: true);
        }

        return $this->handle($response);
    }

    /** @return array<string, mixed> */
    public function get(string $path): array
    {
        try {
            $response = $this->request()->get($path);
        } catch (ConnectionException) {
            throw new ConnectTefException('CONEXAO', 'Não foi possível falar com o ConnectTEF.', 0, retryable: true);
        }

        return $this->handle($response);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withHeaders(['x-api-key' => $this->apiKey])
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout);
    }

    /** @return array<string, mixed> */
    private function handle(Response $response): array
    {
        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $status = $response->status();
        $codigo = (string) ($response->json('erro.codigo') ?? "HTTP_{$status}");
        // Algumas rotas (ex.: /qrcode) devolvem só `mensagem` na raiz, sem o envelope `erro`.
        $mensagem = (string) ($response->json('erro.mensagem') ?? $response->json('mensagem') ?? 'O ConnectTEF recusou a operação.');

        throw new ConnectTefException($codigo, $mensagem, $status, retryable: $status >= 500);
    }
}

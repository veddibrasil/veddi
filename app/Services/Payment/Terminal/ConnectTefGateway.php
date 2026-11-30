<?php

namespace App\Services\Payment\Terminal;

use App\Contracts\CardTerminalGatewayInterface;

class ConnectTefGateway implements CardTerminalGatewayInterface
{
    public function __construct(private readonly ConnectTefClient $client) {}

    public static function make(): self
    {
        return new self(new ConnectTefClient(
            (string) config('connecttef.base_url'),
            (string) config('connecttef.api_key'),
            (int) config('connecttef.timeout', 10),
        ));
    }

    public function createCustomer(string $document, string $requestIdentifier, string $name, ?string $email): array
    {
        // [VALIDAR ConnectTEF] contrato de POST /v1/customers conforme o plano (seção 3.2); a leitura
        // da documentação em 28/11/2026 não confirmou essa rota.
        $response = $this->client->post('/v1/customers', array_filter([
            'identificadorRequisicao' => $requestIdentifier,
            'documentoCliente' => $document,
            'razaoSocial' => $name,
            'email' => $email,
        ], fn ($value) => $value !== null && $value !== ''));

        return [
            'activation_code' => isset($response['codigoAtivacao']) ? (string) $response['codigoAtivacao'] : null,
            'repeated' => (bool) ($response['repetida'] ?? false),
            'active' => (bool) ($response['ativo'] ?? true),
        ];
    }

    public function requestIdentificationQr(string $document, string $reference): array
    {
        $response = $this->client->post('/qrcode', [
            'documentoCliente' => $document,
            'referencia' => $reference,
        ]);

        return [
            'qr_code' => (string) $response['qrCode'],
            'expires_at' => isset($response['expiresAt']) ? (int) $response['expiresAt'] : null,
        ];
    }

    public function requestPayment(array $payload): array
    {
        return $this->client->post('/v1/payments', $payload);
    }

    public function requestQueueRemoval(array $payload): array
    {
        // [VALIDAR ConnectTEF] rota e campos de POST /v1/queue-removals conforme o plano (seção 3.2).
        return $this->client->post('/v1/queue-removals', $payload);
    }

    public function requestPrint(array $payload): array
    {
        // [A CONFIRMAR ConnectTEF] formato do base64 (texto/ESC-POS/imagem), largura e tamanho máximo.
        return $this->client->post('/v1/print-jobs', $payload);
    }

    /** @param  array<string, mixed>  $payload */
    public function refund(array $payload): array
    {
        return $this->client->post('/v1/refunds', $payload);
    }
}

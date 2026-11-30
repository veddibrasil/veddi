<?php

namespace Tests\Fakes;

use App\Contracts\CardTerminalGatewayInterface;
use App\Exceptions\ConnectTefException;

/** ConnectTEF falso: guarda os payloads enviados e pode simular recusa de envio. */
class FakeCardTerminalGateway implements CardTerminalGatewayInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $payments = [];

    public int $queueRemovals = 0;

    public ?string $failWith = null;

    public function createCustomer(string $document, string $requestIdentifier, string $name, ?string $email): array
    {
        return ['activation_code' => 'ATIVA', 'active' => true, 'repeated' => false];
    }

    public function requestIdentificationQr(string $document, string $reference): array
    {
        return [];
    }

    public function requestPayment(array $payload): array
    {
        if ($this->failWith !== null) {
            throw new ConnectTefException($this->failWith, 'falha simulada', 404, false);
        }

        $this->payments[] = $payload;

        return ['targets' => [['status' => 'enviado']]];
    }

    /** @var array<int, array<string, mixed>> */
    public array $prints = [];

    public function requestPrint(array $payload): array
    {
        if ($this->failWith !== null) {
            throw new ConnectTefException($this->failWith, 'falha simulada', 404, false);
        }

        $this->prints[] = $payload;

        return [];
    }

    public function requestQueueRemoval(array $payload): array
    {
        $this->queueRemovals++;

        return [];
    }
}

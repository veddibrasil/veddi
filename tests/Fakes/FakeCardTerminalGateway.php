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

    /** @var array<string, mixed> resposta de /v1/queue-removals */
    public array $queueRemovalResponse = [];

    public ?string $failWith = null;

    /** Falha de conexão/5xx (ambígua: a máquina pode ter recebido) em vez de recusa definitiva. */
    public bool $failRetryable = false;

    /** Quantas vezes o envio foi tentado (inclui as que falharam). */
    public int $paymentAttempts = 0;

    /** Nível de transação aberto no instante de cada envio (o envio nunca deve acontecer dentro de transação do totem). */
    public array $transactionLevels = [];

    /** Roda no instante do envio (ex.: conferir o que já está gravado no banco). */
    public ?\Closure $beforeSend = null;

    /** Erro inesperado (não do ConnectTEF) no envio, como processo morto ou falha de infraestrutura. */
    public bool $crashOnSend = false;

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
        $this->paymentAttempts++;
        $this->transactionLevels[] = \Illuminate\Support\Facades\DB::transactionLevel();

        if ($this->beforeSend) {
            ($this->beforeSend)($payload);
        }

        if ($this->crashOnSend) {
            throw new \RuntimeException('falha inesperada simulada');
        }

        if ($this->failWith !== null) {
            throw new ConnectTefException($this->failWith, 'falha simulada', $this->failRetryable ? 0 : 404, $this->failRetryable);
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

    /** @var array<int, array<string, mixed>> */
    public array $refunds = [];

    public function requestQueueRemoval(array $payload): array
    {
        $this->queueRemovals++;

        return $this->queueRemovalResponse;
    }

    public function refund(array $payload): array
    {
        if ($this->failWith !== null) {
            throw new ConnectTefException($this->failWith, 'falha simulada', $this->failRetryable ? 0 : 400, $this->failRetryable);
        }

        $this->refunds[] = $payload;

        return [];
    }
}

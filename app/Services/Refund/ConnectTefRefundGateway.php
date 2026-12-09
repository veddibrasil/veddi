<?php

namespace App\Services\Refund;

use App\Contracts\CardTerminalGatewayInterface;
use App\Contracts\PaymentRefundGatewayInterface;
use App\Exceptions\ConnectTefException;
use App\Models\Payment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Estorno de venda feita na maquininha integrada (POST /v1/refunds). A máquina executa e o resultado
 * vem por webhook (estorno.aprovado / estorno.falhou); aqui só o aceite (202) conta como em andamento.
 */
class ConnectTefRefundGateway implements PaymentRefundGatewayInterface
{
    public function __construct(private readonly CardTerminalGatewayInterface $gateway) {}

    public function requestRefund(Payment $payment, float $amount, ?string $reason = null): array
    {
        $terminal = $payment->terminal;
        $authorization = is_array($payment->terminal_authorization) ? $payment->terminal_authorization : [];

        // Sem os dados da autorização original o ConnectTEF não localiza a venda: falha antes de chamar.
        if (! $terminal?->external_terminal_id || blank($authorization['numeroTransacao'] ?? null)) {
            return $this->rejected('Venda sem dados de autorização da maquininha. Estorne direto na máquina.');
        }

        $reference = (string) Str::uuid();

        try {
            $this->gateway->refund([
                'referencia' => $reference,
                'documentoCliente' => $terminal->customer?->document,
                'smartposId' => $terminal->external_terminal_id,
                'valorCentavos' => (int) round($amount * 100),
                'pagamentoOriginal' => [
                    'codigoAutorizacao' => (string) ($authorization['codigo'] ?? ''),
                    'numeroTransacao' => (string) ($authorization['numeroTransacao'] ?? ''),
                    'dadosFinalizacao' => (string) ($authorization['dadosFinalizacao'] ?? ''),
                    'tipoPagamento' => (string) ($authorization['tipoPagamento'] ?? ''),
                    // Data e hora da venda original não podem mudar: vão exatamente como vieram.
                    'dataTransacao' => (string) ($authorization['dataTransacao'] ?? ''),
                    'horaTransacao' => (string) ($authorization['horaTransacao'] ?? ''),
                ],
            ]);
        } catch (ConnectTefException $e) {
            // Conexão ou 5xx: a máquina pode ter recebido. Guarda a referência e espera o webhook ou a conferência
            // do operador; marcar como falho liberaria um segundo estorno da mesma venda.
            if ($e->retryable) {
                Log::channel('payments')->warning('Estorno enviado sem confirmação do ConnectTEF', [
                    'payment_id' => $payment->id,
                    'code' => $e->codigo,
                ]);

                return [
                    'status' => 'in_progress',
                    'external_refund_id' => $reference,
                    'raw' => ['referencia' => $reference, 'reason' => $reason, 'send_unconfirmed' => true],
                ];
            }

            Log::channel('payments')->warning('Estorno recusado pelo ConnectTEF', [
                'payment_id' => $payment->id,
                'code' => $e->codigo,
            ]);

            return $this->rejected('O ConnectTEF recusou o estorno ('.$e->codigo.').');
        }

        return [
            'status' => 'in_progress',
            'external_refund_id' => $reference,
            'raw' => ['referencia' => $reference, 'reason' => $reason],
        ];
    }

    /** @return array{status: string, raw: array<string, mixed>} */
    private function rejected(string $message): array
    {
        return ['status' => 'failed', 'raw' => ['errors' => [['description' => $message]]]];
    }
}

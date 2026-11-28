<?php

namespace App\Services\Payment\Terminal;

use App\Contracts\RefundServiceInterface;
use App\Exceptions\CardTerminalEventRejected;
use App\Models\CardTerminalCustomer;
use App\Models\PaymentRefund;
use App\Services\Fiscal\FiscalRecipient;

/**
 * Aplica estorno.aprovado / estorno.falhou ao PaymentRefund da referência enviada ao ConnectTEF.
 * Idempotente: o RefundService já ignora um estorno concluído.
 */
class CardTerminalRefundResolver
{
    public function __construct(private readonly RefundServiceInterface $refunds) {}

    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    public function approved(array $dados): void
    {
        $refund = $this->refundFor($dados);

        if ($refund->status === 'succeeded') {
            return;
        }

        $this->refunds->markSucceeded($refund, [
            'external_refund_id' => (string) $dados['referencia'],
            'external_status' => (string) ($dados['status'] ?? 'estornado'),
            'raw' => $dados,
        ]);
    }

    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    public function failed(array $dados): void
    {
        $refund = $this->refundFor($dados);

        if (in_array($refund->status, ['succeeded', 'failed'], true)) {
            return;
        }

        $message = (string) ($dados['resultadoSmartPOS']['mensagemOperador'] ?? 'Estorno não concluído pela maquininha.');

        $this->refunds->markFailed($refund, 'ESTORNO_FALHOU', mb_substr($message, 0, 500));
    }

    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    private function refundFor(array $dados): PaymentRefund
    {
        $reference = (string) ($dados['referencia'] ?? '');

        $refund = $reference === '' ? null : PaymentRefund::withoutGlobalScopes()
            ->where('gateway', 'connecttef')
            ->where('external_refund_id', $reference)
            ->first();

        if (! $refund) {
            throw new CardTerminalEventRejected('Estorno não encontrado para a referência da maquininha.');
        }

        $customer = CardTerminalCustomer::withoutGlobalScopes()
            ->where('company_id', $refund->company_id)
            ->where('provider', 'connecttef')
            ->first();

        if (! $customer || $customer->document !== FiscalRecipient::normalizeDocument((string) ($dados['documentoCliente'] ?? ''))) {
            throw new CardTerminalEventRejected('Documento do estorno não confere com a empresa da venda.');
        }

        return $refund;
    }
}

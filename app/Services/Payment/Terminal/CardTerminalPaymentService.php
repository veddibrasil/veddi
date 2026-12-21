<?php

namespace App\Services\Payment\Terminal;

use App\Contracts\CardTerminalGatewayInterface;
use App\DTOs\CardPaymentDetails;
use App\Exceptions\CardTerminalBusyException;
use App\Exceptions\ConnectTefException;
use App\Exceptions\PdvPaymentException;
use App\Models\Company;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Services\Company\SubscriptionBillingService;
use App\Support\CardTerminal\Acquirers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fase A da cobrança na maquininha integrada: grava a cobrança (Payment pendente, com referência
 * nova) e pede ao ConnectTEF. A resposta 202 só diz que o pedido foi aceito; o resultado final chega
 * pelo webhook (ProcessCardTerminalEvent). Nunca finaliza a venda aqui.
 */
class CardTerminalPaymentService
{
    /**
     * Cobranças que ainda podem estar na tela da máquina. `needs_review` fica de fora: o PDV deixa para a conciliação
     * e segue vendendo.
     */
    private const BUSY_STATES = ['sending', 'sent', 'queued', Payment::TERMINAL_RECEIVED, 'cancel_requested'];

    public function __construct(private readonly CardTerminalGatewayInterface $gateway) {}

    /**
     * Abre uma nova cobrança para o pedido. Cada tentativa tem referência nova (UUID), por isso uma
     * recusa ou falha antiga não bloqueia a próxima.
     *
     * @throws PdvPaymentException
     */
    public function start(Order $order, PaymentTerminal $terminal, CardPaymentDetails $details, float $amount, ?string $origin = null, ?int $cashSessionId = null, ?int $receivedBy = null): Payment
    {
        return $this->send($this->open($order, $terminal, $details, $amount, $origin, $cashSessionId, $receivedBy), $terminal, $details);
    }

    /**
     * Só grava a cobrança (Payment pendente em `sending`, referência nova), sem falar com o ConnectTEF. Quem precisa
     * confirmar o pedido antes de acionar a máquina (o totem) chama `open` dentro da transação e `send` depois do
     * commit: assim a cobrança nunca existe na máquina sem existir no banco, e a chamada HTTP não segura trava de linha.
     *
     * @throws PdvPaymentException
     */
    public function open(Order $order, PaymentTerminal $terminal, CardPaymentDetails $details, float $amount, ?string $origin = null, ?int $cashSessionId = null, ?int $receivedBy = null): Payment
    {
        if (! $terminal->external_terminal_id || $terminal->status !== PaymentTerminal::STATUS_ACTIVE) {
            throw new PdvPaymentException('A maquininha selecionada não está ativa. Vincule uma maquininha em Configurações.');
        }

        return DB::transaction(function () use ($order, $terminal, $details, $amount, $origin, $cashSessionId, $receivedBy) {
            // Uma cobrança por vez na máquina, venha do PDV ou do totem.
            $this->lockTerminal($terminal->id);

            if ($this->isBusy($terminal->id)) {
                throw new CardTerminalBusyException;
            }

            return Payment::query()->create([
                'order_id' => $order->id,
                'pdv_cash_session_id' => $cashSessionId,
                'received_by' => $receivedBy,
                'payment_gateway' => 'connecttef',
                'amount' => round($amount, 2),
                'pix_fee' => 0.0,
                'status' => 'pending',
                'payment_token' => hash('sha256', 'terminal'.$order->id.now()->timestamp.Str::random(8)),
                'integration_type' => 'integrated',
                'payment_terminal_id' => $terminal->id,
                'terminal_charge_id' => (string) Str::uuid(),
                'terminal_status' => 'sending',
                'terminal_requested_at' => now(),
                // pdv | totem: só relatório e log; null mantém o comportamento antigo do PDV.
                'origin' => $origin,
            ] + $details->toPaymentAttributes());
        });
    }

    /**
     * Trava a linha da maquininha até o fim da transação. Quem chama `open` dentro de uma transação própria precisa
     * travar aqui antes da primeira leitura comum: no MySQL (REPEATABLE READ) a leitura anterior à trava fixa uma
     * foto do banco que não enxerga a cobrança confirmada pelo outro canal.
     */
    public function lockTerminal(int $terminalId): void
    {
        PaymentTerminal::withoutGlobalScopes()->whereKey($terminalId)->lockForUpdate()->first(['id']);
    }

    public function isBusy(int $terminalId): bool
    {
        return Payment::query()
            ->where('payment_terminal_id', $terminalId)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereIn('terminal_status', self::BUSY_STATES)
            ->notRemovalRequested()
            ->exists();
    }

    /**
     * Envia a cobrança à maquininha. Em timeout ou erro de conexão tenta uma vez com a MESMA
     * referência: 409 REFERENCIA_DUPLICADA significa que a primeira chegou.
     */
    public function send(Payment $payment, PaymentTerminal $terminal, CardPaymentDetails $details): Payment
    {
        $payload = $this->payload($payment, $terminal, $details);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $ack = $this->gateway->requestPayment($payload);

                $payment->update([
                    'terminal_status' => $this->ackStatus($ack),
                    'terminal_requested_at' => now(),
                ]);

                return $payment->refresh();
            } catch (ConnectTefException $e) {
                if ($e->codigo === 'REFERENCIA_DUPLICADA') {
                    $payment->update(['terminal_status' => 'sent']);

                    return $payment->refresh();
                }

                if ($e->retryable && $attempt === 1) {
                    continue;
                }

                // Timeout ou 5xx nas duas tentativas não prova que a máquina não recebeu a cobrança. No PDV o operador
                // olha a máquina (registro manual); no totem não há ninguém: tratar como falha definitiva deixaria o
                // cliente cobrar de novo e pagar em dobro se a primeira chegar. Fica em revisão, com a trava de cobrança aberta.
                if ($e->retryable && $payment->origin === 'totem') {
                    $this->markSendUnconfirmed($payment, $terminal, $e);

                    return $payment->refresh();
                }

                $this->failSend($payment, $terminal, $e);

                return $payment->refresh();
            }
        }

        return $payment->refresh();
    }

    /**
     * A remoção da fila alcança esta cobrança? Só se ela ainda está na fila ou se a credenciadora aborta a tela.
     * Nas demais, a remoção não para a máquina e parece impedir o aviso de cancelamento dela (visto em 04/12,
     * Mercado Pago): o certo é cancelar na própria máquina e esperar o webhook.
     */
    public function removalReachesTerminal(Payment $payment): bool
    {
        return $payment->terminal_status === 'queued'
            || Acquirers::abortsRemotely($payment->terminal?->acquirer_name);
    }

    /**
     * Operador desistiu da cobrança: pede a remoção da fila (melhor esforço) e marca o pedido de
     * cancelamento. Não dá a cobrança por cancelada: isso só depois de o operador conferir a máquina
     * (confirmNotPaid). Falha na chamada não bloqueia, porque a conferência na máquina é que vale.
     * A resposta da remoção fica em `terminal_message`, para a tela avisar quando ela não foi aceita.
     */
    public function requestCancel(Payment $payment): Payment
    {
        if ($payment->status !== 'pending' || $payment->payment_gateway !== 'connecttef') {
            return $payment;
        }

        $terminal = $payment->terminal;

        $context = ['payment_id' => $payment->id, 'order_id' => $payment->order_id];

        try {
            $response = $this->gateway->requestQueueRemoval([
                'referencia' => (string) Str::uuid(),
                'documentoCliente' => $terminal?->customer?->document,
                'referenciaOperacao' => $payment->terminal_charge_id,
            ]);

            // 202 não basta: o corpo diz `remocao_solicitada` ou `falha_remocao`, no geral e por Smart POS.
            $status = (string) ($response['status'] ?? '');
            $targets = array_map(fn ($target) => (string) ($target['status'] ?? ''), (array) ($response['targets'] ?? []));
            $failed = $status === 'falha_remocao' || in_array('falha', $targets, true);

            // Só as situações: a mensagem do provedor e o documento não vão para o log.
            Log::channel('payments')->log($failed ? 'warning' : 'info', 'Remoção da fila da maquininha: resposta', $context + [
                'status' => Str::limit($status, 40, ''),
                'targets' => array_map(fn (string $target) => Str::limit($target, 20, ''), $targets),
            ]);
        } catch (ConnectTefException $e) {
            $failed = true;
            Log::channel('payments')->warning('Remoção da fila da maquininha não aceita', $context + ['code' => $e->codigo]);
        }

        Payment::query()
            ->whereKey($payment->id)
            ->where('status', 'pending')
            ->update([
                'terminal_status' => 'cancel_requested',
                'terminal_message' => $failed ? Payment::TERMINAL_REMOVAL_FAILED : Payment::TERMINAL_REMOVAL_REQUESTED,
            ]);

        return $payment->refresh();
    }

    /**
     * O operador conferiu a maquininha: a cobrança sumiu e o cliente não pagou. A cobrança vira
     * falha cancelada; se a aprovação chegar depois, o resolver aceita e marca para revisão.
     *
     * @throws PdvPaymentException
     */
    public function confirmNotPaid(Payment $payment, string $message = 'Cancelada no PDV: o operador conferiu que a maquininha não cobrou'): void
    {
        $updated = Payment::query()
            ->whereKey($payment->id)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->update([
                'status' => 'failed',
                'terminal_status' => 'cancelled',
                'terminal_message' => $message,
                'terminal_resolved_at' => now(),
            ]);

        if ($updated === 0) {
            throw new PdvPaymentException('A maquininha já respondeu esta cobrança. Confira o resultado antes de cancelar.');
        }
    }

    /** Sem retorno da máquina: a cobrança segue aberta, mas vai para a conciliação do gerente. */
    public function markForReview(Payment $payment): void
    {
        Payment::query()
            ->whereKey($payment->id)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->update(['terminal_status' => 'needs_review']);
    }

    /** @return array<string, mixed> */
    private function payload(Payment $payment, PaymentTerminal $terminal, CardPaymentDetails $details): array
    {
        $payload = [
            'referencia' => $payment->terminal_charge_id,
            'documentoCliente' => $terminal->customer?->document,
            'smartposId' => $terminal->external_terminal_id,
            'valorCentavos' => (int) round(((float) $payment->amount) * 100),
            'formaPagamento' => match ($details->type) {
                CardPaymentDetails::TYPE_PIX => 'pix',
                CardPaymentDetails::TYPE_DEBIT => 'debito',
                default => 'credito',
            },
            'parcelas' => 1,
            'modoExecucao' => 'imediato',
            'opcoes' => ['permitirMultiplasFormasPagamento' => false],
        ];

        // Pix não parcela: o campo é opcional na API, então nem vai.
        if ($details->type === CardPaymentDetails::TYPE_PIX) {
            unset($payload['parcelas']);

            if ($terminal->pix_nfc_enabled && config('pdv.pix_nfc_enabled', true)) {
                $payload['opcoes']['pixPorAproximacao'] = true;
            }
        }

        return $payload;
    }

    /** @param  array<string, mixed>  $ack */
    private function ackStatus(array $ack): string
    {
        $targetStatus = (string) ($ack['targets'][0]['status'] ?? '');

        return str_contains(mb_strtolower($targetStatus), 'fila') ? 'queued' : 'sent';
    }

    /**
     * Envio sem confirmação (conexão ou 5xx nas duas tentativas): o Payment segue pendente em `needs_review`, que
     * bloqueia nova cobrança e o cancelamento automático. Se a aprovação chegar depois, o resolver conclui a venda;
     * se não chegar, o gerente confere a máquina na conciliação.
     */
    private function markSendUnconfirmed(Payment $payment, PaymentTerminal $terminal, ConnectTefException $e): void
    {
        $payment->update([
            'terminal_status' => 'needs_review',
            'terminal_message' => 'Não foi possível confirmar o envio à maquininha. Confira na máquina antes de cobrar de novo.',
        ]);

        // Só ids: sem documento, referência nem valor no log.
        Log::channel('payments')->critical('Cobrança na maquininha sem confirmação de envio: conferir a máquina', [
            'payment_id' => $payment->id,
            'order_id' => $payment->order_id,
            'terminal_id' => $terminal->id,
            'code' => $e->codigo,
        ]);
    }

    private function failSend(Payment $payment, PaymentTerminal $terminal, ConnectTefException $e): void
    {
        $message = match ($e->codigo) {
            'SMARTPOS_NAO_ENCONTRADO' => 'Maquininha desvinculada no ConnectTEF. Refaça o vínculo em Configurações.',
            'SMARTPOS_INDISPONIVEL' => 'Maquininha indisponível no momento.',
            'CLIENTE_NAO_AUTORIZADO', 'API_KEY_INVALIDA', 'API_KEY_NAO_INFORMADA' => 'Integração com a maquininha indisponível. Avise o suporte.',
            default => $e->retryable
                ? 'A conexão caiu durante o envio. Confira a tela da maquininha antes de tentar de novo ou registrar manualmente.'
                : 'O ConnectTEF recusou o envio ('.$e->codigo.').',
        };

        $payment->update([
            'status' => 'failed',
            'terminal_status' => 'send_failed',
            'terminal_message' => $message,
            'terminal_resolved_at' => now(),
        ]);

        if ($e->codigo === 'SMARTPOS_NAO_ENCONTRADO') {
            // Maquininha trocada ou removida no ConnectTEF: sai do PDV até refazer o vínculo.
            // Conta com assinatura: a vaga já é cobrada, então fica aguardando um novo QR (sem cobrar de novo).
            $company = Company::withoutGlobalScopes()->find($terminal->company_id);
            $keepsSlot = $company && app(SubscriptionBillingService::class)->billsCardTerminals($company);
            $terminal->update(['status' => $keepsSlot ? PaymentTerminal::STATUS_PENDING : PaymentTerminal::STATUS_INACTIVE]);
        }

        Log::channel('payments')->warning('Cobrança na maquininha não enviada', [
            'payment_id' => $payment->id,
            'order_id' => $payment->order_id,
            'terminal_id' => $terminal->id,
            'code' => $e->codigo,
            'retryable' => $e->retryable,
        ]);
    }
}

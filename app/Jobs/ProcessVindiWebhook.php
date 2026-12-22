<?php

namespace App\Jobs;

use App\Contracts\RefundServiceInterface;
use App\Contracts\TransactionServiceInterface;
use App\Contracts\WalletServiceInterface;
use App\Events\OrderStatusUpdated;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Services\Finance\BalanceService;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Payment\VindiService;
use App\Services\Supply\SupplyStockService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessVindiWebhook implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60, 300];

    public int $uniqueFor = 300;

    public function uniqueId(): string
    {
        return hash('sha256', $this->transactionToken.':'.$this->status);
    }

    public function __construct(
        public string $transactionToken,
        public string $status,
        public array $payload,
    ) {
        $this->onQueue('critical');
    }

    public function handle(): void
    {
        // Status que movem dinheiro (crédito na carteira / débito por chargeback) só são
        // aplicados depois de confirmados na API da Vindi — o payload do webhook é só um aviso.
        if (in_array($this->status, ['Aprovada', 'Em Contestação'], true) && ! $this->statusConfirmedByGateway()) {
            return;
        }

        match ($this->status) {
            'Aprovada' => $this->handlePaymentApproved(),
            'Cancelada', 'Não Aprovada', 'Reprovada' => $this->handlePaymentFailed(),
            'Estornada' => $this->handleRefundConfirmed(),
            'Em Contestação' => $this->handleChargeback(),
            default => $this->logIgnored(),
        };
    }

    /**
     * Reconsulta a transação na Vindi e só segue se o status real bater com o do webhook.
     * Sem credencial configurada (modo simulação) não há API para consultar.
     *
     * @throws \RuntimeException quando a Vindi não responde, para o job ser retentado
     */
    private function statusConfirmedByGateway(): bool
    {
        if (empty(config('payments.vindi_token_account')) || str_starts_with($this->transactionToken, 'sim_vindi_')) {
            return true;
        }

        $realStatus = app(VindiService::class)->getTransactionStatus($this->transactionToken);

        if ($realStatus === 'unknown') {
            throw new \RuntimeException('Vindi webhook: não foi possível confirmar o status da transação na API.');
        }

        if ($realStatus !== $this->status) {
            Log::channel('discord')->critical('Vindi webhook: status do payload não confere com a API — ignorado', [
                'type' => 'payments',
                'payload_status' => $this->status,
                'gateway_status' => $realStatus,
            ]);

            return false;
        }

        return true;
    }

    private function handlePaymentApproved(): void
    {
        $idempotencyKey = hash('sha256', 'vindi:'.$this->transactionToken.':paid');

        try {
            DB::transaction(function () use ($idempotencyKey) {
                $payment = Payment::where('vindi_transaction_token', $this->transactionToken)
                    ->lockForUpdate()
                    ->first();

                if (! $payment) {
                    // Fallback: tentar pelo order_number no payload.
                    // Formato é "{namespace-do-ambiente}-{order_id}" (ver
                    // PaymentOrchestrator::vindiExternalRef) — pega só o id numérico.
                    $orderNumber = $this->payload['transaction']['order_number'] ?? null;
                    $orderId = $orderNumber !== null
                        ? (str_contains((string) $orderNumber, '-') ? substr(strrchr((string) $orderNumber, '-'), 1) : $orderNumber)
                        : null;

                    if ($orderId && ctype_digit((string) $orderId)) {
                        $payment = Payment::where('order_id', $orderId)
                            ->where('payment_gateway', 'vindi')
                            ->where('vindi_order_number', (string) $orderNumber)
                            ->lockForUpdate()->first();
                        $database = (string) config('database.connections.'.config('database.default').'.database');
                        $legacyReferences = [(string) $orderId, substr(md5($database), 0, 6).'-'.$orderId];
                        if (! $payment && in_array((string) $orderNumber, $legacyReferences, true)) {
                            $payment = Payment::where('order_id', $orderId)->where('payment_gateway', 'vindi')
                                ->whereNull('vindi_transaction_token')->whereNull('vindi_order_number')->lockForUpdate()->first();
                        }
                        if ($payment) {
                            Log::channel('discord')->critical('Vindi: pagamento recuperado pelo número da tentativa', [
                                'type' => 'payments', 'order_id' => $payment->order_id, 'payment_id' => $payment->id,
                            ]);
                        }
                    }
                }

                if (! $payment) {
                    Log::channel('webhook')->warning('Vindi webhook: Payment não encontrado', [
                    ]);

                    return;
                }

                if ($payment->status === 'paid') {
                    Log::channel('webhook')->info('Vindi webhook: pagamento já confirmado (duplicado ignorado)', [
                        'order_id' => $payment->order_id,
                    ]);

                    return;
                }

                // Lock no pedido: concorre com cancelBySystem (PIX expirado/troca de pagamento).
                $order = Order::whereKey($payment->order_id)->lockForUpdate()->first();

                if (! $order) {
                    Log::channel('webhook')->warning('Vindi webhook: pedido não encontrado', [
                        'order_id' => $payment->order_id,
                    ]);

                    return;
                }

                // Reconcilia o valor real pago pela Vindi contra o valor cobrado localmente.
                // Divergência indica erro de arredondamento, cancelamento parcial ou problema no gateway.
                $realAmountPaid = isset($this->payload['transaction']['price_payment'])
                    ? (float) $this->payload['transaction']['price_payment']
                    : null;

                if ($realAmountPaid !== null && abs($realAmountPaid - (float) $payment->amount) > 0.01) {
                    Log::channel('discord')->critical('Vindi webhook: divergência de valor entre cobrança local e pagamento real', [
                        'type' => 'payments',
                        'order_id' => $order->id,
                        'expected_amount' => $payment->amount,
                        'real_amount_paid' => $realAmountPaid,
                        'diff' => round($realAmountPaid - (float) $payment->amount, 2),
                    ]);

                    // O split da Vindi é percentual: no PIX o líquido acompanha o valor pago, senão
                    // carteira e saldo (company_transactions) divergem entre si.
                    if ($payment->original_amount === null && $payment->company_net_amount !== null && (float) $payment->amount > 0) {
                        $ratio = $realAmountPaid / (float) $payment->amount;
                        $payment->platform_fee = round((float) $payment->platform_fee * $ratio, 2);
                        $payment->company_net_amount = round((float) $payment->company_net_amount * $ratio, 2);
                    }

                    // Atualiza o payment com o valor real para que wallet e transaction usem o correto.
                    $payment->amount = $realAmountPaid;
                }

                // Alerta se empresa não tem affiliate token — dinheiro foi 100% para conta plataforma.
                $company = $order->company;
                if ($company && empty($company->vindi_affiliate_token)) {
                    Log::channel('discord')->critical('Vindi webhook: pagamento aprovado de empresa sem vindi_affiliate_token — sem split de afiliado aplicado', [
                        'type' => 'payments',
                        'company_id' => $company->id,
                        'order_id' => $order->id,
                        'amount' => $payment->amount,
                    ]);
                }

                $payment->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                    'amount' => $payment->amount,
                    // Pagamento achado pelo fallback de order_number ainda não tem o token:
                    // sem ele a carteira fica sem referência e estorno/chargeback não o acham.
                    'vindi_transaction_token' => $payment->vindi_transaction_token ?? $this->transactionToken,
                    'webhook_payload' => $this->payload,
                    'idempotency_key' => $idempotencyKey,
                ]);

                // Pedido cancelado/estornado (ex.: cliente cancelou e pagou o PIX copiado antes) não
                // reabre: o pagamento é registrado como recebido e estornado logo abaixo.
                $closed = in_array($order->status, ['cancelled', 'refunded'], true);

                // Cliente pagou duas tentativas do mesmo pedido (ex.: PIX renovado com o antigo ainda
                // pagável). Estornar por RefundService marcaria o pedido inteiro como estornado, então
                // só avisa para estornar esta cobrança à mão.
                if (! $closed && $order->payments()->whereKeyNot($payment->id)->where('status', 'paid')->exists()) {
                    Log::channel('discord')->critical('Vindi: segunda cobrança paga para pedido já pago — estornar manualmente', [
                        'type' => 'payments', 'order_id' => $order->id, 'payment_id' => $payment->id,
                        'company_id' => $order->company_id, 'amount' => $payment->amount,
                    ]);
                }

                // Pedido agendado: pagamento confirma normalmente (carteira/transação abaixo), mas o
                // status do pedido só vira 'paid' se a hora agendada já passou — senão fica 'scheduled'
                // pra não disparar preparo/nota fiscal antes da hora (mesma regra do webhook Asaas).
                // Pedido que já avançou (ex.: loja pôs em preparo antes do pagamento) mantém a etapa.
                if (in_array($order->status, ['pending', 'awaiting_payment'], true)) {
                    $newStatus = ($order->scheduled_at && $order->scheduled_at->isFuture()) ? 'scheduled' : 'paid';
                    $order->update(['status' => $newStatus]);
                }

                Log::channel('payments')->info('Pagamento Vindi confirmado', [
                    'order_id' => $order->id,
                    'amount' => $payment->amount,
                    'real_amount_paid' => $realAmountPaid,
                ]);

                app(WalletServiceInterface::class)->creditForOrder($order, $payment);
                app(TransactionServiceInterface::class)->createForPayment($order, $payment);

                if ($closed) {
                    app(OrderService::class)->refundPaymentForClosedOrder($order, $payment, 'vindi_webhook');

                    return;
                }

                OrderStatusUpdated::dispatch($order->fresh());

                // Totem: só o pagamento libera cozinha/impressão (ponto único e idempotente).
                if ($order->channel === \App\Enums\OrderChannel::Totem->value) {
                    DB::afterCommit(fn () => app(\App\Services\Kiosk\KioskPaidHandler::class)->handle($order->fresh()));
                }
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            Log::channel('webhook')->info('Vindi webhook: duplicado ignorado via idempotency_key', [
            ]);
        }
    }

    private function handlePaymentFailed(): void
    {
        DB::transaction(function () {
            $payment = Payment::where('vindi_transaction_token', $this->transactionToken)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                Log::channel('webhook')->warning('Vindi webhook: Payment não encontrado para falha', [
                ]);

                return;
            }

            if ($payment->status !== 'pending') {
                return;
            }

            $payment->update(['status' => 'failed']);

            Log::channel('payments')->info('Pagamento Vindi falhou/cancelado', [
                'status' => $this->status,
            ]);

            $order = Order::find($payment->order_id);
            if (! $order) {
                return;
            }

            // A falha é desta tentativa, não do pedido: o cliente pode ter tentado outro cartão no
            // mesmo pedido (recusa síncrona deixa o Payment 'pending' até este webhook). Com outra
            // tentativa ainda em aberto, o pedido segue; pedido já pago nunca é cancelado aqui
            // (cancelBySystem só cancela pending/awaiting_payment sem pagamento confirmado).
            $otherAttemptOpen = $order->payments()
                ->whereKeyNot($payment->id)
                ->where('status', 'pending')
                ->exists();

            if ($otherAttemptOpen) {
                Log::channel('payments')->info('Vindi webhook: falha de tentativa anterior, pedido mantido', [
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                ]);

                return;
            }

            app(OrderService::class)->cancelBySystem($order, 'Pagamento não aprovado pela operadora', 'vindi_payment_failed');
        });
    }

    private function handleRefundConfirmed(): void
    {
        $payment = Payment::where('vindi_transaction_token', $this->transactionToken)->first();

        if (! $payment) {
            Log::channel('webhook')->warning('Vindi webhook: Payment não encontrado para estorno', [
            ]);

            return;
        }

        $refund = PaymentRefund::where('payment_id', $payment->id)
            ->whereIn('status', ['requested', 'in_progress'])
            ->latest()
            ->first();

        if (! $refund) {
            Log::channel('webhook')->warning('Vindi webhook: PaymentRefund não encontrado para estorno', [
                'payment_id' => $payment->id,
            ]);

            return;
        }

        if ($refund->status === 'succeeded') {
            return;
        }

        app(RefundServiceInterface::class)->markSucceeded($refund, [
            'external_refund_id' => $this->transactionToken,
            'external_status' => 'Estornada',
            'raw' => $this->payload,
        ]);
    }

    private function handleChargeback(): void
    {
        $payment = Payment::where('vindi_transaction_token', $this->transactionToken)->first();

        if (! $payment) {
            Log::channel('webhook')->warning('Vindi webhook: Payment não encontrado para chargeback', [
            ]);

            return;
        }

        $order = Order::find($payment->order_id);
        if (! $order) {
            return;
        }

        DB::transaction(function () use ($payment, $order) {
            // Só processa se ainda não está em chargeback para evitar débito duplo.
            $alreadyChargeback = \App\Models\CompanyTransaction::withoutGlobalScopes()
                ->where('order_id', $order->id)
                ->where('status', 'chargeback')
                ->lockForUpdate()
                ->exists();

            if ($alreadyChargeback) {
                return;
            }

            $payment->update([
                'status' => 'failed',
                'webhook_payload' => $this->payload,
            ]);

            $previousStatus = $order->status;

            $update = ['status' => 'cancelled'];
            if ($order->supply_kept_on_cancel === null) {
                $update['supply_kept_on_cancel'] = SupplyStockService::shouldKeepOnCancel($previousStatus, $order);
            }

            $order->update($update);

            // Devolve/reconcilia insumos e registra histórico de status (v4 #15/#18).
            app(StockService::class)->restoreForOrder($order->fresh());

            app(OrderService::class)->recordStatusHistory(
                $order,
                null,
                $previousStatus,
                'cancelled',
                'Chargeback recebido via Vindi.',
                ['source' => 'vindi_chargeback', 'payment_id' => $payment->id],
            );

            // Debita carteira da empresa (mesmo mecanismo do estorno).
            app(WalletServiceInterface::class)->debitForRefund($order, $payment);

            // Atualiza CompanyTransaction para chargeback.
            \App\Models\CompanyTransaction::withoutGlobalScopes()
                ->where('order_id', $order->id)
                ->whereIn('status', ['confirmed', 'released'])
                ->update([
                    'status' => 'chargeback',
                    'updated_at' => now(),
                ]);

            app(BalanceService::class)->broadcastUpdate($order->company_id);

            Log::channel('discord')->critical('Chargeback recebido via Vindi', [
                'type' => 'payments',
                'order_id' => $order->id,
                'amount' => $payment->amount,
                'company_id' => $order->company_id,
            ]);

            OrderStatusUpdated::dispatch($order->fresh());
        });
    }

    private function logIgnored(): void
    {
        Log::channel('webhook')->debug('Vindi webhook: status ignorado', [
            'status' => $this->status,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::channel('discord')->error('Falha ao processar webhook Vindi', [
            'type' => 'webhook',
            'status' => $this->status,
            'exception_type' => $exception::class,
        ]);
    }
}

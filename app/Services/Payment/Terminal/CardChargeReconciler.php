<?php

namespace App\Services\Payment\Terminal;

use App\Contracts\RefundServiceInterface;
use App\DTOs\CardPaymentDetails;
use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PdvAuditLog;
use App\Models\PdvCashSession;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Payment\PaymentOrchestrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Conciliação manual de cobrança na maquininha que não teve retorno (ou ficou em revisão). O gerente
 * confere o comprovante da máquina e informa NSU e autorização; ou descarta a cobrança quando a
 * máquina não cobrou nada. Nunca recobra: a cobrança fica registrada para auditoria.
 */
class CardChargeReconciler
{
    /**
     * @throws PdvPaymentException
     */
    public function reconcile(Payment $payment, int $userId, string $nsu, ?string $authorization, string $cardType): void
    {
        $nsu = trim($nsu);

        if ($nsu === '' || mb_strlen($nsu) > 35) {
            throw new PdvPaymentException('Informe o NSU do comprovante (até 35 caracteres).');
        }

        // Cobrança pedida em Pix só concilia como Pix; as de cartão, como crédito ou débito.
        $allowed = $payment->card_type === CardPaymentDetails::TYPE_PIX
            ? [CardPaymentDetails::TYPE_PIX]
            : [CardPaymentDetails::TYPE_CREDIT, CardPaymentDetails::TYPE_DEBIT];

        if (! in_array($cardType, $allowed, true)) {
            throw new PdvPaymentException('Informe se o cartão é crédito ou débito.');
        }

        if ($payment->origin === 'pdv_table') {
            DB::transaction(function () use ($payment, $userId, $nsu, $authorization, $cardType) {
                $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $this->assertPending($locked);
                $locked->card_type = $cardType;
                app(\App\Services\Pdv\TableTerminalChargeService::class)->approved($locked, [
                    'valorCentavos' => (int) round((float) $locked->amount * 100),
                    'autorizacao' => ['numeroTransacao' => $nsu, 'codigo' => $authorization],
                    'reconciled_by' => $userId,
                ]);
                if ($locked->fresh()->status !== 'allocated') {
                    throw new PdvPaymentException('As comandas mudaram. Confira os saldos antes de conciliar.');
                }
                $order = Order::withoutGlobalScopes()->whereKey($locked->order_id)->firstOrFail();
                $this->audit($order, $userId, 'card_table_charge_reconciled', ['payment_id' => $locked->id, 'nsu' => $nsu]);
            });

            return;
        }

        [$order, $paidNow] = DB::transaction(function () use ($payment, $userId, $nsu, $authorization, $cardType) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order = Order::withoutGlobalScopes()->whereKey($locked->order_id)->lockForUpdate()->firstOrFail();

            $this->assertPending($locked);

            $locked->update([
                'status' => 'paid',
                'paid_at' => now(),
                'card_type' => $cardType,
                'acquirer_transaction_id' => $nsu,
                'card_auth_code' => filled($authorization) ? trim($authorization) : null,
                'terminal_status' => 'needs_review',
                'terminal_message' => Payment::TERMINAL_RECONCILED_MANUALLY,
                'terminal_resolved_at' => now(),
            ]);

            // Totem não divide pagamento: coberto o total, outra cobrança pendente não segura o pedido.
            $stillPending = $locked->origin !== 'totem' && Payment::query()
                ->where('order_id', $order->id)
                ->where('id', '!=', $locked->id)
                ->where('status', 'pending')
                ->exists();

            $paidNow = $order->status === 'awaiting_payment' && ! $stillPending && $order->isCoveredByPayments();

            if ($paidNow) {
                $order->update(['status' => 'paid']);
            }

            $this->audit($order, $userId, 'card_charge_reconciled', [
                'payment_id' => $locked->id,
                'nsu' => $nsu,
                'card_type' => $cardType,
                'order_closed' => $paidNow,
            ]);

            return [$order, $paidNow];
        });

        Log::channel('payments')->warning('Cobrança na maquininha conciliada manualmente', [
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'order_closed' => $paidNow,
        ]);

        if ($paidNow) {
            $this->sendToProduction($order);
        }
    }

    /**
     * Pedido segurado por valor divergente: o gerente acertou a diferença com o cliente e o pedido segue.
     * A nota automática continua travada (o valor recebido não bate com o do pedido).
     *
     * @throws PdvPaymentException
     */
    public function releaseHeld(Payment $payment, int $userId): void
    {
        [$order, $openTab] = DB::transaction(function () use ($payment, $userId) {
            [$locked, $order] = $this->lockHeld($payment);

            $locked->update(['terminal_status' => 'reviewed']);
            $openTab = $order->is_open_tab;

            if (! $openTab) {
                $order->update(['status' => 'paid']);

                app(OrderService::class)->recordStatusHistory($order, $userId, 'awaiting_payment', 'paid', 'Liberado com valor divergente na maquininha. '.$locked->terminal_message, [
                    'source' => 'card_amount_mismatch',
                ]);
            }
            $this->audit($order, $userId, 'card_amount_mismatch_released', ['payment_id' => $locked->id, 'approved_amount' => (float) $locked->amount]);

            return [$order, $openTab];
        });

        if (! $openTab) {
            $this->sendToProduction($order);
        }
    }

    /**
     * Pedido segurado por valor divergente: o dinheiro já foi devolvido por fora (na máquina ou ao cliente).
     * Cancela, devolve o estoque e registra o estorno sem acionar o gateway.
     *
     * @throws PdvPaymentException
     */
    public function cancelHeld(Payment $payment, int $userId): void
    {
        DB::transaction(function () use ($payment, $userId) {
            [$locked, $order] = $this->lockHeld($payment);

            $reason = 'Valor divergente na maquininha: devolvido ao cliente';
            if ($order->is_open_tab) {
                $this->audit($order, $userId, 'card_amount_mismatch_cancelled', ['payment_id' => $locked->id, 'approved_amount' => (float) $locked->amount]);
                app(RefundServiceInterface::class)->recordOfflineRefund($order, $locked, 'admin', $userId, 'store_issue', ['justification' => $reason]);

                return;
            }

            $order->update([
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
            ]);
            app(StockService::class)->restoreForOrder($order);
            app(OrderService::class)->recordStatusHistory($order, $userId, 'awaiting_payment', 'cancelled', $reason, [
                'source' => 'card_amount_mismatch',
            ]);
            $this->audit($order, $userId, 'card_amount_mismatch_cancelled', ['payment_id' => $locked->id, 'approved_amount' => (float) $locked->amount]);

            app(RefundServiceInterface::class)->recordOfflineRefund($order, $locked, 'admin', $userId, 'store_issue', ['justification' => $reason]);
        });
    }

    /**
     * @return array{0: Payment, 1: Order}
     *
     * @throws PdvPaymentException
     */
    private function lockHeld(Payment $payment): array
    {
        $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
        $order = Order::withoutGlobalScopes()->whereKey($locked->order_id)->lockForUpdate()->firstOrFail();

        $heldOrder = $order->status === 'awaiting_payment' || $order->is_open_tab;

        if ($locked->status !== 'paid' || $locked->terminal_status !== Payment::TERMINAL_AMOUNT_MISMATCH || ! $heldOrder) {
            throw new PdvPaymentException('Este pedido não está mais segurado.');
        }

        if (PaymentRefund::withoutGlobalScopes()->where('payment_id', $locked->id)->whereIn('status', ['requested', 'in_progress'])->exists()) {
            throw new PdvPaymentException('Há um estorno aguardando a maquininha neste pedido. Espere o resultado.');
        }

        return [$locked, $order];
    }

    /**
     * Pagamento dividido que ficou pela metade (PDV fechado, caixa saiu): parte aprovada na maquininha e o
     * resto sem registro. O gerente informa como o restante foi recebido e o pedido segue.
     *
     * @throws PdvPaymentException
     */
    public function receiveRemainder(Order $order, int $userId, string $method): void
    {
        if (! in_array($method, ['cash', 'pix', 'credit_card'], true)) {
            throw new PdvPaymentException('Informe como o restante foi recebido.');
        }

        $order = DB::transaction(function () use ($order, $userId, $method) {
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $pending = Payment::query()->where('order_id', $locked->id)->where('status', 'pending')->exists();
            $remaining = round((float) $locked->total - $locked->paidAmount(), 2);

            if ($locked->status !== 'awaiting_payment' || $pending || $remaining <= 0) {
                throw new PdvPaymentException('Este pedido não tem mais saldo a receber por aqui.');
            }

            // O restante entra no caixa de quem registra, não no que abriu a venda (pode já ter fechado).
            $sessionId = PdvCashSession::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->where('branch_id', $locked->branch_id)
                ->where('user_id', $userId)
                ->whereNull('closed_at')
                ->latest()
                ->value('id');

            if ($method === 'cash' && ! $sessionId) {
                throw new PdvPaymentException('Abra o seu caixa no PDV para registrar o restante em dinheiro.');
            }

            app(PaymentOrchestrator::class)->processSplit($locked, [['method' => $method, 'amount' => $remaining]], $remaining);
            $locked->update([
                'status' => 'paid',
                'pdv_cash_session_id' => $sessionId ?? $locked->pdv_cash_session_id,
                ...($method === 'cash' ? ['cash_received' => $remaining, 'cash_change' => 0] : []),
            ]);

            $this->audit($locked, $userId, 'card_split_remainder_received', ['method' => $method, 'amount' => $remaining]);

            return $locked;
        });

        $this->sendToProduction($order);
    }

    private function sendToProduction(Order $order): void
    {
        OrderStatusUpdated::dispatch($order->fresh());
        $order->channel === \App\Enums\OrderChannel::Totem->value
            ? app(\App\Services\Kiosk\KioskPaidHandler::class)->handle($order)
            : NewOrderPlaced::dispatch($order->load('customer'));
    }

    /**
     * Descarta a cobrança: só quando a máquina não cobrou (conferido na tela da máquina). Sem outra
     * parte paga ou em aberto, o pedido é cancelado e o estoque volta: a venda não aconteceu e, se o
     * cliente ainda vai pagar, o caixa refaz no PDV. Pedido parado em "aguardando" inflaria o caixa.
     *
     * @throws PdvPaymentException
     */
    public function discard(Payment $payment, int $userId): void
    {
        DB::transaction(function () use ($payment, $userId) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order = Order::withoutGlobalScopes()->whereKey($locked->order_id)->lockForUpdate()->firstOrFail();

            $this->assertPending($locked);

            if ($locked->origin === 'pdv_table') {
                $locked->update([
                    'status' => 'failed',
                    'terminal_status' => 'cancelled',
                    'terminal_message' => 'Cobrança da mesa descartada após conferir que a maquininha não cobrou',
                    'terminal_resolved_at' => now(),
                ]);
                $this->audit($order, $userId, 'card_table_charge_discarded', ['payment_id' => $locked->id]);

                return;
            }

            $locked->update([
                'status' => 'failed',
                'terminal_status' => 'cancelled',
                'terminal_message' => 'Descartada na conferência: a maquininha não cobrou',
                'terminal_resolved_at' => now(),
            ]);

            $otherParts = Payment::query()
                ->where('order_id', $order->id)
                ->where('id', '!=', $locked->id)
                ->whereIn('status', ['paid', 'pending'])
                ->exists();

            $cancelOrder = $order->status === 'awaiting_payment' && ! $otherParts;

            if ($cancelOrder) {
                $reason = 'Cobrança na maquininha descartada na conciliação: a máquina não cobrou';
                $order->update([
                    'status' => 'cancelled',
                    'cancellation_reason' => $reason,
                    'cancelled_by' => $userId,
                    'cancelled_at' => now(),
                ]);
                app(StockService::class)->restoreForOrder($order);
                app(OrderService::class)->recordStatusHistory($order, $userId, 'awaiting_payment', 'cancelled', $reason, [
                    'source' => 'card_charge_discard',
                ]);
            }

            $this->audit($order, $userId, 'card_charge_discarded', [
                'payment_id' => $locked->id,
                'order_cancelled' => $cancelOrder,
            ]);
        });
    }

    /** Só cobrança ainda aberta é conciliada ou descartada; o resto já tem desfecho. */
    private function assertPending(Payment $payment): void
    {
        if ($payment->status !== 'pending' || $payment->payment_gateway !== 'connecttef') {
            throw new PdvPaymentException('Esta cobrança já tem desfecho e não pode ser conciliada.');
        }
    }

    /** @param  array<string, mixed>  $metadata */
    private function audit(Order $order, int $userId, string $action, array $metadata): void
    {
        PdvAuditLog::withoutGlobalScopes()->create([
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->id,
            'user_id' => $userId,
            'action' => $action,
            'amount' => (float) $order->total,
            'metadata' => $metadata,
        ]);
    }
}

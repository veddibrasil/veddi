<?php

namespace App\Services\Refund;

use App\Contracts\PaymentRefundGatewayInterface;
use App\Contracts\RefundServiceInterface;
use App\Contracts\WalletServiceInterface;
use App\Events\OrderStatusUpdated;
use App\Exceptions\PdvPaymentException;
use App\Jobs\ProcessRefund;
use App\Models\CompanyTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Services\Finance\BalanceService;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Supply\SupplyStockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RefundService implements RefundServiceInterface
{
    public function initiateRefund(
        Order $order,
        Payment $payment,
        float $amount,
        string $requesterType,
        ?int $requesterId = null,
        ?string $reason = null,
    ): PaymentRefund {
        $this->assertNotTableAllocation($payment);
        if ($payment->origin === 'pdv_table' && ($payment->status !== 'allocated' || (int) round($amount * 100) !== (int) round((float) $payment->amount * 100))) {
            throw new PdvPaymentException('A cobrança conjunta só pode ser estornada integralmente após a distribuição.');
        }

        return DB::transaction(function () use ($order, $payment, $amount, $requesterType, $requesterId, $reason) {
            // Idempotência: não cria se já existe refund "requested" ou "in_progress" para o mesmo pagamento+valor
            $existing = PaymentRefund::where('payment_id', $payment->id)
                ->where('amount', $amount)
                ->whereIn('status', ['requested', 'in_progress', 'succeeded'])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            $refund = PaymentRefund::create([
                'company_id' => $order->company_id,
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'gateway' => $payment->payment_gateway ?? $this->resolveGateway($payment),
                'amount' => $amount,
                'status' => 'requested',
                'reason' => $reason,
                'requested_by_type' => $requesterType,
                'requested_by_id' => $requesterId,
                'requested_at' => now(),
            ]);

            Log::channel('payments')->info('Estorno solicitado', [
                'refund_id' => $refund->id,
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'amount' => $amount,
                'gateway' => $refund->gateway,
                'requester_type' => $requesterType,
            ]);

            // Só depois do commit: o worker não pode pegar um estorno que ainda pode ser
            // revertido (ou concluído offline logo em seguida) nesta mesma transação.
            ProcessRefund::dispatch($refund)->onQueue('critical')->afterCommit();

            return $refund;
        });
    }

    public function recordOfflineRefund(
        Order $order,
        Payment $payment,
        string $requesterType,
        ?int $requesterId = null,
        ?string $reason = null,
        array $details = [],
    ): PaymentRefund {
        $this->assertNotTableAllocation($payment);

        return DB::transaction(function () use ($order, $payment, $requesterType, $requesterId, $reason, $details) {
            $amount = (float) $payment->amount;

            $existing = PaymentRefund::where('payment_id', $payment->id)
                ->where('amount', $amount)
                ->whereIn('status', ['requested', 'in_progress', 'succeeded'])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            // gateway=offline e sem ProcessRefund: o dinheiro já foi devolvido pela loja,
            // então o gateway nunca pode ser chamado (seria reembolso em dobro).
            $refund = PaymentRefund::create([
                'company_id' => $order->company_id,
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'gateway' => 'offline',
                'amount' => $amount,
                'status' => 'requested',
                'reason' => $reason,
                'requested_by_type' => $requesterType,
                'requested_by_id' => $requesterId,
                'requested_at' => now(),
            ]);

            $this->markSucceeded($refund, [
                'external_refund_id' => null,
                'external_status' => 'OFFLINE',
                'raw' => $details,
            ]);

            Log::channel('payments')->info('Estorno offline registrado', [
                'refund_id' => $refund->id,
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'amount' => $amount,
                'requester_type' => $requesterType,
            ]);

            return $refund->fresh();
        });
    }

    private function assertNotTableAllocation(Payment $payment): void
    {
        if (DB::table('pdv_table_charge_allocations')->where('allocated_payment_id', $payment->id)->exists()) {
            throw new PdvPaymentException('Este recebimento faz parte de uma cobrança conjunta. Estorne a cobrança inteira na maquininha e registre a devolução com o gerente.');
        }
    }

    public function markSucceeded(PaymentRefund $refund, array $gatewayResponse): void
    {
        DB::transaction(function () use ($refund, $gatewayResponse) {
            $refund = PaymentRefund::whereKey($refund->id)->lockForUpdate()->first() ?? $refund;

            // Webhook repetido ou job + webhook concluindo o mesmo estorno.
            if ($refund->status === 'succeeded') {
                return;
            }

            $refund->loadMissing(['order', 'payment']);

            $refund->update([
                'status' => 'succeeded',
                'external_refund_id' => $gatewayResponse['external_refund_id'] ?? $refund->external_refund_id,
                'external_status' => $gatewayResponse['external_status'] ?? null,
                'raw_response' => $gatewayResponse['raw'] ?? null,
                'processed_at' => now(),
            ]);

            if ($refund->payment->origin === 'pdv_table') {
                $this->settleTableChargeRefund($refund);

                return;
            }

            $previousStatus = $refund->order->status;
            $closedBefore = $refund->order->isClosed();

            $refund->payment->update(['status' => 'refunded']);

            // Estornar uma parte de comanda apenas devolve o saldo. A comanda continua aberta.
            if ($refund->order->is_open_tab) {
                $this->settleRefundedPayment($refund);

                return;
            }

            // Pagamento dividido em dois cartões na máquina: enquanto um seguir cobrado, o pedido não fecha como
            // estornado nem devolve estoque (o outro estorno pode falhar).
            if ($refund->gateway === 'connecttef' && $refund->order->payments()->where('payment_gateway', 'connecttef')->where('status', 'paid')->exists()) {
                $this->settleRefundedPayment($refund);

                return;
            }

            $orderUpdate = ['status' => 'refunded'];
            if ($refund->order->supply_kept_on_cancel === null) {
                $orderUpdate['supply_kept_on_cancel'] = SupplyStockService::shouldKeepOnCancel($previousStatus, $refund->order);
            }

            if (! $closedBefore && $refund->gateway === 'connecttef') {
                $pendingCancel = $refund->order->statusHistories()
                    ->latest('id')
                    ->get()
                    ->first(fn ($history) => ($history->metadata['source'] ?? null) === 'admin_cancel_awaiting_terminal');

                $orderUpdate['cancellation_reason'] = $refund->order->cancellation_reason
                    ?: ($pendingCancel?->reason ?: 'Estorno confirmado pela maquininha.');
                $orderUpdate['cancelled_by'] = $refund->order->cancelled_by
                    ?? $pendingCancel?->user_id
                    ?? $gatewayResponse['confirmed_by']
                    ?? ($refund->requested_by_type === 'admin' ? $refund->requested_by_id : null);
                $orderUpdate['cancelled_at'] = $refund->order->cancelled_at ?? now();
            }

            $refund->order->update($orderUpdate);

            // Maquininha (ou estorno direto sem cancelamento prévio): restaura estoque aqui
            // (restoreForOrder é idempotente e não devolve duas vezes se já foi cancelado antes).
            if (! $closedBefore) {
                app(StockService::class)->restoreForOrder($refund->order);

                if ($refund->gateway === 'connecttef') {
                    $byOperator = ($gatewayResponse['external_status'] ?? null) === PaymentRefund::CONFIRMED_BY_OPERATOR;
                    $userId = $gatewayResponse['confirmed_by'] ?? ($refund->requested_by_type === 'admin' ? $refund->requested_by_id : null);
                    $note = $byOperator ? 'Estorno conferido pelo operador, sem retorno da maquininha.' : 'Estorno confirmado pela maquininha.';

                    app(OrderService::class)->recordStatusHistory($refund->order, $userId, $previousStatus, 'refunded', $note, [
                        'source' => 'terminal_refund',
                        'refund_id' => $refund->id,
                    ]);
                }
            }

            $this->settleRefundedPayment($refund);

            OrderStatusUpdated::dispatch($refund->order->fresh());

            Log::channel('payments')->info('Estorno concluído', [
                'refund_id' => $refund->id,
                'order_id' => $refund->order_id,
                'amount' => $refund->amount,
            ]);
        });
    }

    private function settleTableChargeRefund(PaymentRefund $refund): void
    {
        $allocations = DB::table('pdv_table_charge_allocations')
            ->where('charge_payment_id', $refund->payment_id)->orderBy('order_id')->get();
        if ($allocations->isEmpty() || $allocations->contains(fn ($row) => $row->amount_cents > 0 && ! $row->allocated_payment_id)) {
            throw new PdvPaymentException('A distribuição da cobrança conjunta está incompleta.');
        }

        $refund->payment->update(['status' => 'refunded']);
        foreach ($allocations as $allocation) {
            if ($allocation->amount_cents === 0) {
                continue;
            }
            $order = Order::withoutGlobalScopes()->whereKey($allocation->order_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::query()->whereKey($allocation->allocated_payment_id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== 'paid' || $payment->order_id !== $order->id) {
                throw new PdvPaymentException('Um recebimento da mesa mudou. Confira antes de concluir o estorno.');
            }
            $payment->update(['status' => 'refunded']);
            app(WalletServiceInterface::class)->debitForRefund($order, $payment);
            CompanyTransaction::withoutGlobalScopes()->where('payment_id', $payment->id)
                ->whereIn('status', ['pending', 'confirmed', 'released'])
                ->update(['status' => 'refunded', 'updated_at' => now()]);
            if (! $order->is_open_tab) {
                $tableStillOpen = $order->pdv_table_settlement_id
                    && Order::withoutGlobalScopes()->where('company_id', $order->company_id)
                        ->where('branch_id', $order->branch_id)
                        ->where('pdv_table_settlement_id', $order->pdv_table_settlement_id)
                        ->where('is_open_tab', true)->exists();
                $order->update($tableStillOpen
                    ? ['status' => 'pending', 'is_open_tab' => true]
                    : ['status' => 'refunded']);
                OrderStatusUpdated::dispatch($order->fresh());
            }
        }
        app(BalanceService::class)->broadcastUpdate($refund->company_id);
    }

    /** Efeito financeiro do estorno de um pagamento: carteira e saldo. */
    private function settleRefundedPayment(PaymentRefund $refund): void
    {
        app(WalletServiceInterface::class)->debitForRefund($refund->order, $refund->payment);

        // O saldo (BalanceService) sai de company_transactions: sem isto o pedido
        // estornado continuava contando em "A receber"/disponível.
        CompanyTransaction::withoutGlobalScopes()
            ->where('payment_id', $refund->payment_id)
            ->whereIn('status', ['pending', 'confirmed', 'released'])
            ->update(['status' => 'refunded', 'updated_at' => now()]);

        app(BalanceService::class)->broadcastUpdate($refund->company_id ?? $refund->order->company_id);
    }

    public function markFailed(PaymentRefund $refund, string $code, string $message): void
    {
        $refund->update([
            'status' => 'failed',
            'failure_code' => $code,
            'failure_message' => $message,
            'processed_at' => now(),
        ]);

        Log::channel('discord')->error('Estorno falhou', [
            'type' => 'payments',
            'refund_id' => $refund->id,
            'order_id' => $refund->order_id,
            'code' => $code,
            'message' => $message,
        ]);
    }

    public function resolveGateway(Payment $payment): string
    {
        if ($payment->vindi_transaction_token) {
            return 'vindi';
        }

        if ($payment->asaas_payment_id) {
            return 'asaas';
        }

        return 'offline';
    }

    public function getGatewayDriver(string $gateway): PaymentRefundGatewayInterface
    {
        return match ($gateway) {
            'vindi' => app(VindiRefundGateway::class),
            'asaas' => app(AsaasRefundGateway::class),
            'connecttef' => app(ConnectTefRefundGateway::class),
            default => app(OfflineRefundGateway::class),
        };
    }
}

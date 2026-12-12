<?php

namespace App\Observers;

use App\Enums\OrderChannel;
use App\Jobs\PostOrderToFinanceJob;
use App\Models\Order;
use App\Services\Finance\PaymentReceivableService;
use Illuminate\Support\Facades\Log;

/**
 * Marketplace (iFood, 99Food, Keeta) não tem `Payment`: a venda entra no financeiro quando o pedido é
 * aceito (status confirmado) e sai quando é cancelado/estornado. Mesmas garantias do PaymentFinanceObserver:
 * idempotente, fora da transação e sem nunca derrubar o pedido.
 */
class OrderFinanceObserver
{
    public function saved(Order $order): void
    {
        if (! OrderChannel::tryFrom((string) $order->channel)?->isMarketplace()) {
            return;
        }

        if (! $order->wasRecentlyCreated && ! $order->wasChanged('status')) {
            return;
        }

        if (in_array($order->status, Order::CONFIRMED_STATUSES, true)) {
            $reverse = false;
        } elseif (in_array($order->status, ['cancelled', 'refunded'], true)) {
            $reverse = true;
        } else {
            return;
        }

        if (! PaymentReceivableService::enabledFor((int) $order->company_id)) {
            return;
        }

        if (config('queue.default') === 'sync') {
            PaymentReceivableService::safely(fn () => $reverse
                ? app(PaymentReceivableService::class)->reverseOrder($order)
                : app(PaymentReceivableService::class)->postOrder($order));

            return;
        }

        try {
            PostOrderToFinanceJob::dispatch($order->id, $reverse);
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('Financeiro: job do pedido não enfileirado', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}

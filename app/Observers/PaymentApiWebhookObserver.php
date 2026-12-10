<?php

namespace App\Observers;

use App\Enums\OrderChannel;
use App\Models\Order;
use App\Models\Payment;
use App\Services\ExternalApi\WebhookDispatcher;

/** Pix online vencido em pedido da API: avisa o sistema externo para oferecer um Pix novo. */
class PaymentApiWebhookObserver
{
    public function updated(Payment $payment): void
    {
        if (! config('external_api.enabled') || ! $payment->wasChanged('status') || $payment->status !== 'expired' || ! $payment->order_id) {
            return;
        }

        $order = Order::withoutGlobalScopes()->find($payment->order_id);

        if ($order && $order->channel === OrderChannel::WhatsApp->value) {
            app(WebhookDispatcher::class)->forOrder($order, 'order.payment_expired');
        }
    }
}

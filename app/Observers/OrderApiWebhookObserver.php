<?php

namespace App\Observers;

use App\Enums\OrderChannel;
use App\Models\Order;
use App\Services\ExternalApi\WebhookDispatcher;

/**
 * Webhooks da API de pedidos (canal `whatsapp`). Observer em vez do evento OrderStatusUpdated:
 * o evento é disparado à mão em dezenas de pontos e alguns caminhos (jobs de expiração, estorno)
 * não o disparam. O envio sai depois do commit, com o pedido relido do banco.
 */
class OrderApiWebhookObserver
{
    public function created(Order $order): void
    {
        if ($this->applies($order)) {
            app(WebhookDispatcher::class)->forOrder($order, 'order.created');
        }
    }

    public function updated(Order $order): void
    {
        if ($this->applies($order) && $order->wasChanged(['status', 'chat_accepted_at'])) {
            app(WebhookDispatcher::class)->orderUpdated($order);
        }
    }

    private function applies(Order $order): bool
    {
        return config('external_api.enabled') && $order->channel === OrderChannel::WhatsApp->value;
    }
}

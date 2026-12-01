<?php

namespace App\Services\Kiosk;

use App\Enums\OrderChannel;
use App\Events\NewOrderPlaced;
use App\Jobs\PrintKioskTicketJob;
use App\Models\Kiosk;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * Ponto único de "pedido do totem pago": só aqui o pedido vai para cozinha/bar (NewOrderPlaced com
 * impressão na chegada). Chamado depois do commit pelo cartão, pelo Pix e pelo recebimento no caixa.
 * Idempotente por orders.kiosk_released_at (UPDATE condicional): webhook duplicado ou dois caminhos
 * no mesmo pedido não imprimem duas vezes.
 */
class KioskPaidHandler
{
    /** Status em que o pedido já foi pago e não foi encerrado. */
    private const RELEASABLE = ['paid', 'scheduled', 'preparing', 'ready', 'out_for_delivery', 'delivered'];

    public function handle(Order $order): bool
    {
        if ($order->channel !== OrderChannel::Totem->value) {
            return false;
        }

        $claimed = Order::withoutGlobalScopes()
            ->whereKey($order->id)
            ->where('channel', OrderChannel::Totem->value)
            ->whereIn('status', self::RELEASABLE)
            ->whereNull('kiosk_released_at')
            ->update(['kiosk_released_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        $order->refresh();

        try {
            NewOrderPlaced::dispatch($order->load('customer'));
        } catch (\Throwable $e) {
            // O pedido já está pago e marcado: falha de broadcast/fila não pode desfazer nada.
            Log::channel('orders')->error('Totem: falha ao avisar a cozinha do pedido pago', [
                'order_id' => $order->id,
                'exception' => $e::class,
            ]);
        }

        // Quem pagou no caixa já levou o cupom com a senha (impresso na escolha): não imprime outro.
        $alreadyPrinted = in_array($order->kiosk_ticket_status, ['queued', 'sent', 'printed'], true);

        if (! $alreadyPrinted && Kiosk::withoutGlobalScopes()->whereKey($order->kiosk_id)->where('printer_mode', 'smartpos')->exists()) {
            PrintKioskTicketJob::enqueue($order->id);
        }

        Log::channel('orders')->info('Totem: pedido pago liberado para a produção', ['order_id' => $order->id]);

        return true;
    }
}

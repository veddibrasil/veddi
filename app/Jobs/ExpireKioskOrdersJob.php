<?php

namespace App\Jobs;

use App\Enums\OrderChannel;
use App\Models\Order;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Order\OrderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Pedido do totem que não foi pago (cliente foi embora, caixa sem receber) preso em awaiting_payment
 * segura estoque, cupom e senha. Este job cancela (o estoque volta) respeitando o dinheiro em trânsito:
 *
 * - cobrança de cartão aberta (enviada, em fila, desistência pedida, em revisão) NUNCA é cancelada:
 *   o dinheiro ainda pode entrar; quem resolve é a conciliação (FlagStale…/gerente);
 * - Pix com cobrança Vindi segue o ResolveExpiredVindiPaymentsJob (consulta o status antes de cancelar);
 * - pedido com algum pagamento pago nunca é cancelado (OrderService::cancelBySystem confere de novo).
 */
class ExpireKioskOrdersJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(OrderService $orders): void
    {
        $counterCutoff = now()->subMinutes(max(1, (int) config('kiosk.expiration.counter_minutes', 20)));
        $cardCutoff = now()->subMinutes(max(1, (int) config('kiosk.expiration.card_minutes', 10)));

        // Manutenção global: seleciona entre empresas e mantém o company_id em cada consulta seguinte.
        $candidates = Order::withoutGlobalScopes()
            ->where('channel', OrderChannel::Totem->value)
            ->whereIn('status', ['pending', 'awaiting_payment'])
            ->where('created_at', '<=', $cardCutoff)
            ->whereDoesntHave('payments', fn ($payments) => $payments->withoutGlobalScopes()->where('status', 'paid'))
            ->whereDoesntHave('payments', fn ($payments) => $payments->withoutGlobalScopes()
                ->where('payment_gateway', 'vindi')->where('status', 'pending'))
            // O que este job nunca cancela sai da consulta: cobranças em revisão se acumulam e, dentro do limite,
            // impediriam o cancelamento de todos os pedidos mais novos (de todas as empresas).
            ->whereDoesntHave('payments', fn ($payments) => $payments->withoutGlobalScopes()
                ->where('payment_gateway', 'connecttef')->where('status', 'pending')
                ->whereIn('terminal_status', KioskOrderService::OPEN_CHARGE_STATES))
            ->where(fn ($q) => $q->where('payment_on_delivery', false)->orWhere('created_at', '<=', $counterCutoff))
            ->orderBy('id')
            ->limit(100)
            ->get();

        $cancelled = 0;

        foreach ($candidates as $order) {
            $isCounter = (bool) $order->payment_on_delivery;

            // Relido por pedido: a cobrança pode ter sido aberta depois da consulta.
            if ($this->hasOpenCardCharge($order)) {
                continue;
            }

            $reason = $isCounter ? 'Totem: pedido não pago no caixa' : 'Totem: pagamento não concluído';

            if ($orders->cancelBySystem($order, $reason, 'kiosk_expired')) {
                $order->payments()->where('status', 'pending')->update(['status' => 'expired']);
                $cancelled++;
            }
        }

        if ($cancelled > 0) {
            Log::channel('orders')->info('Totem: pedidos não pagos cancelados', ['count' => $cancelled]);
        }
    }

    private function hasOpenCardCharge(Order $order): bool
    {
        return $order->payments()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereIn('terminal_status', KioskOrderService::OPEN_CHARGE_STATES)
            ->exists();
    }
}

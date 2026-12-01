<?php

namespace App\Jobs;

use App\Contracts\CardTerminalGatewayInterface;
use App\Enums\OrderChannel;
use App\Exceptions\ConnectTefException;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\PaymentTerminal;
use App\Services\Kiosk\KioskTicketText;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Imprime a senha na Smart POS do totem (printer_mode=smartpos). Falha de impressão nunca altera nada
 * financeiro nem bloqueia a venda: só marca orders.kiosk_ticket_status e deixa log com ids.
 * A referência leva o id do pedido (kt-{id}-{uuid}) para o webhook impressao.* achar o pedido.
 */
class PrintKioskTicketJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $orderId)
    {
        $this->onQueue('default');
    }

    /**
     * Enfileira a impressão marcando o pedido como "queued": o recebimento no caixa (KioskPaidHandler) vê que o cupom
     * já está a caminho e não imprime outro, mesmo se o job ainda não rodou.
     */
    public static function enqueue(int $orderId): void
    {
        Order::withoutGlobalScopes()->whereKey($orderId)->whereNull('kiosk_ticket_status')->update(['kiosk_ticket_status' => 'queued']);

        static::dispatch($orderId);
    }

    public function handle(CardTerminalGatewayInterface $gateway, KioskTicketText $text): void
    {
        $order = Order::withoutGlobalScopes()->with(['items', 'company'])->find($this->orderId);

        if (! $order || $order->channel !== OrderChannel::Totem->value) {
            return;
        }

        // Pedido pago e liberado (KioskPaidHandler) ou cupom "pague no caixa" (senha impressa antes do pagamento).
        $waitingAtCounter = $order->payment_on_delivery && $order->status === 'awaiting_payment';

        if ($order->kiosk_released_at === null && ! $waitingAtCounter) {
            return;
        }

        $kiosk = Kiosk::withoutGlobalScopes()->where('company_id', $order->company_id)->find($order->kiosk_id);
        $terminal = $kiosk?->payment_terminal_id
            ? PaymentTerminal::withoutGlobalScopes()->with('customer')->where('company_id', $order->company_id)->find($kiosk->payment_terminal_id)
            : null;

        if (! $kiosk || $kiosk->printer_mode !== 'smartpos' || ! $terminal || ! $terminal->external_terminal_id) {
            return;
        }

        // Guarda a referência antes de enviar: o evento impressao.* só atualiza o pedido que a tem (ProcessCardTerminalEvent).
        $reference = 'kt-'.$order->id.'-'.Str::uuid();
        Order::withoutGlobalScopes()->whereKey($order->id)->update(['kiosk_ticket_ref' => $reference]);

        try {
            $gateway->requestPrint([
                'referencia' => $reference,
                'documentoCliente' => $terminal->customer?->document,
                'smartposId' => $terminal->external_terminal_id,
                'conteudo' => ['tipo' => 'base64', 'base64' => base64_encode($text->build($order))],
            ]);
        } catch (ConnectTefException $e) {
            if ($e->codigo === 'REFERENCIA_DUPLICADA') {
                $this->markSent($order);

                return;
            }

            if ($e->retryable && $this->attempts() < $this->tries) {
                throw $e;
            }

            $this->markFailed($order, $e->codigo);

            return;
        }

        $this->markSent($order);
    }

    /** "sent" só se ainda não chegou o retorno da maquininha: não sobrescreve "printed" nem um "failed" de webhook. */
    private function markSent(Order $order): void
    {
        Order::withoutGlobalScopes()->whereKey($order->id)
            ->where(fn ($query) => $query->whereNull('kiosk_ticket_status')->orWhereIn('kiosk_ticket_status', ['queued', 'failed']))
            ->update(['kiosk_ticket_status' => 'sent']);
    }

    public function failed(\Throwable $e): void
    {
        $order = Order::withoutGlobalScopes()->find($this->orderId);

        if ($order) {
            $this->markFailed($order, $e::class);
        }
    }

    private function markFailed(Order $order, string $code): void
    {
        $order->update(['kiosk_ticket_status' => 'failed']);

        Log::channel('orders')->warning('Totem: falha ao imprimir a senha', ['order_id' => $order->id, 'kiosk_id' => $order->kiosk_id, 'code' => $code]);
    }
}

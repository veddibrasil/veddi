<?php

namespace App\Jobs;

use App\Contracts\CardTerminalGatewayInterface;
use App\Enums\OrderChannel;
use App\Exceptions\ConnectTefException;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\PaymentTerminal;
use App\Services\Kiosk\KioskPrintDocuments;
use App\Services\Kiosk\KioskTicketImage;
use App\Services\Kiosk\KioskTicketText;
use App\Services\Kiosk\PickupCodeGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Imprime na Smart POS do totem (printer_mode=smartpos): o cupom com senha e recibo (automático) e, numa segunda impressão,
 * o DANFE da NFC-e (a pedido do cliente ou automático, kiosks.fiscal_print). Falha de impressão nunca altera nada financeiro nem bloqueia a venda: só a senha marca
 * orders.kiosk_ticket_status; tudo deixa log com ids. A referência da senha leva o id do pedido (kt-{id}-{uuid})
 * para o webhook impressao.* achar o pedido; a nota (kn-) não é acompanhada.
 */
class PrintKioskTicketJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public function __construct(
        public readonly int $orderId,
        public readonly string $document = KioskPrintDocuments::TICKET,
    ) {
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

        if (! $kiosk || $kiosk->printer_mode !== 'smartpos') {
            return;
        }

        if (! $terminal || ! $terminal->external_terminal_id) {
            // Sem isso a senha ficava "queued" para sempre e a tela mandava pegar um cupom que não vem.
            $this->markFailed($order, 'SEM_MAQUININHA');

            return;
        }

        $content = $this->content($order, $text);

        if ($content === null) {
            return;
        }

        $reference = match ($this->document) {
            KioskPrintDocuments::FISCAL => 'kn-',
            default => 'kt-',
        }.$order->id.'-'.Str::uuid();

        // Guarda a referência antes de enviar: o evento impressao.* só atualiza o pedido que a tem (ProcessCardTerminalEvent).
        if ($this->isTicket()) {
            Order::withoutGlobalScopes()->whereKey($order->id)->update(['kiosk_ticket_ref' => $reference]);
        }

        try {
            $gateway->requestPrint([
                'referencia' => $reference,
                'documentoCliente' => $terminal->customer?->document,
                'smartposId' => $terminal->external_terminal_id,
                'conteudo' => ['tipo' => 'base64', 'base64' => base64_encode($this->image($order, $content))],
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

    /** A Smart POS imprime imagem, não texto (ver KioskTicketImage). */
    private function image(Order $order, string $content): string
    {
        $code = $this->isTicket() && $order->pickup_code ? PickupCodeGenerator::format((int) $order->pickup_code) : null;

        $qr = $this->document === KioskPrintDocuments::FISCAL
            ? app(KioskPrintDocuments::class)->authorizedNote($order)?->qrData()
            : null;

        return app(KioskTicketImage::class)->render($content, $code, KioskTicketText::CODE_MARKER, $qr);
    }

    /** Texto do documento pedido, ou null se ele não existe (nota não autorizada). */
    private function content(Order $order, KioskTicketText $text): ?string
    {
        if ($this->isTicket()) {
            return $text->build($order->loadMissing(['branch', 'payments']), null, $order->pickup_code ? KioskTicketText::CODE_MARKER : null);
        }

        // Nota só de pedido pago e liberado.
        if ($order->kiosk_released_at === null) {
            return null;
        }

        $note = app(KioskPrintDocuments::class)->authorizedNote($order);

        return $note ? $text->danfe($order, $note, null, KioskTicketText::QR_MARKER) : null;
    }

    private function isTicket(): bool
    {
        return $this->document === KioskPrintDocuments::TICKET;
    }

    /** "sent" só se ainda não chegou o retorno da maquininha: não sobrescreve "printed" nem um "failed" de webhook. */
    private function markSent(Order $order): void
    {
        if (! $this->isTicket()) {
            return;
        }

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
        if ($this->isTicket()) {
            $order->update(['kiosk_ticket_status' => 'failed']);
        }

        Log::channel('orders')->warning('Totem: falha ao imprimir', ['order_id' => $order->id, 'kiosk_id' => $order->kiosk_id, 'document' => $this->document, 'code' => $code]);
    }
}

<?php

namespace App\Services\Kiosk;

use App\Contracts\PrinterServiceInterface;
use App\Models\FiscalNote;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\PaymentTerminal;
use App\Services\Fiscal\FiscalAutoIssuePolicy;
use Mike42\Escpos\PrintConnectors\MemoryPrintConnector;
use Mike42\Escpos\Printer;

/**
 * O que o totem imprime (cupom com senha e recibo, e a nota) e em que formato sai na impressora do aparelho.
 * A maquininha (Smart POS) usa o texto de KioskTicketText pelo PrintKioskTicketJob.
 */
class KioskPrintDocuments
{
    public const TICKET = 'ticket';

    public const FISCAL = 'fiscal';

    public const TEST = 'test';

    public const FISCAL_READY = 'ready';

    public const FISCAL_PENDING = 'pending';

    public const FISCAL_UNAVAILABLE = 'unavailable';

    public function __construct(
        private readonly KioskTicketText $text,
        private readonly PrinterServiceInterface $escpos,
        private readonly FiscalAutoIssuePolicy $fiscalPolicy,
    ) {}

    /** Há onde imprimir? Na maquininha é preciso uma maquininha do totem identificada no ConnectTEF. */
    public function hasPrinter(Kiosk $kiosk): bool
    {
        return match ($kiosk->printer_mode) {
            'device' => true,
            'smartpos' => $kiosk->payment_terminal_id !== null && PaymentTerminal::withoutGlobalScopes()
                ->where('company_id', $kiosk->company_id)
                ->whereKey($kiosk->payment_terminal_id)
                ->whereNotNull('external_terminal_id')
                ->exists(),
            default => false,
        };
    }

    /** NFC-e autorizada do pedido, a única que o totem entrega ao cliente. */
    public function authorizedNote(Order $order): ?FiscalNote
    {
        return FiscalNote::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('order_id', $order->id)
            ->where('status', 'authorized')
            ->where('model', '!=', '55')
            ->latest('id')
            ->first();
    }

    /**
     * Situação da nota para a tela: pronta, saindo, "peça no balcão" ou null (o totem não fala de nota:
     * desligada no totem ou empresa sem o módulo fiscal).
     */
    public function fiscalState(Kiosk $kiosk, Order $order): ?string
    {
        if (! $kiosk->issue_fiscal_note || ! $order->company?->canUseFiscalNotes()) {
            return null;
        }

        if ($this->authorizedNote($order)) {
            return self::FISCAL_READY;
        }

        $latest = FiscalNote::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('order_id', $order->id)
            ->latest('id')
            ->first();

        if ($latest) {
            return $latest->status === 'pending' && $latest->model !== '55' ? self::FISCAL_PENDING : self::FISCAL_UNAVAILABLE;
        }

        // A emissão automática reserva o pedido antes de gravar a nota: nesse intervalo ela ainda está saindo.
        if ($order->fiscal_auto_attempted_at?->gt(now()->subSeconds(30)) && ! $order->fiscal_auto_skip && blank($order->fiscal_error)) {
            return self::FISCAL_PENDING;
        }

        // Sem nota ainda: só promete se a emissão automática vai de fato tratar este pedido.
        $willIssue = ! $order->fiscal_auto_skip
            && $order->fiscal_auto_attempted_at === null
            && blank($order->fiscal_error)
            && $this->fiscalPolicy->activeConfigFor($order) !== null;

        return $willIssue ? self::FISCAL_PENDING : self::FISCAL_UNAVAILABLE;
    }

    /**
     * Documento para a impressora do aparelho nos dois transportes do navegador: bytes ESC/POS (USB direto)
     * e HTML (impressão do sistema). Null quando o documento não existe (nota ainda não autorizada).
     *
     * @return array{escpos: string, html: string}|null
     */
    public function forDevice(string $document, Order $order): ?array
    {
        $order->loadMissing(['items.product', 'company', 'branch', 'payment', 'payments', 'coupon']);
        $columns = (int) config('kiosk.print.device_columns', 48);

        if ($document === self::FISCAL) {
            $note = $this->authorizedNote($order);

            if (! $note) {
                return null;
            }

            $html = view('livewire.admin.orders.receipt-fiscal-note', [
                'order' => $order, 'note' => $note, 'company' => $order->company, 'qrCode' => $note->qrCodeDataUri(),
            ])->render();

            return [
                'escpos' => base64_encode($this->escpos->buildFiscalNoteReceipt($note, $order, $order->company, $columns)),
                'html' => str_replace('</head>', '<style>@page{margin:0}body{width:72mm}</style></head>', $html),
            ];
        }

        $code = $order->pickup_code ? PickupCodeGenerator::format((int) $order->pickup_code) : '---';

        return $this->render($this->text->build($order, $columns, KioskTicketText::CODE_MARKER), $code);
    }

    /** Página de teste do menu administrativo. */
    public function test(Kiosk $kiosk): array
    {
        $columns = max(24, (int) config('kiosk.print.device_columns', 48));

        return $this->render(implode("\n", [
            'TESTE DE IMPRESSAO',
            str_repeat('-', $columns),
            KioskTicketText::CODE_MARKER,
            str_repeat('1234567890', intdiv($columns, 10)),
            'Se a linha acima quebrou, ajuste as colunas.',
        ])."\n", '000');
    }

    /** @return array{escpos: string, html: string} */
    private function render(string $text, ?string $code = null): array
    {
        $parts = $code === null ? [$text] : explode(KioskTicketText::CODE_MARKER."\n", $text, 2);

        $connector = new MemoryPrintConnector;
        $printer = new Printer($connector);
        $html = '';

        foreach ($parts as $index => $part) {
            if ($index === 1) {
                $printer->setJustification(Printer::JUSTIFY_CENTER);
                $printer->setEmphasis(true);
                $printer->setTextSize(6, 6);
                $printer->text($code."\n");
                $printer->setTextSize(1, 1);
                $printer->setEmphasis(false);
                $printer->setJustification(Printer::JUSTIFY_LEFT);
                $html .= '<div class="code">'.e($code).'</div>';
            }

            $printer->text($part);
            $html .= '<pre>'.e(rtrim($part, "\n")).'</pre>';
        }

        $printer->feed(3);
        $printer->cut();
        $bytes = $connector->getData();
        $printer->close();

        return [
            'escpos' => base64_encode($bytes),
            'html' => '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Totem</title><style>'
                .'@page{margin:0}body{width:72mm;margin:0 auto;padding:2mm 0;color:#000;background:#fff}'
                .'pre{font:9px/1.35 ui-monospace,Menlo,Consolas,monospace;margin:0;white-space:pre-wrap}'
                .'.code{font:700 64px/1.1 ui-monospace,Menlo,Consolas,monospace;text-align:center}'
                .'</style></head><body>'.$html.'</body></html>',
        ];
    }
}

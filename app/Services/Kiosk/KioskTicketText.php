<?php

namespace App\Services\Kiosk;

use App\Models\Order;
use Illuminate\Support\Str;

/**
 * Senha do cliente em texto simples de largura fixa (o formato do print-jobs do ConnectTEF não é
 * documentado: texto ASCII é o único exemplo conhecido). Sem acento, sem logo, sem fonte grande: a
 * senha grande fica na tela. Sem CPF, telefone nem nome do cliente no papel.
 */
class KioskTicketText
{
    public function build(Order $order, ?int $width = null): string
    {
        $width = max(24, $width ?? (int) config('connecttef.print_width', 32));
        $line = str_repeat('-', $width);
        $rows = [
            $this->center($this->ascii($order->company?->name ?? ''), $width),
            $line,
            $this->center('SENHA', $width),
            $this->center($order->pickup_code ? PickupCodeGenerator::format((int) $order->pickup_code) : '---', $width),
            $this->center($order->consumption === 'to_go' ? 'PARA LEVAR' : ($order->consumption === 'here' ? 'COMER AQUI' : ''), $width),
            $line,
        ];

        foreach ($order->items as $item) {
            $rows[] = $this->ascii($item->quantity.'x '.$item->product_name, $width);
        }

        $rows[] = $line;
        $rows[] = $this->pad('TOTAL', 'R$ '.number_format((float) $order->total, 2, ',', '.'), $width);
        $rows[] = $this->center($order->created_at?->format('d/m/Y H:i') ?? '', $width);
        $rows[] = $this->center($order->payment_on_delivery && $order->status === 'awaiting_payment' ? 'PAGUE NO CAIXA' : 'RETIRE NO BALCAO', $width);

        return implode("\n", $rows)."\n";
    }

    private function ascii(string $text, ?int $limit = null): string
    {
        $text = Str::ascii($text);

        return $limit ? mb_substr($text, 0, $limit) : $text;
    }

    private function center(string $text, int $width): string
    {
        $text = mb_substr($text, 0, $width);

        return str_repeat(' ', intdiv($width - mb_strlen($text), 2)).$text;
    }

    private function pad(string $left, string $right, int $width): string
    {
        return $left.str_repeat(' ', max(1, $width - mb_strlen($left) - mb_strlen($right))).$right;
    }
}

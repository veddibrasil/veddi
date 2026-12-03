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
        $code = $order->pickup_code ? PickupCodeGenerator::format((int) $order->pickup_code) : '---';
        $atCounter = $order->payment_on_delivery && $order->status === 'awaiting_payment';

        $rows = [
            $this->center($this->ascii($order->company?->name ?? ''), $width),
            $line,
            $this->center('SENHA', $width),
            ...array_map(fn (string $row) => $this->center($row, $width), $this->bigDigits($code, $width)),
            // Linha simples embaixo da senha grande: se a impressora trocar a fonte, o número continua legível.
            $this->center($code, $width),
        ];

        if (in_array($order->consumption, ['to_go', 'here'], true)) {
            $rows[] = $this->center($order->consumption === 'to_go' ? 'PARA LEVAR' : 'COMER AQUI', $width);
        }

        $rows[] = $line;

        foreach ($order->items as $item) {
            $rows[] = $this->ascii($item->quantity.'x '.$item->product_name, $width);
        }

        $rows[] = $line;
        if ((float) $order->discount > 0) {
            $rows[] = $this->pad('CUPOM', '-R$ '.number_format((float) $order->discount, 2, ',', '.'), $width);
        }

        $rows[] = $this->pad('TOTAL', 'R$ '.number_format((float) $order->total, 2, ',', '.'), $width);
        $rows[] = $this->center($order->created_at?->format('d/m/Y H:i') ?? '', $width);
        if ($atCounter) {
            $rows[] = $this->center('PAGUE NO CAIXA', $width);
            $rows[] = $this->center('Informe a senha ao atendente', $width);
        } else {
            $rows[] = $this->center('RETIRE NO BALCAO', $width);
        }

        return implode("\n", $rows)."\n";
    }

    /**
     * Senha em letras grandes (5 linhas de blocos '#'), só com ASCII: o formato do print-jobs não é documentado
     * e texto é o único exemplo conhecido, então a senha grande não depende de ESC/POS nem de imagem. Cada
     * dígito tem 3 colunas; vira 6 quando a largura da bobina permite e 3 quando não.
     *
     * @return array<int, string>
     */
    private function bigDigits(string $code, int $width): array
    {
        $glyphs = [
            '0' => ['###', '#.#', '#.#', '#.#', '###'],
            '1' => ['.#.', '##.', '.#.', '.#.', '###'],
            '2' => ['###', '..#', '###', '#..', '###'],
            '3' => ['###', '..#', '###', '..#', '###'],
            '4' => ['#.#', '#.#', '###', '..#', '..#'],
            '5' => ['###', '#..', '###', '..#', '###'],
            '6' => ['###', '#..', '###', '#.#', '###'],
            '7' => ['###', '..#', '..#', '..#', '..#'],
            '8' => ['###', '#.#', '###', '#.#', '###'],
            '9' => ['###', '#.#', '###', '..#', '###'],
        ];

        $digits = array_values(array_filter(str_split($code), fn (string $char) => isset($glyphs[$char])));

        if ($digits === []) {
            return [];
        }

        // Escala 2 (cada ponto vira 2 colunas) com 2 espaços entre dígitos; senão escala 1 com 1 espaço.
        $scale = 2;
        $gap = 2;

        if (count($digits) * 3 * $scale + (count($digits) - 1) * $gap > $width) {
            $scale = 1;
            $gap = 1;
        }

        if (count($digits) * 3 * $scale + (count($digits) - 1) * $gap > $width) {
            return [];
        }

        $rows = [];

        for ($y = 0; $y < 5; $y++) {
            $parts = [];

            foreach ($digits as $digit) {
                $parts[] = implode('', array_map(
                    fn (string $cell) => str_repeat($cell === '#' ? '#' : ' ', $scale),
                    str_split($glyphs[$digit][$y]),
                ));
            }

            $rows[] = implode(str_repeat(' ', $gap), $parts);
        }

        return $rows;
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

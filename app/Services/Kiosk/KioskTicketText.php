<?php

namespace App\Services\Kiosk;

use App\Models\FiscalNote;
use App\Models\Order;
use App\Support\Fiscal\AccessKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Conteúdo dos papéis do totem em linhas de largura fixa, ASCII. Na maquininha vira imagem (KioskTicketImage);
 * na impressora do aparelho vira ESC/POS ou HTML (KioskPrintDocuments). O cupom não leva CPF, telefone nem
 * nome do cliente; o DANFE leva o CPF que o cliente pôs na nota.
 */
class KioskTicketText
{
    /** Linha que quem desenha o papel troca pela senha em fonte grande. */
    public const CODE_MARKER = '{{SENHA}}';

    public const QR_MARKER = '{{QR}}';

    /** Todo papel do totem que não é o DANFE precisa dizer isso (Ajuste SINIEF 19/16, cláusula décima, § 4º). */
    public const NOT_FISCAL = 'NAO E DOCUMENTO FISCAL';

    /**
     * Cupom do cliente: senha e recibo no mesmo papel (itens, valores e, se pago, os dados do cartão).
     * Nada é truncado: o que não cabe quebra em mais linhas. Sem nome, CPF ou telefone.
     *
     * @param  string|null  $codeMarker  No lugar da senha sai só esta linha (imagem da maquininha, ESC/POS e HTML).
     */
    public function build(Order $order, ?int $width = null, ?string $codeMarker = null): string
    {
        $width = $this->width($width);
        $line = str_repeat('-', $width);
        $money = fn (float $value) => 'R$ '.number_format($value, 2, ',', '.');
        $code = $order->pickup_code ? PickupCodeGenerator::format((int) $order->pickup_code) : '---';
        $atCounter = $order->payment_on_delivery && $order->status === 'awaiting_payment';

        $rows = [
            ...$this->centered($order->company?->name ?? '', $width),
            ...$this->centered($order->branch?->name ?? '', $width),
            $line,
            $this->center('SENHA', $width),
            $codeMarker ?? $this->center($code, $width),
        ];

        if (in_array($order->consumption, ['to_go', 'here'], true)) {
            $rows[] = $this->center($order->consumption === 'to_go' ? 'PARA LEVAR' : 'COMER AQUI', $width);
        }

        $rows[] = $this->center($atCounter ? 'PAGUE NO CAIXA' : 'RETIRE NO BALCAO', $width);

        if ($atCounter) {
            array_push($rows, ...$this->centered('Informe a senha ao atendente', $width));
        }

        $rows[] = $line;

        foreach ($order->items as $item) {
            array_push($rows, ...$this->wrap($item->quantity.'x '.$item->product_name, $width));

            foreach ($item->options ?? [] as $group) {
                foreach ($group['selections'] ?? [] as $selection) {
                    array_push($rows, ...$this->wrap('  + '.$selection['qty'].'x '.$selection['name'], $width));
                }
            }

            $rows[] = $this->pad('', $money((float) $item->subtotal), $width);
        }

        $rows[] = $line;

        if ((float) $order->discount > 0) {
            $rows[] = $this->pad('Subtotal', $money((float) $order->subtotal), $width);
            $rows[] = $this->pad('CUPOM', '-'.$money((float) $order->discount), $width);
        }

        $rows[] = $this->pad($atCounter ? 'TOTAL A PAGAR' : 'TOTAL PAGO', $money((float) $order->total), $width);

        if (! $atCounter) {
            foreach ($this->paymentRows($order) as $row) {
                array_push($rows, ...$this->wrap($row, $width));
            }
        }

        $rows[] = $line;
        array_push($rows, ...$this->wrap('Pedido '.$order->order_number, $width));
        $rows[] = $order->created_at?->format('d/m/Y H:i') ?? '';
        $rows[] = $this->center(self::NOT_FISCAL, $width);

        return implode("\n", $rows)."\n";
    }

    /**
     * DANFE NFC-e (a segunda impressão do totem na maquininha). Itens, descontos e pagamento saem do que foi
     * enviado à SEFAZ (request_payload), não do pedido: o papel não pode divergir da nota autorizada.
     *
     * @param  string|null  $qrMarker  Linha onde quem desenha o papel põe o QR Code.
     */
    public function danfe(Order $order, FiscalNote $note, ?int $width = null, ?string $qrMarker = null): string
    {
        $width = $this->width($width);
        $line = str_repeat('-', $width);
        $issuer = $note->issuerDetails();
        $payload = $note->request_payload;
        $raw = $note->raw_response;
        $number = fn (float $value) => number_format($value, 2, ',', '.');

        $rows = [
            ...$this->centered((string) ($issuer['name'] ?? ''), $width),
            ...$this->centered(filled($issuer['cnpj'] ?? null) ? 'CNPJ '.$this->document((string) $issuer['cnpj']) : '', $width),
            ...$this->centered(trim(($issuer['street'] ?? '').' '.($issuer['number'] ?? '').' '.($issuer['neighborhood'] ?? '')), $width),
            ...$this->centered(trim(($issuer['city'] ?? '').(filled($issuer['state'] ?? null) ? '/'.$issuer['state'] : '')), $width),
            $line,
            ...$this->centered('DANFE NFC-e - Documento Auxiliar da Nota Fiscal de Consumidor Eletronica', $width),
        ];

        if ($note->environment === 'homologacao') {
            array_push($rows, ...$this->centered('EMITIDA EM HOMOLOGACAO - SEM VALOR FISCAL', $width));
        }

        $rows[] = $line;

        $items = $payload['items'] ?? $order->items->values()->map(fn ($item, int $index) => [
            'codigo_produto' => $item->product_id ?: $index + 1, 'descricao' => $item->product_name,
            'quantidade_comercial' => $item->quantity, 'unidade_comercial' => 'UN',
            'valor_unitario_comercial' => $item->unit_price, 'valor_bruto' => $item->subtotal,
        ])->all();

        $quantity = 0;
        $gross = $discount = $other = 0.0;

        foreach ($items as $item) {
            $qty = (float) ($item['quantidade_comercial'] ?? 1);
            $quantity += $qty;
            $gross += (float) ($item['valor_bruto'] ?? 0);
            $discount += (float) ($item['valor_desconto'] ?? 0);
            $other += (float) ($item['valor_outras_despesas'] ?? 0) + (float) ($item['valor_frete'] ?? 0);

            array_push($rows, ...$this->wrap(($item['codigo_produto'] ?? '').' '.($item['descricao'] ?? ''), $width));
            $rows[] = $this->pad(
                '  '.(float) $qty.' '.($item['unidade_comercial'] ?? 'UN').' x '.$number((float) ($item['valor_unitario_comercial'] ?? 0)),
                $number((float) ($item['valor_bruto'] ?? 0)),
                $width,
            );
        }

        $rows[] = $line;
        $rows[] = $this->pad('Qtd. total de itens', (string) (float) $quantity, $width);
        $rows[] = $this->pad('Valor total R$', $number($gross), $width);

        if ($discount > 0) {
            $rows[] = $this->pad('Desconto R$', '-'.$number($discount), $width);
        }

        if ($other > 0) {
            $rows[] = $this->pad('Acrescimos R$', $number($other), $width);
        }

        $rows[] = $this->pad('VALOR A PAGAR R$', $number($gross - $discount + $other), $width);

        foreach ($payload['formas_pagamento'] ?? [] as $payment) {
            $label = match ((string) ($payment['forma_pagamento'] ?? '')) {
                '01' => 'Dinheiro',
                '03' => 'Cartao de credito',
                '04' => 'Cartao de debito',
                '17' => 'PIX',
                default => 'Outros',
            };
            $rows[] = $this->pad($label, $number((float) ($payment['valor_pagamento'] ?? 0)), $width);
        }

        if ((float) ($payload['valor_troco'] ?? 0) > 0) {
            $rows[] = $this->pad('Troco R$', $number((float) $payload['valor_troco']), $width);
        }

        $rows[] = $line;
        array_push($rows, ...$this->centered('Consulte pela Chave de Acesso em', $width));
        array_push($rows, ...$this->centered((string) ($raw['url_consulta_nf'] ?? 'www.nfce.fazenda.gov.br'), $width));

        // Chave em blocos de 4, quantos couberem por linha.
        foreach (array_chunk(str_split(AccessKey::normalize($note->access_key), 4), intdiv($width + 1, 5)) as $groups) {
            $rows[] = $this->center(implode(' ', $groups), $width);
        }

        $rows[] = $line;
        $consumer = $note->data['customer_cpf_cnpj'] ?? null;
        array_push($rows, ...$this->centered($consumer ? 'CONSUMIDOR - CPF/CNPJ '.$this->document((string) $consumer) : 'CONSUMIDOR NAO IDENTIFICADO', $width));

        $serie = $note->series ?? ($raw['serie'] ?? '-');
        array_push($rows, ...$this->centered('NFC-e n. '.($note->number ?? ($raw['numero'] ?? '-')).' Serie '.$serie, $width));

        $issuedAt = $note->data['issued_at'] ?? $payload['data_emissao'] ?? null;

        if (filled($issuedAt)) {
            array_push($rows, ...$this->centered('Emissao '.Carbon::parse($issuedAt)->format('d/m/Y H:i:s'), $width));
        }

        $protocol = $note->protocol ?? ($raw['protocolo'] ?? ($raw['protocolo_autorizacao'] ?? null));

        if (filled($protocol)) {
            array_push($rows, ...$this->centered('Protocolo de autorizacao', $width));
            array_push($rows, ...$this->centered((string) $protocol, $width));
        }

        if ($qrMarker !== null) {
            $rows[] = $qrMarker;
        }

        return implode("\n", $rows)."\n";
    }

    private function document(string $value): string
    {
        $digits = preg_replace('/\W/', '', $value) ?? '';

        return match (strlen($digits)) {
            11 => preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $digits) ?? $value,
            14 => preg_replace('/^(\w{2})(\w{3})(\w{3})(\w{4})(\w{2})$/', '$1.$2.$3/$4-$5', $digits) ?? $value,
            default => $value,
        };
    }

    /** @return array<int, string> */
    private function paymentRows(Order $order): array
    {
        $payment = $order->payments->where('status', 'paid')->last();

        if (! $payment) {
            return [];
        }

        $label = match (true) {
            $payment->card_type === 'pix', $order->payment_method === 'pix' => 'PIX',
            $payment->card_type === 'debit' => 'Cartao de debito',
            $payment->card_type === 'credit' => 'Cartao de credito',
            default => 'Cartao',
        };

        return array_values(array_filter([
            'Pagamento: '.$label,
            // Linha própria: junto do pagamento a bandeira era cortada na bobina de 32 colunas.
            $payment->card_brand ? 'Bandeira: '.Str::upper($payment->card_brand) : null,
            $payment->card_auth_code ? 'Autorizacao: '.$payment->card_auth_code : null,
            $payment->acquirer_transaction_id ? 'NSU: '.$payment->acquirer_transaction_id : null,
        ]));
    }

    private function width(?int $width): int
    {
        return max(24, $width ?? (int) config('connecttef.print_width', 32));
    }

    private function ascii(string $text): string
    {
        return Str::ascii($text);
    }

    /**
     * Quebra em linhas de até $width (palavra maior que a linha é partida): nada some do papel.
     *
     * @return array<int, string>
     */
    private function wrap(string $text, int $width): array
    {
        $text = rtrim($this->ascii($text));
        $indent = str_repeat(' ', strspn($text, ' '));

        return explode("\n", $indent.wordwrap(ltrim($text), $width - strlen($indent), "\n".$indent, true));
    }

    /** @return array<int, string> */
    private function centered(string $text, int $width): array
    {
        return trim($text) === '' ? [] : array_map(fn (string $row) => $this->center($row, $width), $this->wrap($text, $width));
    }

    private function center(string $text, int $width): string
    {
        $text = mb_substr($text, 0, $width);

        return str_repeat(' ', intdiv($width - mb_strlen($text), 2)).$text;
    }

    private function pad(string $left, string $right, int $width): string
    {
        $left = rtrim($this->ascii($left));
        $right = trim($this->ascii($right));

        if (strlen($left) + 1 + strlen($right) <= $width) {
            return $left.str_repeat(' ', $width - strlen($left) - strlen($right)).$right;
        }

        $leftLines = $this->wrap($left, $width);
        $rightLines = array_map(
            fn (string $part) => str_pad($part, $width, ' ', STR_PAD_LEFT),
            $this->wrap($right, $width),
        );

        return implode("\n", [...$leftLines, ...$rightLines]);
    }
}

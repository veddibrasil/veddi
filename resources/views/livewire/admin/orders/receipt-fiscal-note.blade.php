<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>DANFE NFC-e {{ $order->order_number }}</title>
    @php
        $paperWidth = (int) ($paperWidth ?? 80);
        $raw = $note->raw_response;
        $issuer = $note->issuerDetails();
        $issuerCnpj = preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', preg_replace('/\D/', '', $issuer['cnpj'] ?? ''));
        $accessKey = preg_replace('/\D/', '', (string) $note->access_key);
        $consumerDocument = $note->data['customer_cpf_cnpj'] ?? null;
        $authorizedAt = filled($raw['data_autorizacao'] ?? null)
            ? rescue(fn () => \Illuminate\Support\Carbon::parse($raw['data_autorizacao'])->format('d/m/Y H:i:s'), $raw['data_autorizacao'], false)
            : null;
        $paymentLabel = match ($order->payment_method) {
            'pix' => 'PIX',
            'card', 'credit_card' => 'Cartao',
            'cash' => 'Dinheiro',
            'split' => 'Dividido',
            default => $order->payment_method,
        };
    @endphp
    @include('print._thermal-styles', ['paperWidth' => $paperWidth])
</head>
<body>

    {{-- Emitente --}}
    <div class="center brand">{{ $issuer['name'] }}</div>
    @if ($issuerCnpj)
        <div class="center sm">CNPJ: {{ $issuerCnpj }}</div>
    @endif
    @if ($issuer['street'])
        <div class="center sm">
            {{ $issuer['street'] }}{{ $issuer['number'] ? ', '.$issuer['number'] : '' }}
            {{ $issuer['neighborhood'] ? ' - '.$issuer['neighborhood'] : '' }}{{ $issuer['city'] ? ' - '.$issuer['city'] : '' }}{{ $issuer['state'] ? '/'.$issuer['state'] : '' }}
        </div>
    @endif

    <div class="divider"></div>
    <div class="center bold">DANFE NFC-e</div>
    <div class="center sm">Documento Auxiliar da Nota Fiscal de Consumidor Eletronica</div>

    @if ($note->environment === 'homologacao')
        <div class="warning">EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL</div>
    @endif

    <div class="divider"></div>

    {{-- Itens --}}
    @foreach ($order->items as $item)
        <table class="row">
            <tr>
                <td class="item-title">{{ $item->quantity }}x {{ $item->product_name }}</td>
                <td class="item-price">R$&nbsp;{{ number_format($item->subtotal, 2, ',', '.') }}</td>
            </tr>
            <tr>
                <td colspan="2" class="item-qty">R$&nbsp;{{ number_format($item->unit_price, 2, ',', '.') }} / un.</td>
            </tr>
        </table>
    @endforeach

    <div class="divider"></div>

    {{-- Totais --}}
    <table class="row">
        <tr>
            <td>Qtd. total de itens</td>
            <td class="val">{{ $order->items->sum('quantity') }}</td>
        </tr>
        <tr>
            <td>Subtotal</td>
            <td class="val">R$&nbsp;{{ number_format($order->subtotal, 2, ',', '.') }}</td>
        </tr>
        @if ($order->delivery_fee > 0)
            <tr>
                <td>Frete</td>
                <td class="val">R$&nbsp;{{ number_format($order->delivery_fee, 2, ',', '.') }}</td>
            </tr>
        @endif
        @if (($order->service_fee + $order->couvert_fee) > 0)
            <tr>
                <td>Acrescimos</td>
                <td class="val">R$&nbsp;{{ number_format($order->service_fee + $order->couvert_fee, 2, ',', '.') }}</td>
            </tr>
        @endif
        @if (($order->discount + ($order->manual_discount ?? 0)) > 0)
            <tr>
                <td>Descontos</td>
                <td class="val">- R$&nbsp;{{ number_format($order->discount + ($order->manual_discount ?? 0), 2, ',', '.') }}</td>
            </tr>
        @endif
        <tr class="total-row">
            <td class="total-label">VALOR A PAGAR</td>
            <td class="total-value">R$&nbsp;{{ number_format($order->total, 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Forma de pagamento</td>
            <td class="val">{{ $paymentLabel }}</td>
        </tr>
    </table>

    <div class="divider"></div>

    {{-- Consulta e chave --}}
    <div class="center sm">Consulte pela Chave de Acesso em</div>
    <div class="center sm key">{{ $raw['url_consulta_nf'] ?? 'www.nfce.fazenda.gov.br' }}</div>
    @if ($accessKey)
        <div class="center sm" style="margin-top: 2px;">
            @if ($paperWidth <= 58)
                @foreach (array_chunk(str_split($accessKey, 4), 6) as $lineGroups)
                    <div>{{ implode(' ', $lineGroups) }}</div>
                @endforeach
            @else
                <div class="key">{{ chunk_split($accessKey, 4, ' ') }}</div>
            @endif
        </div>
    @endif

    <div class="divider"></div>

    {{-- Consumidor --}}
    <div class="center sm">
        @if ($consumerDocument)
            CONSUMIDOR CPF/CNPJ: {{ $consumerDocument }}
        @else
            CONSUMIDOR NAO IDENTIFICADO
        @endif
    </div>

    <div class="divider"></div>

    {{-- Identificação da nota --}}
    <div class="center sm bold">
        NFC-e n. {{ $note->number ?? ($raw['numero'] ?? '-') }} Serie {{ $note->series ?? ($raw['serie'] ?? '-') }}
    </div>
    @if ($note->protocol ?? ($raw['protocolo'] ?? null))
        <div class="center sm key">Protocolo de autorizacao: {{ $note->protocol ?? $raw['protocolo'] }}</div>
    @endif
    @if ($authorizedAt)
        <div class="center sm">Data de autorizacao: {{ $authorizedAt }}</div>
    @endif

    @if ($qrCode)
        <div class="qr-wrap">
            <img src="{{ $qrCode }}" class="qr-img" alt="QR Code NFC-e">
        </div>
    @endif

</body>
</html>

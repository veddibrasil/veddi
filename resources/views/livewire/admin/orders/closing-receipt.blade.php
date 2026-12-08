<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Fechamento de Pedidos {{ $report['date']->format('d/m/Y') }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: DejaVu Sans Mono, monospace; font-size: 10px; color: #000; background: #fff; padding: 10px 6px; }
        .center { text-align: center; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .sm { font-size: 9px; }
        .muted { color: #000; }
        .brand { color: #000; }
        .divider { border-top: 1px dashed #000; margin: 5px 0; }
        .row { width: 100%; border-collapse: collapse; margin: 1px 0; }
        .row td { padding: 1px 0; vertical-align: top; }
        .total-label { font-weight: bold; font-size: 13px; padding-top: 3px; color: #000; }
        .total-value { font-weight: bold; font-size: 13px; text-align: right; padding-top: 3px; color: #000; }
        .type-banner { text-align: center; font-weight: bold; font-size: 11px; letter-spacing: 2px; padding: 5px 0; margin-bottom: 5px; background-color: #000; color: #ffffff; }
        .channel-banner { font-weight: bold; font-size: 10px; letter-spacing: 1px; padding: 3px 4px; margin: 6px 0 2px; border-top: 2px solid #000; color: #000; }
        .footer { text-align: center; font-size: 9px; color: #000; }
        .section-title { font-weight: bold; font-size: 10px; letter-spacing: 1px; color: #000; margin-top: 2px; }
    </style>
</head>
<body>
    {{-- Cabeçalho --}}
    <div class="center bold brand" style="font-size: 13px;">{{ $company?->name ?? config('app.name') }}</div>

    <div class="divider"></div>

    <div class="type-banner">FECHAMENTO DE PEDIDOS</div>

    <table class="row">
        <tr>
            <td>Data</td>
            <td class="right">{{ $report['date']->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td>Emitido em</td>
            <td class="right">{{ now()->format('d/m/Y H:i:s') }}</td>
        </tr>
    </table>

    @foreach (['delivery' => 'DELIVERY', 'pdv' => 'PDV', 'geral' => 'GERAL'] as $key => $label)
        @php $channel = $report[$key]; @endphp
        <div class="channel-banner">{{ $label }}</div>
        <table class="row">
            <tr>
                <td>Pedidos</td>
                <td class="right">{{ $channel['count'] }}</td>
            </tr>
            <tr>
                <td>Cancelados/reembolsados</td>
                <td class="right">{{ $channel['cancelled_count'] }}</td>
            </tr>
            @if ($channel['pending_count'] > 0)
                <tr>
                    <td>Aguardando pagamento</td>
                    <td class="right">{{ $channel['pending_count'] }}</td>
                </tr>
            @endif
            <tr>
                <td>Descontos</td>
                <td class="right">R$ {{ number_format($channel['discounts'], 2, ',', '.') }}</td>
            </tr>
            <tr>
                <td>Dinheiro</td>
                <td class="right">R$ {{ number_format($channel['payments']['cash'], 2, ',', '.') }}</td>
            </tr>
            <tr>
                <td>PIX</td>
                <td class="right">R$ {{ number_format($channel['payments']['pix'], 2, ',', '.') }}</td>
            </tr>
            <tr>
                <td>Cartão</td>
                <td class="right">R$ {{ number_format($channel['payments']['card'], 2, ',', '.') }}</td>
            </tr>
            @if ($channel['payments']['split'] > 0)
                <tr>
                    <td>Dividido</td>
                    <td class="right">R$ {{ number_format($channel['payments']['split'], 2, ',', '.') }}</td>
                </tr>
            @endif
            @if ($channel['payments']['other'] > 0)
                <tr>
                    <td>Outros</td>
                    <td class="right">R$ {{ number_format($channel['payments']['other'], 2, ',', '.') }}</td>
                </tr>
            @endif
            <tr style="border-top: 1px solid #000;">
                <td class="total-label">TOTAL {{ $label }}</td>
                <td class="total-value">R$ {{ number_format($channel['revenue'], 2, ',', '.') }}</td>
            </tr>
            @if ($channel['staff']['count'] > 0)
                <tr>
                    <td class="sm">Consumo de funcionários ({{ $channel['staff']['count'] }}) — fora do total</td>
                    <td class="right sm">R$ {{ number_format($channel['staff']['total'], 2, ',', '.') }}</td>
                </tr>
            @endif
        </table>
    @endforeach

    <div class="divider"></div>

    <div class="footer">Fim do fechamento de pedidos — {{ $report['date']->format('d/m/Y') }}</div>

</body>
</html>

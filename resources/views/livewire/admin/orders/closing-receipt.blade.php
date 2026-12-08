<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Fechamento de Pedidos {{ $report['date']->format('d/m/Y') }}</title>
    @php $paperWidth = (int) ($paperWidth ?? 80); @endphp
    @include('print._thermal-styles', ['paperWidth' => $paperWidth])
</head>
<body>
    {{-- Cabeçalho --}}
    <div class="center brand">{{ $company?->name ?? config('app.name') }}</div>

    <div class="divider"></div>

    <div class="type-banner">FECHAMENTO DE PEDIDOS</div>

    <table class="row">
        <tr>
            <td>Data</td>
            <td class="val">{{ $report['date']->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td>Emitido em</td>
            <td class="val">{{ now()->format('d/m/Y H:i:s') }}</td>
        </tr>
    </table>

    @foreach (['delivery' => 'DELIVERY', 'pdv' => 'PDV', 'geral' => 'GERAL'] as $key => $label)
        @php $channel = $report[$key]; @endphp
        <div class="channel-banner">{{ $label }}</div>
        <table class="row">
            <tr>
                <td>Pedidos</td>
                <td class="val">{{ $channel['count'] }}</td>
            </tr>
            <tr>
                <td>Cancelados/reembolsados</td>
                <td class="val">{{ $channel['cancelled_count'] }}</td>
            </tr>
            @if ($channel['pending_count'] > 0)
                <tr>
                    <td>Aguardando pagamento</td>
                    <td class="val">{{ $channel['pending_count'] }}</td>
                </tr>
            @endif
            <tr>
                <td>Descontos</td>
                <td class="val">R$&nbsp;{{ number_format($channel['discounts'], 2, ',', '.') }}</td>
            </tr>
            <tr>
                <td>Dinheiro</td>
                <td class="val">R$&nbsp;{{ number_format($channel['payments']['cash'], 2, ',', '.') }}</td>
            </tr>
            <tr>
                <td>PIX</td>
                <td class="val">R$&nbsp;{{ number_format($channel['payments']['pix'], 2, ',', '.') }}</td>
            </tr>
            <tr>
                <td>Cartão</td>
                <td class="val">R$&nbsp;{{ number_format($channel['payments']['card'], 2, ',', '.') }}</td>
            </tr>
            @if ($channel['payments']['split'] > 0)
                <tr>
                    <td>Dividido</td>
                    <td class="val">R$&nbsp;{{ number_format($channel['payments']['split'], 2, ',', '.') }}</td>
                </tr>
            @endif
            @if ($channel['payments']['other'] > 0)
                <tr>
                    <td>Outros</td>
                    <td class="val">R$&nbsp;{{ number_format($channel['payments']['other'], 2, ',', '.') }}</td>
                </tr>
            @endif
            <tr class="total-row">
                <td class="total-label">TOTAL {{ $label }}</td>
                <td class="total-value">R$&nbsp;{{ number_format($channel['revenue'], 2, ',', '.') }}</td>
            </tr>
            @if ($channel['staff']['count'] > 0)
                <tr>
                    <td class="sm">Consumo de funcionários ({{ $channel['staff']['count'] }}) — fora do total</td>
                    <td class="val sm">R$&nbsp;{{ number_format($channel['staff']['total'], 2, ',', '.') }}</td>
                </tr>
            @endif
        </table>
    @endforeach

    <div class="divider"></div>

    <div class="footer">Fim do fechamento de pedidos — {{ $report['date']->format('d/m/Y') }}</div>

</body>
</html>

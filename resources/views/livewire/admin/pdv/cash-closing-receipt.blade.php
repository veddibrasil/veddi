<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Fechamento de Caixa #{{ $report['session']->id }}</title>
    @php
        $session = $report['session'];
        $companyName = (string) ($company?->name ?? config('app.name'));
        $paperWidth = (int) ($paperWidth ?? 80);
    @endphp
    @include('print._thermal-styles', ['paperWidth' => $paperWidth])
</head>
<body>

    {{-- Cabeçalho --}}
    <div class="center brand">{{ $companyName }}</div>
    @if ($session->branch && mb_strtolower(trim((string) $session->branch->name)) !== mb_strtolower(trim($companyName)))
        <div class="center muted" style="margin-top: 2px;">{{ $session->branch->name }}</div>
    @endif

    <div class="divider"></div>

    <div class="type-banner">FECHAMENTO DE CAIXA</div>

    <table class="row">
        <tr>
            <td>Terminal</td>
            <td class="val-wrap">{{ $session->terminal_name ?? '—' }}</td>
        </tr>
        <tr>
            <td>Operador</td>
            <td class="val-wrap">{{ $session->user->name ?? '—' }}</td>
        </tr>
        <tr>
            <td>Abertura</td>
            <td class="val">{{ $session->created_at->format('d/m/Y H:i:s') }}</td>
        </tr>
        <tr>
            <td>Fechamento</td>
            <td class="val">{{ $session->closed_at->format('d/m/Y H:i:s') }}</td>
        </tr>
    </table>

    <div class="divider"></div>

    {{-- Saldo --}}
    <table class="row">
        <tr>
            <td>Abertura</td>
            <td class="val">R$&nbsp;{{ number_format($report['opening'], 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Entrada (dinheiro)</td>
            <td class="val">R$&nbsp;{{ number_format($report['cash_sales'], 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Suprimentos</td>
            <td class="val">R$&nbsp;{{ number_format($report['supplies'], 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Retiradas</td>
            <td class="val negative">- R$&nbsp;{{ number_format($report['withdrawals'], 2, ',', '.') }}</td>
        </tr>
        <tr class="total-row">
            <td class="total-label">SALDO ESPERADO</td>
            <td class="total-value">R$&nbsp;{{ number_format($report['expected'], 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Saldo contado</td>
            <td class="val">R$&nbsp;{{ number_format($report['closing'], 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td class="bold {{ $report['difference'] < 0 ? 'negative' : '' }}">Diferença</td>
            <td class="val bold {{ $report['difference'] < 0 ? 'negative' : '' }}">R$&nbsp;{{ number_format($report['difference'], 2, ',', '.') }}</td>
        </tr>
    </table>

    @if ($session->reconciliation_notes)
        <div class="sm" style="margin-top: 3px;"><span class="bold">Obs:</span> {{ $session->reconciliation_notes }}</div>
    @endif

    <div class="divider"></div>

    {{-- Vendas por forma de pagamento --}}
    <div class="section-title">VENDAS POR FORMA DE PAGAMENTO</div>
    <table class="row">
        <tr>
            <td>Dinheiro</td>
            <td class="val">R$&nbsp;{{ number_format($report['payments']['cash'], 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td>PIX</td>
            <td class="val">R$&nbsp;{{ number_format($report['payments']['pix'], 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Cartão</td>
            <td class="val">R$&nbsp;{{ number_format($report['payments']['credit_card'], 2, ',', '.') }}</td>
        </tr>
        <tr class="total-row">
            <td class="total-label">TOTAL VENDAS</td>
            <td class="total-value">R$&nbsp;{{ number_format($report['revenue'], 2, ',', '.') }}</td>
        </tr>
    </table>

    @if ($report['cards']['count'] > 0)
        <div class="divider"></div>
        <div class="section-title">CARTÕES (MAQUININHA)</div>
        <table class="row">
            @if ($report['cards']['by_type']['credit'] > 0)
                <tr><td>Crédito</td><td class="val">R$&nbsp;{{ number_format($report['cards']['by_type']['credit'], 2, ',', '.') }}</td></tr>
            @endif
            @if ($report['cards']['by_type']['debit'] > 0)
                <tr><td>Débito</td><td class="val">R$&nbsp;{{ number_format($report['cards']['by_type']['debit'], 2, ',', '.') }}</td></tr>
            @endif
            @if ($report['cards']['by_type']['untyped'] > 0)
                <tr><td>Sem tipo</td><td class="val">R$&nbsp;{{ number_format($report['cards']['by_type']['untyped'], 2, ',', '.') }}</td></tr>
            @endif
        </table>
        @if (($report['cards']['by_integration']['integrated'] ?? 0) > 0)
            <div class="sm muted" style="margin-top: 3px;">Integrada × manual</div>
            <table class="row">
                <tr><td>Maquininha integrada</td><td class="val">R$&nbsp;{{ number_format($report['cards']['by_integration']['integrated'], 2, ',', '.') }}</td></tr>
                <tr><td>Registro manual</td><td class="val">R$&nbsp;{{ number_format($report['cards']['by_integration']['manual'], 2, ',', '.') }}</td></tr>
            </table>
        @endif
        <div class="sm muted" style="margin-top: 3px;">Por bandeira</div>
        <table class="row">
            @foreach ($report['cards']['by_brand'] as $brand => $brandTotal)
                <tr><td>{{ $brand }}</td><td class="val">R$&nbsp;{{ number_format($brandTotal, 2, ',', '.') }}</td></tr>
            @endforeach
        </table>
        <div class="sm muted">{{ $report['cards']['count'] }} venda(s) · {{ $report['cards']['with_nsu'] }} com NSU · {{ $report['cards']['without_nsu'] }} sem NSU</div>
        <table class="row" style="margin-top: 3px;">
            @foreach ($report['cards']['items'] as $card)
                <tr>
                    <td class="sm">#{{ $card['order_number'] }} {{ $card['type'] === 'debit' ? 'Déb' : 'Créd' }}{{ $card['type'] !== 'debit' && $card['installments'] > 1 ? ' '.$card['installments'].'x' : '' }} · {{ $card['brand'] }} · NSU {{ $card['nsu'] ?? '—' }}</td>
                    <td class="val sm">R$&nbsp;{{ number_format($card['amount'], 2, ',', '.') }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($report['staff']['orders'] > 0)
        <div class="divider"></div>
        <div class="section-title">CONSUMO DE FUNCIONÁRIOS</div>
        <div class="sm muted">Fora do total de vendas e do saldo do caixa.</div>
        <table class="row">
            @foreach ($report['staff']['by_user'] as $staffRow)
                <tr>
                    <td>{{ $staffRow['name'] }} ({{ $staffRow['orders'] }})</td>
                    <td class="val">R$&nbsp;{{ number_format($staffRow['total'], 2, ',', '.') }}</td>
                </tr>
            @endforeach
            <tr class="total-row">
                <td class="bold">TOTAL CONSUMO</td>
                <td class="val bold">R$&nbsp;{{ number_format($report['staff']['total'], 2, ',', '.') }}</td>
            </tr>
        </table>
    @endif

    <div class="divider"></div>

    <table class="row">
        <tr>
            <td>Pedidos</td>
            <td class="val">{{ $report['orders_count'] }}</td>
        </tr>
        <tr>
            <td>Cancelados/reembolsados</td>
            <td class="val">{{ $report['cancelled_count'] }}</td>
        </tr>
        <tr>
            <td>Descontos</td>
            <td class="val">R$&nbsp;{{ number_format($report['discounts'], 2, ',', '.') }}</td>
        </tr>
    </table>

    @if ($report['movements']->isNotEmpty())
        <div class="divider"></div>
        <div class="section-title">HISTÓRICO DE MOVIMENTAÇÃO</div>
        <table class="row">
            @foreach ($report['movements'] as $movement)
                <tr>
                    <td class="sm">
                        {{ $movement->action === 'cash_supply' ? 'Suprimento' : 'Retirada' }}
                        @if ($movement->reason) <span class="muted">({{ $movement->reason }})</span> @endif
                    </td>
                    <td class="val sm {{ $movement->action === 'cash_withdrawal' ? 'negative' : '' }}">
                        {{ $movement->action === 'cash_withdrawal' ? '- ' : '' }}R$&nbsp;{{ number_format((float) $movement->amount, 2, ',', '.') }}
                    </td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($report['top_products']->isNotEmpty())
        <div class="divider"></div>
        <div class="section-title">PRODUTOS MAIS VENDIDOS</div>
        <table class="row">
            @foreach ($report['top_products'] as $i => $product)
                <tr>
                    <td class="sm">{{ $i + 1 }}. {{ $product->product_name }}</td>
                    <td class="val sm">{{ (int) $product->total_qty }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <div class="divider"></div>

    <div class="footer">Fim do fechamento de caixa — sessão #{{ $session->id }}</div>

</body>
</html>

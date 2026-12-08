<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Relatório de Pedidos</title>
    @include('print._a4-report-styles', ['orientation' => 'landscape'])
</head>
<body>
    @php
        $companyName = $company?->name ?? config('app.name');
        $generatedAt = now()->format('d/m/Y \à\s H:i');
        $filters = $filters ?? [];

        // Consumo de funcionário não é venda: sai da receita/ticket médio e vira linha própria.
        $staffOrders   = $orders->whereNotNull('staff_user_id')->whereNotIn('status', ['cancelled', 'refunded']);
        $orders        = $orders->whereNull('staff_user_id')->values();
        $totalCount    = $orders->count();
        $totalRevenue  = $orders->sum('total');
        $averageTicket = $totalCount > 0 ? $totalRevenue / $totalCount : 0;
        $topLabel      = $orders->countBy(fn ($o) => \App\Support\Orders\OrderFulfillment::methodName($o->payment_method))
            ->sortDesc()->keys()->first() ?? '—';
    @endphp

    {{-- Rodapé fixo em todas as páginas --}}
    <div class="page-footer">
        <table class="page-footer-table">
            <tr>
                <td>{{ $companyName }} · Relatório de Pedidos</td>
                <td style="text-align: right;"><span class="page-number"></span></td>
            </tr>
        </table>
    </div>

    <div class="report-header">
        <table class="report-header-table">
            <tr>
                <td>
                    <h1 class="report-title">Relatório de Pedidos</h1>
                    <p class="report-subtitle">{{ $companyName }}</p>
                </td>
                <td class="report-meta">
                    @if (! empty($filters['period']))
                        <div><strong>Período:</strong> {{ $filters['period'] }}</div>
                    @endif
                    <div>Gerado em {{ $generatedAt }}</div>
                </td>
            </tr>
        </table>
        @if (! empty($filters['badges']))
            <div class="report-filters">
                @foreach ($filters['badges'] as $badge)
                    <span class="filter-pill">{{ $badge }}</span>
                @endforeach
            </div>
        @endif
    </div>

    <table class="summary">
        <tr>
            <td>
                <div class="summary-card">
                    <div class="card-label">Total de Pedidos</div>
                    <div class="card-value brand">{{ $totalCount }}</div>
                </div>
            </td>
            <td>
                <div class="summary-card">
                    <div class="card-label">Receita Total</div>
                    <div class="card-value green">R$&nbsp;{{ number_format($totalRevenue, 2, ',', '.') }}</div>
                </div>
            </td>
            <td>
                <div class="summary-card">
                    <div class="card-label">Ticket Médio</div>
                    <div class="card-value blue">R$&nbsp;{{ number_format($averageTicket, 2, ',', '.') }}</div>
                </div>
            </td>
            <td>
                <div class="summary-card">
                    <div class="card-label">Principal Pagamento</div>
                    <div class="card-value dark">{{ $topLabel }}</div>
                </div>
            </td>
        </tr>
    </table>

    <table class="report-table">
        <colgroup>
            <col style="width: 14%;">
            <col style="width: 21%;">
            <col style="width: 16%;">
            <col style="width: 11%;">
            <col style="width: 9%;">
            <col style="width: 7%;">
            <col style="width: 13%;">
            <col style="width: 9%;">
        </colgroup>
        <thead>
            <tr>
                <th>Número</th>
                <th>Cliente</th>
                <th>Filial</th>
                <th>Data</th>
                <th>Pagamento</th>
                <th>Tipo</th>
                <th>Status</th>
                <th class="right">Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($orders as $order)
                @php
                    $statusClass = match(true) {
                        in_array($order->status, ['paid', 'delivered'])  => 'badge-green',
                        in_array($order->status, ['preparing', 'ready']) => 'badge-blue',
                        $order->status === 'cancelled'                   => 'badge-red',
                        $order->status === 'awaiting_payment'            => 'badge-yellow',
                        default                                          => 'badge-gray',
                    };
                @endphp
                <tr>
                    <td class="mono">{{ $order->order_number }}</td>
                    <td>{{ $order->customer->name ?? '—' }}</td>
                    <td>{{ $order->branch->name ?? '—' }}</td>
                    <td class="nowrap">{{ $order->created_at->format('d/m/Y H:i') }}</td>
                    <td class="nowrap">{{ \App\Support\Orders\OrderFulfillment::methodName($order->payment_method) }}</td>
                    <td class="nowrap">{{ \App\Support\Orders\OrderFulfillment::for($order)->label() }}</td>
                    <td class="nowrap"><span class="badge {{ $statusClass }}">{{ $order->status_label }}</span></td>
                    <td class="right">R$&nbsp;{{ number_format($order->total, 2, ',', '.') }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty-state">Nenhum pedido no período.</td></tr>
            @endforelse
        </tbody>
    </table>

    <p class="report-summary-footer">
        <strong>Total:</strong> {{ $totalCount }} pedido(s) &nbsp;·&nbsp;
        <strong>Receita:</strong> R$&nbsp;{{ number_format($totalRevenue, 2, ',', '.') }}
        @if ($staffOrders->isNotEmpty())
            &nbsp;·&nbsp; Consumo de funcionários (fora da receita): {{ $staffOrders->count() }} pedido(s), R$&nbsp;{{ number_format($staffOrders->sum('total'), 2, ',', '.') }}
        @endif
    </p>

</body>
</html>

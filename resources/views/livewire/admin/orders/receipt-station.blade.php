<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Cupom {{ strtoupper($station) }} {{ $order->order_number }}</title>
    @php $marketplace = $order->marketplaceDetails(); @endphp
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: DejaVu Sans Mono, monospace; font-size: 9px; color: #1a0025; background: #fff; padding: 10px 10px; }
        .center { text-align: center; }
        .bold { font-weight: bold; }
        .sm { font-size: 8px; }
        .muted { color: #8b5a9e; }
        .divider { border-top: 1px dashed #c06eec; margin: 5px 0; }
        .type-banner { text-align: center; font-weight: bold; font-size: 11px; letter-spacing: 2px; padding: 5px 0; margin-bottom: 5px; background-color: {{ ['cozinha' => '#c2410c', 'bar' => '#1d4ed8', 'entrega' => '#15803d'][$station] }}; color: #ffffff; }
        .order-number { font-weight: bold; }
        .item-name { font-weight: bold; font-size: 10px; }
        .item-block { margin: 6px 0; }
        .handoff { margin-top: 4px; }
        .handoff-big { font-size: 14px; letter-spacing: 1px; padding: 2px 0; }
        .handoff-tall { font-size: 12px; padding: 2px 0; }
    </style>
</head>
<body>

    <div class="center bold" style="font-size: 13px;">{{ $company?->name ?? config('app.name') }}</div>
    <div class="center muted">{{ $order->branch->name }}</div>

    <div class="divider"></div>

    <div class="type-banner">{{ ['cozinha' => 'COZINHA', 'bar' => 'BAR', 'entrega' => 'ENTREGA'][$station] }}</div>

    @if ($order->scheduled_at && ! $marketplace)
        <div class="type-banner" style="background-color: #b45309;">
            AGENDADO: {{ $order->scheduled_at->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }}
        </div>
    @endif

    <table style="width: 100%;">
        <tr>
            <td>Pedido</td>
            <td style="text-align: right;" class="order-number">{{ $marketplace ? $marketplace->channelLabel().' #'.$marketplace->displayId() : $order->order_number }}</td>
        </tr>
        @if ($order->totemTicket())
            <tr>
                <td>Senha</td>
                <td style="text-align: right;" class="order-number">{{ $order->totemTicket() }}</td>
            </tr>
        @endif
        @if ($order->table_label)
            <tr>
                <td>Mesa/Comanda</td>
                <td style="text-align: right;">{{ $order->table_label }}</td>
            </tr>
        @endif
        <tr>
            <td>Hora</td>
            <td style="text-align: right;">{{ $order->created_at->format('d/m/Y H:i') }}</td>
        </tr>
    </table>

    @if ($marketplace)
        <div class="divider"></div>
        @foreach ($marketplace->receiptLines($station) as $line)
            <div class="{{ $line['bold'] ? 'bold' : '' }}">{{ $line['text'] }}</div>
        @endforeach
    @endif

    <div class="divider"></div>

    @forelse ($items as $item)
        <div class="item-block">
            <div class="item-name">{{ $item->quantity }}x {{ $item->product_name }}</div>
            @foreach ($item->options ?? [] as $group)
                @if (!empty($group['selections']))
                    <div class="sm" style="padding-left: 8px;">
                        <span class="bold">{{ $group['group_name'] ?? 'Opcoes' }}:</span>
                        @foreach ($group['selections'] as $sel)
                            <br>&nbsp;&nbsp;&bull; {{ $sel['qty'] }}x {{ $sel['name'] }}
                        @endforeach
                    </div>
                @endif
            @endforeach
            @if ($item->notes)
                <div class="bold" style="padding-left: 8px;">Obs: {{ $item->notes }}</div>
            @endif
        </div>
    @empty
        <div class="center muted" style="padding: 10px 0;">Nenhum item desta estação neste pedido.</div>
    @endforelse

    <div class="divider"></div>

    @if ($order->notes)
        <div class="bold"><span>Obs. do pedido: </span>{{ $order->notes }}</div>
        <div class="divider"></div>
    @endif

    {{-- Rodapé de entrega/retirada: mesmas linhas do térmico (EscPosPrinterService::handoffFooterLines). --}}
    @if (! empty($handoffFooter))
        <div class="handoff">
            @foreach ($handoffFooter as $line)
                @if ($line['divider'])
                    <div class="divider"></div>
                @else
                    <div class="{{ $line['bold'] ? 'bold' : '' }} {{ $line['center'] ? 'center' : '' }} {{ $line['size'] === 'big' ? 'handoff-big' : ($line['size'] === 'tall' ? 'handoff-tall' : '') }}">{{ $line['text'] }}</div>
                @endif
            @endforeach
        </div>
    @endif

</body>
</html>

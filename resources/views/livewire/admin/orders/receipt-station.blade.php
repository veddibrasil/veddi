<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Cupom {{ strtoupper($station) }} {{ $order->order_number }}</title>
    @php
        $marketplace = $order->marketplaceDetails();
        $paperWidth = (int) ($paperWidth ?? 80);
    @endphp
    @include('print._thermal-styles', ['paperWidth' => $paperWidth])
</head>
<body>

    @php
        $fulfillment = \App\Support\Orders\OrderFulfillment::for($order);
        $companyName = (string) ($company?->name ?? config('app.name'));
        $shortNumber = $order->totemTicket()
            ?? ($marketplace
                ? '#'.$marketplace->displayId()
                : (preg_match('/(\d+)\s*$/', (string) $order->order_number, $match) ? '#'.$match[1] : $order->order_number));
    @endphp

    {{-- Cozinha/bar não levam cabeçalho da loja: o tipo e o número vêm primeiro. --}}
    @if ($station === 'entrega')
        <div class="center brand">{{ $companyName }}</div>
        @if (mb_strtolower(trim((string) $order->branch->name)) !== mb_strtolower(trim($companyName)))
            <div class="center">{{ $order->branch->name }}</div>
        @endif
        <div class="divider"></div>
    @endif

    <div class="station-banner">{{ $fulfillment->isHandoff() ? '*** '.$fulfillment->banner().' ***' : $fulfillment->banner() }}</div>
    <div class="center bold">== {{ ['cozinha' => 'COZINHA', 'bar' => 'BAR', 'entrega' => 'ENTREGA'][$station] }} ==</div>

    @if ($order->scheduled_at && ! $marketplace)
        <div class="type-banner type-banner-sub" style="margin-top: 3px;">
            AGENDADO: {{ $order->scheduled_at->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }}
        </div>
    @endif

    <div class="short-number">{{ $shortNumber }}</div>

    <div>Pedido: {{ $marketplace ? $marketplace->channelLabel().' #'.$marketplace->displayId() : $order->order_number }}</div>
    @if ($order->totemTicket())
        <div class="bold">Senha: {{ $order->totemTicket() }}</div>
    @endif
    @if ($order->table_label)
        <div class="bold">Mesa/Comanda: {{ $order->table_label }}</div>
    @endif
    <div>Data: {{ $order->created_at->format('d/m/Y H:i') }}</div>

    @if ($marketplace)
        <div class="divider"></div>
        @foreach ($marketplace->receiptLines($station) as $line)
            <div class="{{ $line['bold'] ? 'bold' : '' }}">{{ $line['text'] }}</div>
        @endforeach
    @endif

    <div class="divider-strong"></div>

    @forelse ($items as $item)
        @unless ($loop->first)
            <div class="divider"></div>
        @endunless
        <div class="item-name">{{ $item->quantity }}x {{ $item->product_name }}</div>
        @foreach ($item->options ?? [] as $group)
            @if (!empty($group['selections']))
                @if (preg_match('/[\p{L}\p{N}]/u', (string) ($group['group_name'] ?? 'Opcoes')))
                    <div class="group">{{ $group['group_name'] ?? 'Opcoes' }}:</div>
                @endif
                @foreach ($group['selections'] as $sel)
                    <div class="option">&gt; {{ $sel['qty'] }}x {{ $sel['name'] }}</div>
                @endforeach
            @endif
        @endforeach
        @if ($item->notes)
            <div class="option">Obs: {{ $item->notes }}</div>
        @endif
    @empty
        <div class="center" style="padding: 10px 0;">Nenhum item desta estação neste pedido.</div>
    @endforelse

    <div class="divider-strong"></div>

    @if ($items->isNotEmpty())
        <div class="center bold">{{ (int) $items->sum('quantity') === 1 ? '1 ITEM' : (int) $items->sum('quantity').' ITENS' }}</div>
        <div class="divider"></div>
    @endif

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
                    <div class="{{ $line['bold'] ? 'bold' : '' }} {{ $line['center'] ? 'center' : '' }} {{ $line['size'] === 'tall' ? 'handoff-tall' : '' }}">{{ $line['text'] }}</div>
                @endif
            @endforeach
        </div>
    @endif

</body>
</html>

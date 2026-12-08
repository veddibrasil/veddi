<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Cupom {{ $order->order_number }}</title>
    @php $marketplace = $order->marketplaceDetails(); @endphp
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
        .item-qty { font-size: 9px; color: #000; padding-bottom: 2px; }
        .total-label { font-weight: bold; font-size: 13px; padding-top: 3px; color: #000; }
        .total-value { font-weight: bold; font-size: 13px; text-align: right; padding-top: 3px; color: #000; }
        .type-banner { text-align: center; font-weight: bold; font-size: 11px; letter-spacing: 2px; padding: 5px 0; margin-bottom: 5px; background-color: #000; color: #ffffff; }
        .order-number { color: #000; font-weight: bold; }
        .troco { color: #000; font-weight: bold; }
        .footer { text-align: center; font-size: 9px; color: #000; }
        .option-price { color: #000; }
        .address-bar { margin-top: 4px; border-left: 3px solid #000; padding-left: 5px; }
    </style>
</head>
<body>

    {{-- Cabeçalho --}}
    <div class="center bold brand" style="font-size: 13px;">{{ $company?->name ?? config('app.name') }}</div>
    @if (mb_strtolower(trim($order->branch->name)) !== mb_strtolower(trim((string) ($company?->name ?? config('app.name')))))
        <div class="center muted" style="margin-top: 2px;">{{ $order->branch->name }}</div>
    @endif
    @if ($order->branch->address)
        <div class="center sm muted">{{ $order->branch->displayAddress() }}</div>
    @endif

    <div class="divider"></div>

    {{-- Tipo de pedido em destaque --}}
    @if ($order->isDeliveryOrder())
        <div class="type-banner">ENTREGA</div>
    @elseif ($order->order_type === 'pdv' && $order->delivery_type === 'retirar')
        <div class="type-banner">RETIRADA NO LOCAL</div>
    @elseif ($order->order_type === 'pdv')
        <div class="type-banner">BALCAO / PDV</div>
    @else
        <div class="type-banner">RETIRADA NO LOCAL</div>
    @endif

    @if ($order->scheduled_at && ! $marketplace)
        <div class="type-banner" style="background-color: #000;">
            AGENDADO: {{ $order->scheduled_at->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }}
        </div>
    @endif

    {{-- Informações do pedido --}}
    <table class="row">
        <tr>
            <td>Pedido</td>
            <td class="right order-number">{{ $marketplace ? $marketplace->channelLabel().' #'.$marketplace->displayId() : $order->order_number }}</td>
        </tr>
        @if ($order->totemTicket())
            <tr>
                <td>Senha</td>
                <td class="right order-number">{{ $order->totemTicket() }}</td>
            </tr>
        @endif
        @if ($marketplace)
            <tr>
                <td class="sm muted">Sistema</td>
                <td class="right sm muted">{{ $order->order_number }}</td>
            </tr>
        @endif
        @if ($order->table_label)
            <tr>
                <td>Mesa/Comanda</td>
                <td class="right bold">{{ $order->table_label }}</td>
            </tr>
        @endif
        <tr>
            <td>Data</td>
            <td class="right">{{ $order->created_at->format('d/m/Y H:i') }}</td>
        </tr>
        @if ($order->attendant)
            <tr>
                <td>Atendente</td>
                <td class="right">{{ $order->attendant->name }}</td>
            </tr>
        @endif
    </table>

    @if ($marketplace)
        <div class="divider"></div>
        @foreach ($marketplace->receiptLines('geral') as $line)
            <div class="{{ $line['bold'] ? 'bold' : '' }}">{{ $line['text'] }}</div>
        @endforeach
    @endif

    <div class="divider"></div>

    {{-- Itens --}}
    @foreach ($order->items as $item)
        <table class="row">
            <tr>
                <td style="width: 65%; font-weight: bold; font-size: 11px;">
                    {{ $item->quantity }}x {{ $item->product_name }}
                </td>
                <td class="right bold" style="font-size: 11px;">R$ {{ number_format($item->subtotal, 2, ',', '.') }}</td>
            </tr>
            @if ($item->quantity > 1)
                <tr>
                    <td colspan="2" class="item-qty" style="padding-left: 8px; color: #000;">
                        R$ {{ number_format($item->unit_price, 2, ',', '.') }} / un.
                    </td>
                </tr>
            @endif
            @foreach ($item->options ?? [] as $group)
                @if (!empty($group['selections']))
                    <tr>
                        <td colspan="2" style="padding-left: 8px; padding-top: 1px; font-size: 10px; color: #000;">
                            @php $hasTitle = (bool) preg_match('/[\p{L}\p{N}]/u', (string) ($group['group_name'] ?? 'Opcoes')); @endphp
                            @if ($hasTitle)
                                <span style="font-weight: bold;">{{ $group['group_name'] ?? 'Opcoes' }}:</span>
                            @endif
                            @foreach ($group['selections'] as $sel)
                                @if ($hasTitle || ! $loop->first)<br>@endif&nbsp;&nbsp;&bull; {{ $sel['qty'] }}x {{ $sel['name'] }}@if ((float) ($sel['additional_price'] ?? 0) > 0) <span class="option-price">(+R$ {{ number_format((float) $sel['additional_price'], 2, ',', '.') }})</span>@endif
                            @endforeach
                        </td>
                    </tr>
                @endif
            @endforeach
            @if ($item->notes)
                <tr>
                    <td colspan="2" class="bold" style="padding-left: 8px; font-size: 9px;">Obs: {{ $item->notes }}</td>
                </tr>
            @endif
        </table>
        @unless ($loop->last)
            <div style="border-top: 1px dashed #000; margin: 3px 0;"></div>
        @endunless
    @endforeach

    <div class="divider"></div>

    {{-- Totais --}}
    <table class="row">
        <tr>
            <td>Subtotal</td>
            <td class="right">R$ {{ number_format($order->subtotal, 2, ',', '.') }}</td>
        </tr>
        @if ($order->delivery_fee > 0)
            <tr>
                <td>Frete</td>
                <td class="right">R$ {{ number_format($order->delivery_fee, 2, ',', '.') }}</td>
            </tr>
        @elseif ($order->order_type === 'delivery' || $order->delivery_address_id)
            <tr>
                <td>Frete</td>
                <td class="right">Gratis</td>
            </tr>
        @endif
        @if ($order->service_fee > 0)
            <tr>
                <td>Taxa de servico</td>
                <td class="right">R$ {{ number_format($order->service_fee, 2, ',', '.') }}</td>
            </tr>
        @endif
        @if ($order->couvert_fee > 0)
            <tr>
                <td>Couvert artistico</td>
                <td class="right">R$ {{ number_format($order->couvert_fee, 2, ',', '.') }}</td>
            </tr>
        @endif
        @if ($order->discount > 0)
            <tr>
                <td>Desconto{{ $order->coupon ? ' ('.$order->coupon->code.')' : '' }}</td>
                <td class="right">- R$ {{ number_format($order->discount, 2, ',', '.') }}</td>
            </tr>
        @endif
        @if (($order->manual_discount ?? 0) > 0)
            <tr>
                <td>{{ $marketplace ? 'Cupom '.$marketplace->channelLabel() : 'Desconto operador' }}</td>
                <td class="right">- R$ {{ number_format($order->manual_discount, 2, ',', '.') }}</td>
            </tr>
        @endif
        <tr style="border-top: 1px solid #000;">
            <td class="total-label">TOTAL</td>
            <td class="total-value">R$ {{ number_format($order->total, 2, ',', '.') }}</td>
        </tr>
    </table>

    <div class="divider"></div>

    {{-- Pagamento (pedido de marketplace: forma de pagamento, troco e cobrança ficam no bloco da plataforma acima) --}}
    @unless ($marketplace)
    <table class="row">
        <tr>
            <td>Pagamento</td>
            <td class="right bold">
                @if ($order->payment_method === 'pix') PIX
                @elseif (in_array($order->payment_method, ['card', 'credit_card'])) Cartao
                @elseif ($order->payment_method === 'cash') Dinheiro
                @elseif ($order->payment_method === 'split') Dividido
                @elseif ($order->payment_method === 'staff') Consumo de funcionario{{ $order->staffUser ? ': '.$order->staffUser->name : '' }}
                @else {{ $order->payment_method }}
                @endif
            </td>
        </tr>
        @if ($order->payment_method === 'split')
            @foreach ($order->payments as $partPayment)
                <tr>
                    <td class="sm">
                        @if ($partPayment->payment_gateway === 'cash') Dinheiro
                        @elseif (in_array($partPayment->payment_gateway, ['card_machine', 'connecttef'], true)) {{ $partPayment->card_type === 'pix' ? 'PIX' : 'Cartao' }}
                        @elseif ($partPayment->payment_gateway === 'pix_manual') PIX
                        @else {{ $partPayment->payment_gateway }}
                        @endif
                    </td>
                    <td class="right sm">R$ {{ number_format($partPayment->amount, 2, ',', '.') }}</td>
                </tr>
            @endforeach
        @endif
        @if (in_array($order->payment_method, ['cash', 'split']) && $order->cash_received > 0)
            <tr>
                <td class="sm">Recebido</td>
                <td class="right sm">R$ {{ number_format($order->cash_received, 2, ',', '.') }}</td>
            </tr>
            <tr>
                <td class="sm troco">Troco</td>
                <td class="right sm troco">R$ {{ number_format($order->cash_change ?? 0, 2, ',', '.') }}</td>
            </tr>
        @endif
        @if ($order->payment?->status === 'paid' && $order->payment->paid_at)
            <tr>
                <td class="sm muted">Pago em</td>
                <td class="right sm muted">{{ $order->payment->paid_at->format('d/m/Y H:i') }}</td>
            </tr>
        @endif
        <tr>
            <td class="bold">Status</td>
            <td class="right bold">{{ $order->payment?->status === 'paid' ? 'PAGO' : 'NAO PAGO' }}</td>
        </tr>
    </table>
    @else
    <table class="row">
        <tr>
            <td class="bold">Pagamento</td>
            <td class="right bold">{{ $marketplace->pendingAmount() > 0 ? 'COBRAR R$ '.number_format($marketplace->pendingAmount(), 2, ',', '.') : 'PAGO NO '.mb_strtoupper($marketplace->channelLabel()) }}</td>
        </tr>
    </table>
    @endunless

    <div class="divider"></div>

    {{-- Cliente --}}
    @php $isGuestCustomer = $order->customer->phone === 'pdv-guest'; @endphp
    @if (!$isGuestCustomer)
        <div class="bold">{{ $order->customer->name }}</div>
        @unless ($marketplace)
            <div class="sm muted">{{ $order->customer->phone }}</div>
        @endunless
    @else
        <div class="muted sm">Cliente balcao</div>
    @endif
    @if ($order->delivery_address_id)
        <div class="address-bar">
            <div class="bold" style="font-size: 8px; letter-spacing: 1px;">ENDERECO DE ENTREGA</div>
            <div style="margin-top: 1px;">
                {{ $order->delivery_address }}{{ $order->delivery_number ? ', '.$order->delivery_number : '' }}
            </div>
            @if ($order->delivery_complement)
                <div>{{ $order->delivery_complement }}</div>
            @endif
            <div>
                {{ $order->delivery_neighborhood }}{{ $order->delivery_city ? ' - '.$order->delivery_city : '' }}
            </div>
        </div>
    @endif

    @if ($order->notes)
        <div class="divider"></div>
        <div class="bold"><span>Obs. do pedido: </span>{{ $order->notes }}</div>
    @endif

    @if ($company?->canUseFiscalNotes() && $order->activeFiscalNote)
        <div class="divider"></div>
        <div class="center sm">
            @if ($order->activeFiscalNote->status === 'authorized')
                <div class="bold brand">NFC-e autorizada</div>
                <div class="muted" style="word-break: break-all;">{{ chunk_split($order->activeFiscalNote->access_key, 4, ' ') }}</div>
            @else
                <div class="muted">NFC-e em processamento</div>
            @endif
        </div>
    @endif

    <div class="divider"></div>

    <div class="footer">Obrigado pela preferencia!</div>

</body>
</html>

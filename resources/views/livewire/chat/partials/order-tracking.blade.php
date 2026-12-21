{{-- Acompanhamento do pedido: mesma estrutura no celular e no computador. --}}
@php
    $tracking = $this->trackingDetails;
    $money = fn (float $value) => 'R$ '.number_format($value, 2, ',', '.');
@endphp

<div class="mc-track-body" wire:key="tracking-view">
    @if (! $tracking)
        <section class="mc-track-card text-center">
            <p class="text-4xl" aria-hidden="true">🔗</p>
            <h1 class="mt-2 text-lg font-extrabold text-gray-900">Acompanhar pedido</h1>
            <p class="mt-1 text-sm text-gray-600">Abra o link exclusivo que você guardou ao concluir a compra para acompanhar seu pedido.</p>
            @error('trackingLink') <p role="alert" class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
            <a href="{{ route('chat.company', ['company' => $currentCompany->slug]) }}" class="mc-track-button mt-4">Fazer um novo pedido</a>
        </section>
    @else
        @unless ($tracking['final'])
            <div wire:poll.15s="checkPaymentStatus" class="hidden"></div>
        @endunless

        <section class="mc-track-card mc-track-hero" data-tone="{{ $tracking['tone'] }}">
            <span class="mc-track-icon" aria-hidden="true">{{ $tracking['icon'] }}</span>
            <h1 class="mc-track-title" aria-live="polite" aria-atomic="true">{{ $tracking['headline'] }}</h1>
            <p class="text-sm text-gray-600">{{ $tracking['message'] }}</p>
            @if ($tracking['eta'] ?? null)
                <p class="mt-2 text-sm font-semibold text-gray-900">
                    {{ $tracking['pickup'] ? 'Retirada prevista' : 'Entrega prevista' }} {{ $tracking['eta'] }}
                </p>
            @endif
            @if ($tracking['tone'] === 'cancelled')
                @php $outcome = $this->orderOutcome; @endphp
                @if ($outcome['reason'] || $outcome['refund'])
                    <p class="mt-1 text-sm text-gray-600">{{ trim($outcome['reason'].' '.$outcome['refund']) }}</p>
                @endif
            @endif
            <p class="mt-2 text-xs text-gray-600">
                Pedido <strong class="text-gray-900">{{ $tracking['number'] }}</strong>
                @if ($tracking['placed_at']) · feito em {{ $tracking['placed_at'] }} @endif
                @if ($tracking['scheduled_for']) · agendado para {{ $tracking['scheduled_for'] }} @endif
            </p>

            @if ($tracking['steps'])
                <ol class="mc-track-steps" aria-label="Andamento do pedido">
                    @foreach ($tracking['steps'] as $step)
                        <li data-state="{{ $step['state'] }}" @if ($step['state'] === 'current') aria-current="step" @endif>
                            <span class="mc-track-dot" aria-hidden="true">{{ $step['state'] === 'done' ? '✓' : $loop->iteration }}</span>
                            <span class="mc-track-label">{{ $step['label'] }}</span>
                            <span class="sr-only">{{ ['done' => '(concluído)', 'current' => '(etapa atual)', 'todo' => '(pendente)'][$step['state']] }}</span>
                        </li>
                    @endforeach
                </ol>
            @endif

            @unless ($tracking['final'])
                <p class="mt-3 text-xs text-gray-600">Esta tela atualiza sozinha.</p>
            @endunless
        </section>

        @if ($progress = $this->deliveryProgress)
            <section class="mc-track-card" aria-labelledby="track-delivery" aria-live="polite" data-test="delivery-progress">
                <h2 id="track-delivery" class="mc-track-heading">{{ $progress['arrived'] ? 'O entregador chegou' : 'Entregador a caminho' }}</h2>
                @if ($progress['code'])
                    <p class="mt-2 flex flex-wrap items-center gap-2 text-sm text-gray-700">
                        <span>Código da entrega:</span>
                        <strong class="num inline-block rounded-lg border border-gray-300 bg-gray-100 px-3 py-1 font-mono text-xl tracking-widest text-gray-900">{{ $progress['code'] }}</strong>
                    </p>
                    <p class="mt-1 text-xs text-gray-600">Informe ao entregador para confirmar que o pedido chegou a você.</p>
                @endif
                @if ($progress['point'])
                    <a class="mc-track-button mc-track-button-outline mt-3" rel="noreferrer" target="_blank" href="https://maps.google.com/?q={{ $progress['point'] }}">Ver o entregador no mapa <span class="sr-only">(abre em nova aba)</span></a>
                @endif
            </section>
        @endif

        @if ($this->reviewLink)
            <livewire:chat.review :token="$this->reviewLink" :key="'rate-'.$this->orderId" />
        @endif

        <div class="mc-track-columns">
            <section class="mc-track-card" aria-labelledby="track-items">
                <h2 id="track-items" class="mc-track-heading">Itens do pedido</h2>
                <ul>
                    @foreach ($tracking['items'] as $item)
                        <li class="flex gap-3 py-2.5 border-b border-gray-100">
                            <div class="w-12 h-12 rounded-lg overflow-hidden shrink-0 flex items-center justify-center bg-gray-100 text-xl">
                                @if ($item['image'])
                                    <img src="{{ $item['image'] }}" alt="" width="48" height="48" loading="lazy" decoding="async" class="w-full h-full object-cover">
                                @else
                                    <span aria-hidden="true">🍽️</span>
                                @endif
                            </div>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-semibold text-gray-900 break-words">{{ $item['quantity'] }}× {{ $item['name'] }}</p>
                                @foreach ($item['options'] as $option)
                                    <p class="text-xs text-gray-600 break-words">{{ $option }}</p>
                                @endforeach
                            </div>
                            <p class="text-sm font-semibold text-gray-900 tabular-nums whitespace-nowrap">{{ $money($item['subtotal']) }}</p>
                        </li>
                    @endforeach
                </ul>
                <dl class="mt-3 space-y-1 text-sm text-gray-600 tabular-nums">
                    @if ($tracking['delivery_fee'] > 0 || $tracking['discount'] > 0)
                        <div class="flex justify-between"><dt>Subtotal</dt><dd>{{ $money($tracking['subtotal']) }}</dd></div>
                    @endif
                    @if ($tracking['delivery_fee'] > 0)
                        <div class="flex justify-between"><dt>Entrega</dt><dd>{{ $money($tracking['delivery_fee']) }}</dd></div>
                    @endif
                    @if ($tracking['discount'] > 0)
                        <div class="flex justify-between"><dt>Desconto</dt><dd>− {{ $money($tracking['discount']) }}</dd></div>
                    @endif
                    <div class="flex justify-between items-baseline text-gray-900">
                        <dt class="font-bold">Total</dt><dd class="text-lg font-black">{{ $money($tracking['total']) }}</dd>
                    </div>
                </dl>
            </section>

            <section class="mc-track-card" aria-labelledby="track-store">
                <h2 id="track-store" class="mc-track-heading">{{ $tracking['pickup'] ? 'Retirada no local' : 'Entrega' }}</h2>
                <p class="text-sm font-semibold text-gray-900">{{ $tracking['store']['name'] }}</p>
                @if ($tracking['store']['address'])
                    <p class="text-sm text-gray-600">{{ $tracking['store']['address'] }}</p>
                @endif
                @if ($tracking['store']['phone'])
                    <p class="text-sm text-gray-600">{{ $tracking['store']['phone'] }}</p>
                @endif

                <h2 class="mc-track-heading mt-4">Pagamento</h2>
                <p class="text-sm text-gray-900">{{ $tracking['payment'] }}</p>

                <div class="mt-5 space-y-2">
                    @if ($this->supportWhatsAppUrl)
                        <a href="{{ $this->supportWhatsAppUrl }}" target="_blank" rel="noopener noreferrer" class="mc-track-button mc-track-button-outline">
                            Falar com a loja
                        </a>
                    @endif
                    <a href="{{ route('chat.company', ['company' => $currentCompany->slug]) }}" class="mc-track-button">Fazer uma nova compra</a>
                </div>
            </section>
        </div>
    @endif
</div>

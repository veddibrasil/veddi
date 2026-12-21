<main class="mx-auto min-h-screen max-w-lg space-y-4 bg-slate-950 p-5 pb-[calc(1.5rem+env(safe-area-inset-bottom))]" wire:poll.20s.visible>
    <header class="flex items-center justify-between gap-3">
        <div class="min-w-0">
            <h1 class="text-2xl font-bold">Entregas</h1>
            <p class="truncate text-sm text-slate-300">{{ $d->name }}</p>
        </div>
        <form method="POST" action="{{ route('logout') }}" onsubmit="return confirm('Sair da conta {{ addslashes($d->name) }}?')">
            @csrf
            <button type="submit" class="inline-flex min-h-11 items-center rounded-xl border border-slate-500 px-3 text-sm font-medium text-slate-200 hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300">Sair</button>
        </form>
    </header>

    <div wire:offline role="alert" class="rounded-xl border border-amber-400/50 bg-amber-500/20 p-3 text-sm text-amber-100">Sem conexão — aguarde a internet voltar para confirmar a entrega.</div>

    {{-- Erro de código e de motivo aparece junto ao campo. --}}
    @if ($errors->any() && ! $errors->has('code') && ! $errors->has('reason'))
        <p role="alert" class="rounded-xl border border-red-500/50 bg-red-950/70 p-3 text-sm text-red-100">{{ $errors->first() }}</p>
    @endif

    <p role="status" aria-live="polite" @class(['rounded-xl border border-emerald-500/40 bg-emerald-950/60 p-3 text-sm text-emerald-100', 'sr-only' => $notice === ''])>{{ $notice }}</p>

    @if (! $run)
        <section class="rounded-2xl border border-slate-800 bg-slate-900 p-6 text-center">
            <p class="text-lg font-semibold">Aguardando despacho</p>
            <p class="mt-1 text-sm text-slate-300">Quando a loja montar sua rota, ela aparece aqui.</p>
        </section>
    @elseif ($run->status === 'assigned')
        <section wire:key="assigned-{{ $run->id }}" x-init="navigator.vibrate?.([200, 100, 200])" class="space-y-3 rounded-2xl border border-brand-500/50 bg-slate-900 p-5">
            <p class="text-lg font-semibold">Nova rota: {{ $stops->count() }} {{ $stops->count() === 1 ? 'entrega' : 'entregas' }}</p>
            <button type="button" class="min-h-14 w-full rounded-xl bg-brand-500 text-lg font-semibold text-white hover:bg-brand-400 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-200" wire:click="start" wire:loading.attr="disabled" wire:target="start">
                <span wire:loading.remove wire:target="start">Iniciar rota</span>
                <span wire:loading wire:target="start">Iniciando...</span>
            </button>
        </section>
    @else
        <div wire:key="location-{{ $run->id }}" x-data="{
            timer: null,
            error: false,
            errorMsg: '',
            destroy() { clearInterval(this.timer) },
            toggle() {
                if (this.timer) { this.destroy(); this.timer = null; this.error = false; return }
                if (! navigator.geolocation) {
                    this.error = true
                    this.errorMsg = 'Este aparelho não permite enviar localização.'
                    return
                }
                const send = () => navigator.geolocation.getCurrentPosition(p => {
                    if (! this.timer) return
                    fetch('/entregador/location', {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                        },
                        body: JSON.stringify({ lat: p.coords.latitude, lng: p.coords.longitude, run: {{ $run->id }} }),
                    }).then(r => {
                        const ok = r.status === 204 && ! r.redirected
                        this.error = ! ok
                        if (! ok) this.errorMsg = 'Não foi possível enviar a localização agora.'
                    }).catch(() => {
                        this.error = true
                        this.errorMsg = 'Sem sinal para enviar a localização.'
                    })
                }, () => {
                    this.error = true
                    this.errorMsg = 'Permissão de localização negada ou indisponível.'
                    this.destroy()
                    this.timer = null
                })
                this.error = false
                this.timer = setInterval(send, 20000); send()
            },
        }">
            <button type="button"
                class="min-h-12 w-full rounded-xl border px-4 text-sm font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300"
                :class="timer ? 'border-emerald-400 bg-emerald-950/70 text-emerald-100' : 'border-slate-500 bg-slate-800 text-slate-100 hover:bg-slate-700'"
                :aria-pressed="Boolean(timer).toString()"
                @click="toggle()"
                x-text="timer ? 'Localização ativa · Parar de compartilhar' : 'Compartilhar localização nesta rota'"></button>
            <p x-show="error" x-cloak role="alert" class="mt-2 text-sm text-red-300" x-text="errorMsg"></p>
        </div>
    @endif

    @foreach ($stops as $stop)
        @php
            $order = $orders[$stop->order_id] ?? null;
        @endphp
        @continue(! $order)
        @php
            $address = $this->addressOf($order);
            $mapsUrl = $this->mapsUrlOf($order);
            $contact = $this->contactPhoneOf($order);
            $paymentLabel = $order->paymentOnDeliveryLabel();
            $deliverConfirm = $order->payment_on_delivery
                ? 'Confirmar entrega do pedido '.$order->displayNumber().' e recebimento de R$ '.number_format((float) $order->total, 2, ',', '.').'?'
                : 'Confirmar entrega do pedido '.$order->displayNumber().'?';
        @endphp
        <article class="space-y-4 rounded-2xl border {{ $order->isClosed() ? 'border-red-500' : 'border-slate-800' }} bg-slate-900 p-5" wire:key="stop-{{ $stop->id }}">
            <h2 class="text-xl font-semibold">{{ $stop->sequence }}ª · {{ $order->displayNumber() }}</h2>

            @if ($order->isClosed())
                <p role="alert" class="rounded-xl border border-red-500/60 bg-red-600/20 px-3 py-2 text-sm font-semibold text-red-100">Pedido cancelado — não entregar. Retorne com o pedido à loja.</p>
            @endif

            <p class="text-slate-200">{{ $address }}</p>
            @if ($order->customer?->name)
                <p class="text-sm text-slate-300">{{ \Illuminate\Support\Str::of($order->customer->name)->before(' ') }}</p>
            @endif

            @if ($order->payment_on_delivery && ! $order->isClosed())
                <div class="rounded-xl border border-amber-400/50 bg-amber-500/15 px-3 py-2 text-sm text-amber-100">
                    <p class="font-semibold">Cobrar na entrega: R$ {{ number_format((float) $order->total, 2, ',', '.') }}</p>
                    @if ($paymentLabel)
                        <p class="text-amber-200">{{ $paymentLabel }}</p>
                    @endif
                </div>
            @endif

            @if (filled($order->notes))
                <p class="rounded-xl bg-slate-800/80 px-3 py-2 text-sm text-slate-200">Obs: {{ $order->notes }}</p>
            @endif

            @if ($mapsUrl || $contact)
                <div class="flex flex-wrap gap-3">
                    @if ($mapsUrl)
                        <a class="inline-flex min-h-12 items-center gap-2 rounded-xl border border-slate-500 px-4 font-medium text-brand-100 hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" target="_blank" rel="noopener" href="{{ $mapsUrl }}">
                            Abrir no Maps <span class="sr-only">(abre em nova aba)</span>
                        </a>
                    @endif
                    @if ($contact)
                        <a class="inline-flex min-h-12 items-center gap-2 rounded-xl border border-slate-500 px-4 font-medium text-brand-100 hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" href="tel:{{ $contact['digits'] }}">
                            Ligar · <span aria-hidden="true">••••</span><span class="sr-only">final</span> {{ $contact['last4'] }}@if ($contact['localizer']) · cod. {{ $contact['localizer'] }}@endif
                        </a>
                    @endif
                </div>
            @endif

            @if ($loop->first && $run->status === 'in_progress')
                @if ($order->isClosed())
                    <button type="button" class="min-h-14 w-full rounded-xl bg-red-700 text-lg font-semibold text-white hover:bg-red-600 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-300" wire:click="change({{ $stop->id }}, 'delivered')" wire:loading.attr="disabled" wire:target="change">
                        <span wire:loading.remove wire:target="change">Registrar retorno do cancelado</span>
                        <span wire:loading wire:target="change">Registrando...</span>
                    </button>
                @else
                    @if (! $stop->arrived_at)
                        <button type="button" class="min-h-14 w-full rounded-xl border border-brand-300 text-lg font-semibold text-brand-100 hover:bg-slate-800 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-200" wire:click="change({{ $stop->id }}, 'arrive')" wire:loading.attr="disabled" wire:target="change">
                            <span wire:loading.remove wire:target="change">Cheguei</span>
                            <span wire:loading wire:target="change">Avisando...</span>
                        </button>
                    @endif
                    @if (! $order->isMarketplaceOrder() || $order->channel === \App\Enums\OrderChannel::Food99->value)
                        <div>
                            <label for="code-{{ $stop->id }}" class="block text-sm text-slate-300">
                                {{ $order->channel === \App\Enums\OrderChannel::Food99->value ? 'Código da 99Food' : 'Código do cliente (se ele tiver)' }}
                            </label>
                            <input
                                id="code-{{ $stop->id }}"
                                class="mt-1 min-h-14 w-full rounded-xl border border-slate-500 bg-slate-800 p-3 text-lg tracking-widest text-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300"
                                wire:model="code"
                                inputmode="numeric"
                                autocomplete="off"
                                maxlength="8"
                                @error('code') aria-invalid="true" aria-describedby="code-error-{{ $stop->id }}" @enderror
                            >
                            @error('code')
                                <p id="code-error-{{ $stop->id }}" role="alert" class="mt-1.5 text-sm font-medium text-red-300">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif
                    <button type="button" class="min-h-14 w-full rounded-xl bg-brand-500 text-lg font-semibold text-white hover:bg-brand-400 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-200" wire:click="change({{ $stop->id }}, 'delivered')" wire:confirm="{{ $deliverConfirm }}" wire:loading.attr="disabled" wire:target="change">
                        <span wire:loading.remove wire:target="change">Entreguei</span>
                        <span wire:loading wire:target="change">Confirmando...</span>
                    </button>
                    <details class="group rounded-xl border border-slate-600 p-3" wire:key="problem-{{ $stop->id }}" wire:ignore.self>
                        <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between py-1 font-medium text-slate-200 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300">
                            <span>Problema na entrega</span>
                            <svg aria-hidden="true" class="size-5 shrink-0 text-slate-300 transition-transform group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                        </summary>
                        <label class="mt-2 block text-sm text-slate-300" for="reason-{{ $stop->id }}">O que aconteceu?</label>
                        <textarea id="reason-{{ $stop->id }}" class="mt-1 w-full rounded-xl border border-slate-500 bg-slate-800 p-3 text-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" rows="3" wire:model="reason" placeholder="Ex.: cliente não atende, endereço não existe" @error('reason') aria-invalid="true" aria-describedby="reason-error-{{ $stop->id }}" @enderror></textarea>
                        @error('reason')
                            <p id="reason-error-{{ $stop->id }}" role="alert" class="mt-1.5 text-sm font-medium text-red-300">{{ $message }}</p>
                        @enderror
                        <button type="button" class="mt-3 min-h-14 w-full rounded-xl bg-red-700 font-semibold text-white hover:bg-red-600 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-300" wire:click="change({{ $stop->id }}, 'failed')" wire:confirm="Avisar a loja que esta entrega não foi concluída?" wire:loading.attr="disabled" wire:target="change">
                            <span wire:loading.remove wire:target="change">Avisar a loja</span>
                            <span wire:loading wire:target="change">Enviando...</span>
                        </button>
                    </details>
                @endif
            @endif
        </article>
    @endforeach
</main>

<main class="mx-auto max-w-lg space-y-4 p-5" wire:poll.20s.visible>
    <header class="flex items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">Entregas</h1>
        <span class="text-sm text-slate-300">{{ $d->name }}</span>
    </header>

    @if ($errors->any())
        <p role="alert" class="rounded-xl border border-red-500/40 bg-red-500/15 p-3 text-sm text-red-100">{{ $errors->first() }}</p>
    @endif

    @if (! $run)
        <section class="rounded-2xl bg-slate-900 p-6 text-center">
            <p class="text-lg font-semibold">Aguardando despacho</p>
            <p class="mt-1 text-sm text-slate-400">Quando a loja montar sua rota, ela aparece aqui.</p>
        </section>
    @elseif ($run->status === 'assigned')
        <section class="space-y-3 rounded-2xl bg-slate-900 p-5">
            <p class="text-lg font-semibold">Nova rota: {{ $stops->count() }} {{ $stops->count() === 1 ? 'entrega' : 'entregas' }}</p>
            <button type="button" class="min-h-14 w-full rounded-xl bg-brand-500 text-lg font-semibold hover:bg-brand-400 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-200" wire:click="start">Iniciar rota</button>
        </section>
    @else
        <div wire:key="location-{{ $run->id }}" x-data="{
            timer: null,
            error: false,
            destroy() { clearInterval(this.timer) },
            toggle() {
                if (this.timer) { this.destroy(); this.timer = null; return }
                const send = () => navigator.geolocation.getCurrentPosition(p => {
                    if (! this.timer) return
                    fetch('/entregador/location', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                        body: JSON.stringify({ lat: p.coords.latitude, lng: p.coords.longitude, run: {{ $run->id }} }),
                    }).then(r => this.error = ! r.ok).catch(() => this.error = true)
                }, () => { this.error = true; this.destroy(); this.timer = null })
                this.timer = setInterval(send, 20000); send()
            },
        }">
            <button type="button" class="min-h-12 w-full rounded-xl border border-slate-700 bg-slate-800 text-sm" @click="toggle()" x-text="timer ? 'Parar de compartilhar localização' : 'Compartilhar localização nesta rota'"></button>
            <p x-show="error" x-cloak class="mt-2 text-sm text-red-300">Não foi possível compartilhar a localização.</p>
        </div>
    @endif

    @foreach ($stops as $stop)
        @php($order = $orders[$stop->order_id] ?? null)
        @continue(! $order)
        @php($address = $this->addressOf($order))
        <article class="space-y-4 rounded-2xl bg-slate-900 p-5" wire:key="stop-{{ $stop->id }}">
            <h2 class="text-xl font-semibold">{{ $stop->sequence }}ª · {{ $order->displayNumber() }}</h2>
            <p class="text-slate-200">{{ $address }}</p>
            @if ($order->customer?->name)
                <p class="text-sm text-slate-400">{{ \Illuminate\Support\Str::of($order->customer->name)->before(' ') }}</p>
            @endif
            <div class="flex flex-wrap gap-3">
                <a class="inline-flex min-h-12 items-center gap-2 rounded-xl border border-slate-600 px-4 font-medium text-brand-100 hover:bg-slate-800" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ rawurlencode($address) }}">Abrir no Maps</a>
                @if ($phone = preg_replace('/\D/', '', $order->customer?->phone ?? ''))
                    <a class="inline-flex min-h-12 items-center gap-2 rounded-xl border border-slate-600 px-4 font-medium text-brand-100 hover:bg-slate-800" href="tel:{{ $phone }}">Ligar · •••• {{ substr($phone, -4) }}</a>
                @endif
            </div>

            @if ($loop->first && $run->status === 'in_progress')
                @if (! $stop->arrived_at)
                    <button type="button" class="min-h-14 w-full rounded-xl border border-brand-300 text-lg font-semibold text-brand-100" wire:click="change({{ $stop->id }}, 'arrive')">Cheguei</button>
                @endif
                <label class="block text-sm text-slate-300">
                    Código do cliente (se ele tiver)
                    <input class="mt-1 min-h-14 w-full rounded-xl bg-slate-800 p-3 text-lg tracking-widest" wire:model="code" inputmode="numeric" autocomplete="off" maxlength="8">
                </label>
                <button type="button" class="min-h-14 w-full rounded-xl bg-brand-500 text-lg font-semibold hover:bg-brand-400" wire:click="change({{ $stop->id }}, 'delivered')" wire:loading.attr="disabled">Entreguei</button>
                <details class="rounded-xl border border-slate-700 p-3" wire:key="problem-{{ $stop->id }}" wire:ignore.self>
                    <summary class="cursor-pointer py-2">Problema na entrega</summary>
                    <label class="mt-2 block text-sm text-slate-300" for="reason-{{ $stop->id }}">O que aconteceu?</label>
                    <textarea id="reason-{{ $stop->id }}" class="mt-1 w-full rounded-xl bg-slate-800 p-3" rows="3" wire:model="reason" placeholder="Ex.: cliente não atende, endereço não existe"></textarea>
                    <button type="button" class="mt-3 min-h-14 w-full rounded-xl bg-red-700 font-semibold" wire:click="change({{ $stop->id }}, 'failed')">Avisar a loja</button>
                </details>
            @endif
        </article>
    @endforeach
</main>

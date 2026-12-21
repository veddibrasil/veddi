<main wire:poll.20s class="min-h-screen overflow-y-auto bg-slate-950 p-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))] text-slate-50 tabular-nums" x-data="{
    context: null, muted: true, lock: null, observer: null, ticker: null, isFullscreen: false, seen: new Set(),
    async awake() { try { this.lock = await navigator.wakeLock?.request('screen') } catch {} },
    async toggleFullscreen() {
        try {
            if (document.fullscreenElement) await document.exitFullscreen()
            else await this.$el.requestFullscreen()
        } catch {}
    },
    init() {
        this.awake()
        this.isFullscreen = Boolean(document.fullscreenElement)
        this.$refs.grid.querySelectorAll('article[data-order]').forEach(n => this.seen.add(n.dataset.order))
        this.observer = new MutationObserver(changes => {
            let hasNew = false
            for (const c of changes) {
                for (const n of c.addedNodes) {
                    if (n.matches?.('article[data-order]') && !this.seen.has(n.dataset.order)) {
                        this.seen.add(n.dataset.order)
                        hasNew = true
                    }
                }
            }
            if (hasNew) this.beep()
        })
        this.observer.observe(this.$refs.grid, { childList: true })
        this.ticker = setInterval(() => { if (this.$refs.grid.querySelector('article[data-awaiting=yes]')) this.beep() }, 8000)
    },
    destroy() { this.observer?.disconnect(); clearInterval(this.ticker); this.lock?.release()?.catch?.(() => {}); this.context?.close()?.catch?.(() => {}) },
    beep() {
        if (this.muted) return
        try {
            this.context ??= new AudioContext()
            if (this.context.state === 'suspended') this.context.resume().catch(() => {})
            const tone = this.context.createOscillator()
            tone.frequency.value = {{ $userStation === 'bar' ? 880 : 523 }}
            tone.connect(this.context.destination)
            tone.start()
            tone.stop(this.context.currentTime + .18)
        } catch {}
    }
}" @visibilitychange.document="if (!document.hidden) awake()" @fullscreenchange.document="isFullscreen = Boolean(document.fullscreenElement)">
<div wire:offline role="alert" class="mb-4 rounded-xl border border-amber-400/50 bg-amber-500/20 px-4 py-3 text-lg font-medium text-amber-100">Sem conexão — a fila atualiza sozinha quando a internet voltar.</div>
@if($errors->any() || session('error'))
<div role="alert" x-init="$el.scrollIntoView({ block: 'nearest' })" class="mb-4 rounded-xl border-2 border-red-400 bg-red-950/90 px-4 py-3 text-lg font-semibold text-red-100">
    {{ session('error') ?: $errors->first() }}
</div>
@endif
@if(session('status'))
<div role="status" aria-live="polite" class="mb-4 rounded-xl border border-emerald-400/60 bg-emerald-950/80 px-4 py-3 text-lg font-medium text-emerald-100">
    {{ session('status') }}
</div>
@endif
<span class="sr-only" aria-live="polite">{{ ucfirst($userStation) }} com {{ $orders->count() }} {{ $orders->count() === 1 ? 'pedido' : 'pedidos' }} na fila.</span>
<header class="flex flex-wrap items-center gap-4 pb-5">
<h1 class="mr-auto text-3xl font-bold">{{ ucfirst($userStation) }} · {{ $orders->count() }} {{ $orders->count() === 1 ? 'pedido' : 'pedidos' }}</h1>
<button type="button" :aria-pressed="(!muted).toString()" class="min-h-14 rounded-xl border border-slate-500 bg-slate-800 px-6 hover:bg-slate-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" @click="muted = !muted; beep()" x-text="muted ? 'Ativar e testar som' : 'Silenciar'">Ativar e testar som</button>
<button type="button" :aria-pressed="isFullscreen.toString()" class="min-h-14 rounded-xl border border-slate-500 bg-slate-800 px-6 hover:bg-slate-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" @click="toggleFullscreen()" x-text="isFullscreen ? 'Sair da tela cheia' : 'Tela cheia'">Tela cheia</button>
<a href="{{ route('admin.orders.index') }}" class="inline-flex min-h-14 items-center rounded-xl border border-slate-500 bg-slate-800 px-6 hover:bg-slate-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300">Sair do modo TV</a>
</header>
<div x-ref="grid" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
@forelse($orders as $order)
@php
    $progress = \App\Services\Order\PrepTimeEstimator::progress($order);
    $borderTone = ($order->awaitingAcceptance() || ($progress['tone'] ?? null) === 'danger')
        ? 'border-red-500'
        : (($progress['tone'] ?? null) === 'warn' ? 'border-amber-400' : 'border-slate-700');
    $marketplace = $order->marketplaceDetails();
    $canStart = $order->status !== 'preparing'
        && (! $marketplace || ($order->ifoodDetails()?->canStartPreparation() ?? false));
@endphp
<article data-order="{{ $order->id }}" data-awaiting="{{ $order->awaitingAcceptance() ? 'yes' : 'no' }}" wire:key="kds-{{ $order->id }}" class="flex flex-col rounded-2xl border-2 {{ $borderTone }} bg-slate-900 p-5 text-2xl">
<h2 class="mb-1 text-3xl font-bold">{{ $order->displayNumber() }} · {{ $order->created_at->format('H:i') }}</h2>
<p class="text-lg text-slate-300">{{ $order->branch?->name }} · {{ $order->origin_label }}@if(filled($order->table_label)) · {{ $order->table_label }}@endif</p>
<div class="mt-2 flex flex-wrap gap-2">
@if($order->awaitingAcceptance())<p class="inline-block rounded-lg bg-red-600 px-3 py-1 text-lg font-bold text-white">Aguardando aceite</p>@endif
@if($order->scheduled_at)<p class="inline-block rounded-lg bg-amber-500/20 border border-amber-400/50 px-3 py-1 text-lg font-semibold text-amber-200">Agendado {{ $order->scheduled_at->isToday() ? $order->scheduled_at->format('H:i') : $order->scheduled_at->format('d/m H:i') }}</p>@endif
</div>
@include('livewire.admin.orders.partials.progress', ['progress' => $progress, 'onDark' => true])
<div class="mt-3 flex-1">
@foreach($order->items as $item)
@if($item->matchesStation($userStation))
<button type="button" wire:key="dish-{{ $item->id }}-{{ $item->quantity }}" data-mark-key="veddi:kds:{{ auth()->id() }}:{{ $order->company_id }}:{{ $order->branch_id }}:{{ $userStation }}:{{ $item->id }}"
    data-quantity="{{ $item->quantity }}"
    x-data="{
        done: false,
        init() {
            const { markKey, quantity } = this.$el.dataset
            try {
                this.done = sessionStorage.getItem(markKey) === quantity
                if (!this.done) sessionStorage.removeItem(markKey)
            } catch {}
        },
        mark() {
            this.done = !this.done
            const { markKey, quantity } = this.$el.dataset
            try {
                if (this.done) sessionStorage.setItem(markKey, quantity)
                else sessionStorage.removeItem(markKey)
            } catch {}
        }
    }" @click="mark()" :aria-pressed="done.toString()" :class="done && 'line-through text-slate-400'" class="block min-h-14 w-full border-b border-slate-700 py-3 text-left focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300">
<span class="font-semibold">{{ $item->quantity }}× {{ $item->product_name }}</span>
<small x-cloak x-show="done" class="block text-sm">Marcado nesta aba</small>
@foreach($item->options ?? [] as $option)
    @if(is_array($option) && isset($option['selections']))
        @foreach($option['selections'] as $sel)
            <small class="block text-lg text-slate-300">{{ $sel['qty'] ?? 1 }}× {{ $sel['name'] ?? '' }}</small>
        @endforeach
    @else
        @php
            $optText = is_array($option) ? ($option['name'] ?? $option['option_name'] ?? '') : $option;
        @endphp
        @if(filled($optText))
            <small class="block text-lg text-slate-300">{{ $optText }}</small>
        @endif
    @endif
@endforeach
@if(filled($item->notes))<small class="block text-lg font-medium text-amber-300">Obs: {{ $item->notes }}</small>@endif
</button>
@endif
@endforeach
@if(filled($order->notes))<p class="mt-3 rounded-xl bg-amber-500/15 px-3 py-2 text-lg text-amber-200">{{ $order->notes }}</p>@endif
</div>
@if($canUpdate)
<div class="mt-4 pt-2">
    @if($order->awaitingAcceptance())
        <button type="button" wire:click="updateOrderStatus({{ $order->id }}, 'preparing')" wire:loading.attr="disabled" wire:target="updateOrderStatus({{ $order->id }}, 'preparing')" class="min-h-14 w-full rounded-xl bg-brand-500 px-4 text-xl font-bold text-white hover:bg-brand-400 disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-200">
            <span wire:loading.remove wire:target="updateOrderStatus({{ $order->id }}, 'preparing')">Aceitar e preparar</span>
            <span wire:loading wire:target="updateOrderStatus({{ $order->id }}, 'preparing')">Aceitando...</span>
        </button>
    @elseif($canStart)
        <button type="button" wire:click="updateOrderStatus({{ $order->id }}, 'preparing')" wire:loading.attr="disabled" wire:target="updateOrderStatus({{ $order->id }}, 'preparing')" class="min-h-14 w-full rounded-xl bg-brand-500 px-4 text-xl font-bold text-white hover:bg-brand-400 disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-200">
            <span wire:loading.remove wire:target="updateOrderStatus({{ $order->id }}, 'preparing')">Iniciar preparo</span>
            <span wire:loading wire:target="updateOrderStatus({{ $order->id }}, 'preparing')">Iniciando...</span>
        </button>
    @else
        <button type="button" wire:click="updateOrderStatus({{ $order->id }}, 'ready')" wire:loading.attr="disabled" wire:target="updateOrderStatus({{ $order->id }}, 'ready')" class="min-h-14 w-full rounded-xl bg-emerald-700 px-4 text-xl font-bold text-white hover:bg-emerald-600 disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-200">
            <span wire:loading.remove wire:target="updateOrderStatus({{ $order->id }}, 'ready')">Marcar pronto</span>
            <span wire:loading wire:target="updateOrderStatus({{ $order->id }}, 'ready')">Salvando...</span>
        </button>
    @endif
</div>
@endif
</article>
@empty<p class="text-2xl text-slate-300">Fila em dia. Pedidos novos aparecem aqui sozinhos.</p>@endforelse
</div></main>
<main wire:poll.20s class="p-5 tabular-nums" x-data="{
    context:null, muted:true, lock:null, observer:null,
    async awake(){try{this.lock=await navigator.wakeLock?.request('screen')}catch{}},
    init(){
        this.awake()
        this.observer=new MutationObserver(changes=>{
            if(changes.some(c=>Array.from(c.addedNodes).some(n=>n.matches?.('article[data-order]')))) this.beep()
        })
        this.observer.observe(this.$refs.grid,{childList:true})
    },
    destroy(){this.observer?.disconnect();this.lock?.release();this.context?.close()},
    beep(){
        if(this.muted)return
        this.context??=new AudioContext()
        const tone=this.context.createOscillator()
        tone.frequency.value={{ $userStation === 'bar' ? 880 : 523 }}
        tone.connect(this.context.destination)
        tone.start()
        tone.stop(this.context.currentTime+.18)
    }
}" @visibilitychange.document="if(!document.hidden) awake()">
<header class="flex flex-wrap items-center gap-4 pb-5">
<h1 class="mr-auto text-3xl font-bold">{{ ucfirst($userStation) }} · {{ $orders->count() }} pedidos</h1>
<button class="min-h-14 rounded-xl bg-slate-800 px-6" @click="muted=!muted;beep()" x-text="muted?'Ativar e testar som':'Silenciar'"></button>
<button class="min-h-14 rounded-xl bg-slate-800 px-6" @click="document.fullscreenElement?document.exitFullscreen():$el.closest('main').requestFullscreen()">Tela cheia</button>
<a href="{{ route('admin.orders.index') }}" class="inline-flex min-h-14 items-center rounded-xl bg-slate-800 px-6 hover:bg-slate-700">Sair do modo TV</a>
</header>
<div x-ref="grid" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 min-[1900px]:grid-cols-5">
@forelse($orders as $order)
<article data-order wire:key="kds-{{ $order->id }}" class="rounded-2xl bg-slate-900 p-5 text-2xl">
<h2 class="mb-1 text-3xl font-bold">{{ $order->displayNumber() }} · {{ $order->created_at->format('H:i') }}</h2>
<p class="text-lg text-slate-300">{{ $order->branch?->name }} · {{ $order->order_type === 'delivery' ? 'Entrega' : ($order->order_type === 'pickup' ? 'Retirada' : 'Balcão/mesa') }}</p>
@if($order->awaitingAcceptance())<p class="mt-2 inline-block rounded-lg bg-red-600 px-3 py-1 text-lg font-bold">Aguardando aceite</p>@endif
@include('livewire.admin.orders.partials.progress',['progress'=>\App\Services\Order\PrepTimeEstimator::progress($order),'onDark'=>true])
@foreach($order->items as $item)
@if($item->matchesStation($userStation))
<button wire:key="dish-{{ $item->id }}-{{ $item->quantity }}" x-data="{done:false}" @click="done=!done" :aria-pressed="done" :class="done && 'line-through opacity-50'" class="block min-h-14 w-full border-b border-slate-700 py-3 text-left">
{{ $item->quantity }}× {{ $item->product_name }}
@foreach($item->options ?? [] as $option)
<small class="block">{{ is_array($option) ? ($option['name'] ?? $option['option_name'] ?? '') : $option }}</small>
@endforeach
<small class="block text-amber-300">{{ $item->notes }}</small></button>
@endif
@endforeach
<p class="text-amber-300">{{ $order->notes }}</p>
</article>
@empty<p class="text-2xl text-slate-300">Fila em dia. Pedidos novos aparecem aqui sozinhos.</p>@endforelse
</div></main>
{{-- M-Chat-1: "Complete seu pedido" (sugestões do servidor, um toque para adicionar). --}}
@php $upsell = $this->upsellSuggestions; @endphp
@if ($upsell->isNotEmpty())
    <section class="mb-2" aria-labelledby="cart-upsell-title">
        <p id="cart-upsell-title" class="text-xs font-semibold text-gray-600 uppercase tracking-wide mb-1.5 px-1">Complete seu pedido</p>
        <div class="flex gap-2 overflow-x-auto mc-scrollbar pb-1">
            @foreach ($upsell as $suggestion)
                <div wire:key="upsell-{{ $suggestion->id }}" class="flex items-center gap-2 shrink-0 w-56 bg-white rounded-xl p-2 border border-gray-100 shadow-sm">
                    <div class="w-11 h-11 rounded-lg overflow-hidden shrink-0 flex items-center justify-center bg-gray-100 text-xl">
                        @if ($suggestion->image_url)
                            <img src="{{ $suggestion->image_url }}" alt="" width="44" height="44" loading="lazy" decoding="async" class="w-full h-full object-cover">
                        @else
                            <span aria-hidden="true">🍽️</span>
                        @endif
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-semibold text-gray-800 truncate">{{ $suggestion->name }}</p>
                        <p class="text-xs text-gray-500">R$ {{ number_format((float) $suggestion->effective_price, 2, ',', '.') }}</p>
                    </div>
                    <button type="button" wire:click="addUpsellProduct({{ $suggestion->id }})" wire:loading.attr="disabled" wire:target="addUpsellProduct({{ $suggestion->id }})"
                        aria-label="Adicionar {{ $suggestion->name }} ao pedido"
                        class="w-11 h-11 shrink-0 rounded-full mc-bg-primary-light font-bold text-lg mc-text-primary flex items-center justify-center focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--mc-primary)] disabled:opacity-50">
                        <span wire:loading.remove wire:target="addUpsellProduct({{ $suggestion->id }})">+</span>
                        <span wire:loading wire:target="addUpsellProduct({{ $suggestion->id }})" class="text-xs">…</span>
                    </button>
                </div>
            @endforeach
        </div>
    </section>
@endif

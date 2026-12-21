@php
    $isStandalone = $standalone ?? false;
    $starLabels = [1 => 'Péssimo', 2 => 'Ruim', 3 => 'Regular', 4 => 'Bom', 5 => 'Excelente'];
@endphp
<{{ $isStandalone ? 'main' : 'div' }} @class(['min-h-screen px-4 py-6 pb-[calc(1.5rem+env(safe-area-inset-bottom))]' => $isStandalone])>
<section @class([
    'space-y-5 rounded-2xl border border-slate-200 bg-white p-5 text-slate-900 shadow-sm',
    'mx-auto my-4 max-w-lg' => $isStandalone,
    'mc-track-card w-full' => ! $isStandalone,
]) aria-labelledby="review-title" data-test="order-review">
    @if ($unavailable ?? false)
        <h1 id="review-title" class="text-xl font-bold">Este link de avaliação não está disponível</h1>
        <p class="text-sm text-slate-700">Ele pode ter vencido (vale por 7 dias depois da entrega) ou o pedido já foi avaliado. Se quiser falar com a loja, use o canal em que fez o pedido.</p>
    @elseif ($review)
        <{{ $isStandalone ? 'h1' : 'h2' }} id="review-title" class="text-xl font-bold">Obrigado pela avaliação!</{{ $isStandalone ? 'h1' : 'h2' }}>
        <p class="text-sm text-slate-700">Sua opinião vai direto para a equipe da loja.</p>
        @if ($review->rating === 5 && $order->branch->google_review_url)
            <button type="button" class="min-h-12 w-full rounded-xl border border-slate-500 px-4 font-semibold text-slate-900 hover:bg-slate-50 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900" wire:click="google" wire:loading.attr="disabled" wire:target="google">
                <span wire:loading.remove wire:target="google">Avaliar também no Google</span>
                <span wire:loading wire:target="google">Abrindo Google...</span>
            </button>
        @endif
    @else
        <div x-data="{
            selected: 0,
            hovered: 0,
            labels: @js($starLabels),
            pick(n) { this.selected = n },
            move(delta) {
                let next
                if (! this.selected) {
                    next = delta > 0 ? 2 : 5
                } else {
                    next = this.selected + delta
                    if (next > 5) next = 1
                    if (next < 1) next = 5
                }
                this.selected = next
                this.$refs['star' + next]?.focus()
            },
            submit() {
                if (! this.selected) return
                $wire.rate(this.selected)
            }
        }" class="space-y-5">
            <div>
                @if ($isStandalone && $order->company?->name)
                    <p class="text-sm font-medium text-slate-600">{{ $order->company->name }}@if ($order->branch?->name) · {{ $order->branch->name }}@endif</p>
                @endif
                <{{ $isStandalone ? 'h1' : 'h2' }} id="review-title" class="text-xl font-bold">Como foi seu pedido {{ $order->displayNumber() }}?</{{ $isStandalone ? 'h1' : 'h2' }}>
            </div>

            <div class="space-y-2">
                <p id="rating-label" class="text-sm font-medium text-slate-800">Sua nota geral</p>
                <div role="radiogroup" aria-labelledby="rating-label" class="flex justify-between gap-1" @mouseleave="hovered = 0">
                    @foreach (range(1, 5) as $star)
                        <button type="button"
                            x-ref="star{{ $star }}"
                            role="radio"
                            :aria-checked="(selected === {{ $star }}).toString()"
                            :tabindex="(selected === {{ $star }} || (!selected && {{ $star }} === 1)) ? 0 : -1"
                            aria-label="{{ $star }} {{ $star === 1 ? 'estrela' : 'estrelas' }} — {{ $starLabels[$star] }}"
                            @click="pick({{ $star }})"
                            @mouseenter="hovered = {{ $star }}"
                            @keydown.right.prevent="move(1)"
                            @keydown.up.prevent="move(1)"
                            @keydown.left.prevent="move(-1)"
                            @keydown.down.prevent="move(-1)"
                            class="flex min-h-14 flex-1 items-center justify-center rounded-xl transition-transform hover:scale-105 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900">
                            <svg class="size-9" viewBox="0 0 24 24" aria-hidden="true"
                                :class="(hovered || selected) >= {{ $star }} ? 'fill-amber-600 text-amber-600' : 'fill-transparent text-slate-500'"
                                stroke="currentColor" stroke-width="1.8">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z" />
                            </svg>
                        </button>
                    @endforeach
                </div>
                <p class="min-h-5 text-center text-sm font-medium text-slate-700" aria-live="polite" x-text="selected ? (selected + ' de 5 · ' + labels[selected]) : 'Toque em uma estrela para escolher sua nota'"></p>
            </div>

            <fieldset>
                <legend class="mb-2 text-sm font-medium text-slate-800">O que se destacou? (opcional)</legend>
                <div class="flex flex-wrap gap-2">
                    @foreach ($this::TAGS as $tag)
                        <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border border-slate-500 px-3.5 text-sm text-slate-800 has-[:checked]:border-slate-900 has-[:checked]:bg-slate-900 has-[:checked]:text-white has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-slate-900">
                            <input type="checkbox" class="sr-only" wire:model="tags" value="{{ $tag }}"> {{ $tag }}
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <div>
                <label class="block text-sm font-medium text-slate-800" for="review-comment">Comentário (opcional)</label>
                <textarea id="review-comment" class="mt-1.5 w-full rounded-xl border border-slate-500 p-3 text-slate-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900" rows="3" maxlength="1500" wire:model="comment" placeholder="Conte como foi sua experiência"></textarea>
            </div>

            @php
                $products = $order->items->whereNotNull('product_id')->unique('product_id');
            @endphp
            @if ($products->isNotEmpty() || $order->isDeliveryOrder())
                <details class="group rounded-xl border border-slate-300 p-3" wire:ignore.self>
                    <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2 text-sm font-medium text-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900">
                        <span>Dar nota por item e pela entrega (opcional)</span>
                        <svg aria-hidden="true" class="size-5 shrink-0 text-slate-600 transition-transform group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                    </summary>
                    <div class="mt-3 space-y-2.5">
                        @foreach ($products as $item)
                            <label class="flex items-center justify-between gap-3 text-sm">
                                <span>{{ $item->product_name }}</span>
                                <select class="min-h-11 rounded-lg border border-slate-500 bg-white px-3 py-2 text-slate-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900" wire:model="ratings.{{ $item->product_id }}">
                                    <option value="">Sem nota</option>
                                    @foreach (range(5, 1) as $n)<option value="{{ $n }}">{{ $n }} {{ $n === 1 ? 'estrela' : 'estrelas' }} — {{ $starLabels[$n] }}</option>@endforeach
                                </select>
                            </label>
                        @endforeach
                        @if ($order->isDeliveryOrder())
                            <label class="flex items-center justify-between gap-3 text-sm">
                                <span>Entrega</span>
                                <select class="min-h-11 rounded-lg border border-slate-500 bg-white px-3 py-2 text-slate-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900" wire:model="deliveryRating">
                                    <option value="">Sem nota</option>
                                    @foreach (range(5, 1) as $n)<option value="{{ $n }}">{{ $n }} {{ $n === 1 ? 'estrela' : 'estrelas' }} — {{ $starLabels[$n] }}</option>@endforeach
                                </select>
                            </label>
                        @endif
                    </div>
                </details>
            @endif

            @if ($errors->any())
                <p role="alert" class="text-sm font-medium text-red-700">{{ $errors->first() }}</p>
            @endif

            <button type="button"
                @click="submit()"
                :disabled="! selected"
                wire:loading.attr="disabled"
                wire:target="rate"
                class="min-h-12 w-full rounded-xl bg-brand-600 px-4 text-base font-semibold text-white hover:bg-brand-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 disabled:cursor-not-allowed disabled:opacity-50">
                <span wire:loading.remove wire:target="rate">Enviar avaliação</span>
                <span wire:loading wire:target="rate">Enviando...</span>
            </button>
        </div>
    @endif
</section>
</{{ $isStandalone ? 'main' : 'div' }}>

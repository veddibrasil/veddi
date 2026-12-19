<section class="mx-auto my-4 max-w-lg space-y-4 rounded-2xl bg-white p-5 text-slate-900 shadow-sm" aria-labelledby="review-title" data-test="order-review">
    @if ($review)
        <h2 id="review-title" class="text-xl font-bold">Obrigado pela avaliação!</h2>
        <p class="text-sm text-slate-600">Sua opinião vai direto para a equipe da loja.</p>
        @if ($review->rating === 5 && $order->branch->google_review_url)
            <button type="button" class="min-h-12 w-full rounded-xl border border-slate-300 font-semibold text-slate-800 hover:bg-slate-50" wire:click="google">Avaliar também no Google</button>
        @endif
    @else
        <h2 id="review-title" class="text-xl font-bold">Como foi seu pedido {{ $order->displayNumber() }}?</h2>

        <fieldset>
            <legend class="sr-only">O que se destacou</legend>
            <div class="flex flex-wrap gap-2">
                @foreach ($this::TAGS as $tag)
                    <label class="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-full border border-slate-300 px-3 text-sm has-[:checked]:border-slate-900 has-[:checked]:bg-slate-900 has-[:checked]:text-white">
                        <input type="checkbox" class="sr-only" wire:model="tags" value="{{ $tag }}"> {{ $tag }}
                    </label>
                @endforeach
            </div>
        </fieldset>

        <label class="block text-sm font-medium" for="review-comment">Comentário (opcional)</label>
        <textarea id="review-comment" class="w-full rounded-xl border border-slate-300 p-3" rows="3" maxlength="1500" wire:model="comment"></textarea>

        @php($products = $order->items->whereNotNull('product_id')->unique('product_id'))
        @if ($products->isNotEmpty() || $order->isDeliveryOrder())
            <details class="rounded-xl border border-slate-200 p-3" wire:ignore.self>
                <summary class="cursor-pointer text-sm font-medium">Dar nota por item e pela entrega (opcional)</summary>
                <div class="mt-3 space-y-2">
                    @foreach ($products as $item)
                        <label class="flex items-center justify-between gap-3 text-sm">
                            <span>{{ $item->product_name }}</span>
                            <select class="rounded-lg border border-slate-300 p-2" wire:model="ratings.{{ $item->product_id }}">
                                <option value="">—</option>
                                @foreach (range(5, 1) as $n)<option value="{{ $n }}">{{ $n }} ★</option>@endforeach
                            </select>
                        </label>
                    @endforeach
                    @if ($order->isDeliveryOrder())
                        <label class="flex items-center justify-between gap-3 text-sm">
                            <span>Entrega</span>
                            <select class="rounded-lg border border-slate-300 p-2" wire:model="deliveryRating">
                                <option value="">—</option>
                                @foreach (range(5, 1) as $n)<option value="{{ $n }}">{{ $n }} ★</option>@endforeach
                            </select>
                        </label>
                    @endif
                </div>
            </details>
        @endif

        <p class="text-sm font-medium">Toque na nota para enviar</p>
        <div class="flex justify-between" x-data="{ score: 0 }" @mouseleave="score = 0">
            @foreach (range(1, 5) as $star)
                <button type="button" aria-label="Enviar nota {{ $star }} de 5" wire:click="rate({{ $star }})" wire:loading.attr="disabled" @mouseenter="score = {{ $star }}" @focus="score = {{ $star }}" :class="score && score < {{ $star }} ? 'text-slate-300' : 'text-yellow-500'" class="min-h-14 flex-1 text-4xl">★</button>
            @endforeach
        </div>

        @if ($errors->any())
            <p role="alert" class="text-sm text-red-600">{{ $errors->first() }}</p>
        @endif
    @endif
</section>

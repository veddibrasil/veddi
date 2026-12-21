@php
    $brl = fn ($value) => 'R$ '.number_format((float) $value, 2, ',', '.');
@endphp

<div class="mx-auto flex min-h-screen w-full max-w-xl flex-col pb-28">
    {{-- Cabeçalho --}}
    <header class="sticky top-0 z-20 border-b border-neutral-200 bg-white/95 px-4 py-3 backdrop-blur">
        <div class="flex items-center justify-between gap-3">
            <div class="min-w-0">
                <p class="truncate text-xs font-semibold uppercase tracking-wide text-neutral-600">{{ $companyName }}</p>
                <h1 class="text-lg font-bold">Mesa {{ $tableNumber }}</h1>
            </div>
            @unless ($closed)
                <button type="button" wire:click="showBill"
                    class="min-h-11 rounded-full border border-neutral-300 px-4 py-2 text-sm font-semibold text-neutral-700 hover:bg-neutral-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--mc-red)]">
                    Ver conta
                </button>
            @endunless
        </div>

        @if ($view === 'menu' && ! $closed && count($this->categories) > 1)
            <nav class="-mx-4 mt-3 flex gap-2 overflow-x-auto px-4 pb-1" aria-label="Categorias">
                @foreach ($this->categories as $category)
                    <a href="#cat-{{ $category['id'] }}"
                        class="inline-flex min-h-10 shrink-0 items-center rounded-full bg-neutral-100 px-3.5 py-1.5 text-sm font-medium text-neutral-700 hover:bg-neutral-200 focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]">
                        {{ $category['name'] }}
                    </a>
                @endforeach
            </nav>
        @endif
    </header>

    <main class="flex-1">
    <div aria-live="polite" class="px-4">
        @if ($error)
            <p class="mt-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $error }}</p>
        @endif
        @if ($notice)
            <p class="mt-3 rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">{{ $notice }}</p>
        @endif
        @if ($view === 'menu' && $this->lastRequest && in_array($this->lastRequest->status, ['pending', 'processing'], true))
            <div class="mt-3 flex items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                <span>Seu último pedido aguarda o garçom.</span>
                <button type="button" wire:click="$set('view', 'sent')" class="inline-flex min-h-10 shrink-0 items-center font-semibold underline focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]">Ver status</button>
            </div>
        @endif
    </div>

    @if ($closed)
        <section class="px-4 py-16 text-center">
            <h2 class="text-lg font-semibold">Pedido pelo QR indisponível</h2>
            <p class="mt-2 text-sm text-neutral-600">Este QR Code não está mais ativo. Chame o garçom para fazer o seu pedido.</p>
        </section>
    @elseif ($view === 'product' && $this->sheet)
        @php($sheet = $this->sheet)
        <section class="px-4 py-4">
            <button type="button" wire:click="closeProduct" class="inline-flex min-h-11 items-center text-sm font-semibold text-neutral-700 hover:underline focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]">← Voltar ao cardápio</button>

            @if ($sheet['image_url'])
                <img src="{{ $sheet['image_url'] }}" alt="" class="mt-3 aspect-video w-full rounded-xl object-cover">
            @endif
            <h2 class="mt-3 text-xl font-bold">{{ $sheet['name'] }}</h2>
            @if ($sheet['description'])
                <p class="mt-1 text-sm text-neutral-600">{{ $sheet['description'] }}</p>
            @endif
            <p class="mt-2 font-semibold">
                @if (! empty($sheet['is_variant']) && ($sheet['price'] ?? 0) <= 0)
                    A partir de {{ $brl($sheet['min_price'] ?? 0) }}
                @else
                    {{ $brl($sheet['price']) }}
                @endif
            </p>

            @foreach ($sheet['groups'] as $group)
                <fieldset class="mt-5">
                    <legend class="flex w-full items-baseline justify-between text-sm font-semibold">
                        <span>{{ $group['name'] }}</span>
                        <span class="text-xs font-normal text-neutral-600">
                            @if (! empty($group['fixed']))
                                incluso
                            @elseif ($group['min'] > 0 && empty($group['allow_skip']))
                                obrigatório ·
                            @elseif (! empty($group['allow_skip']))
                                opcional ·
                            @endif
                            @if (empty($group['fixed']) && $group['max'] > 0)
                                até {{ $group['max'] }}
                            @endif
                        </span>
                    </legend>
                    <ul class="mt-2 divide-y divide-neutral-200 rounded-xl border border-neutral-200 bg-white">
                        @foreach ($group['options'] as $option)
                            @php($qty = (int) ($selections[$group['id']][$option['id']] ?? 0))
                            <li class="flex items-center justify-between gap-3 px-3 py-2.5" wire:key="opt-{{ $group['id'] }}-{{ $option['id'] }}">
                                <div class="min-w-0">
                                    <p class="text-sm">{{ $option['name'] }}</p>
                                    @if ($option['price'] > 0)
                                        <p class="text-xs text-neutral-600">+ {{ $brl($option['price']) }}</p>
                                    @endif
                                </div>
                                <div class="flex items-center gap-2">
                                    @if (! empty($group['fixed']))
                                        <span class="rounded-full bg-neutral-100 px-2.5 py-1 text-xs font-semibold text-neutral-700">{{ $qty > 0 ? $qty.'× incluso' : 'Incluso' }}</span>
                                    @else
                                        @if ($qty > 0)
                                            <button type="button" wire:click="changeOption({{ $group['id'] }}, {{ $option['id'] }}, -1)"
                                                class="h-11 w-11 rounded-full border border-neutral-300 text-lg leading-none focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]" aria-label="Tirar {{ $option['name'] }}">−</button>
                                            <span class="w-5 text-center text-sm font-semibold">{{ $qty }}</span>
                                        @endif
                                        <button type="button" wire:click="changeOption({{ $group['id'] }}, {{ $option['id'] }}, 1)"
                                            class="h-11 w-11 rounded-full bg-neutral-900 text-lg leading-none text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--mc-red)]" aria-label="Adicionar {{ $option['name'] }}">+</button>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </fieldset>
            @endforeach

            <label class="mt-5 block text-sm font-semibold" for="sheet-notes">Observação (opcional)</label>
            <textarea id="sheet-notes" wire:model="sheetNotes" maxlength="140" rows="2"
                class="mt-1 w-full rounded-xl border border-neutral-300 bg-white px-3 py-2 text-sm focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]"
                placeholder="Ex.: sem cebola"></textarea>

            <div class="fixed inset-x-0 bottom-0 z-30 border-t border-neutral-200 bg-white px-4 py-3">
                <div class="mx-auto flex max-w-xl items-center gap-3">
                    <div class="flex items-center gap-2">
                        <button type="button" wire:click="$set('sheetQty', {{ max(1, $sheetQty - 1) }})"
                            class="h-11 w-11 rounded-full border border-neutral-300 text-xl focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]" aria-label="Diminuir quantidade">−</button>
                        <span class="w-6 text-center font-semibold">{{ $sheetQty }}</span>
                        <button type="button" wire:click="$set('sheetQty', {{ min((int) config('catalog.table_qr.max_qty', 20), $sheetQty + 1) }})"
                            class="h-11 w-11 rounded-full border border-neutral-300 text-xl focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]" aria-label="Aumentar quantidade">+</button>
                    </div>
                    <button type="button" wire:click="addToCart" wire:loading.attr="disabled" wire:target="addToCart"
                        class="min-h-11 flex-1 rounded-full bg-[var(--mc-red)] px-4 py-3 font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--mc-red)] disabled:opacity-60">
                        <span wire:loading.remove wire:target="addToCart">Adicionar @if ($this->sheetTotal > 0)· {{ $brl($this->sheetTotal) }}@endif</span>
                        <span wire:loading wire:target="addToCart">Adicionando…</span>
                    </button>
                </div>
            </div>
        </section>
    @elseif ($view === 'cart')
        <section class="px-4 py-4">
            <button type="button" wire:click="backToMenu" class="inline-flex min-h-11 items-center text-sm font-semibold text-neutral-700 hover:underline focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]">← Continuar escolhendo</button>
            <h2 class="mt-3 text-xl font-bold">Seu pedido</h2>

            <ul class="mt-3 divide-y divide-neutral-200 rounded-xl border border-neutral-200 bg-white">
                @foreach ($cart as $index => $line)
                    <li class="px-3 py-3" wire:key="line-{{ $index }}-{{ $line['product_id'] }}">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-semibold">{{ $line['name'] }}</p>
                                @if ($line['summary'])
                                    <p class="text-xs text-neutral-600">{{ $line['summary'] }}</p>
                                @endif
                                @if ($line['notes'])
                                    <p class="text-xs italic text-neutral-600">{{ $line['notes'] }}</p>
                                @endif
                            </div>
                            <p class="shrink-0 font-semibold">{{ $brl($line['subtotal']) }}</p>
                        </div>
                        <div class="mt-2 flex items-center gap-2">
                            <button type="button" wire:click="changeQty({{ $index }}, -1)" class="h-11 w-11 rounded-full border border-neutral-300 focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]" aria-label="Diminuir {{ $line['name'] }}">−</button>
                            <span class="w-6 text-center text-sm font-semibold">{{ $line['qty'] }}</span>
                            <button type="button" wire:click="changeQty({{ $index }}, 1)" class="h-11 w-11 rounded-full border border-neutral-300 focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]" aria-label="Aumentar {{ $line['name'] }}">+</button>
                            <button type="button" wire:click="removeLine({{ $index }})" class="ml-auto inline-flex min-h-11 items-center px-2 text-sm text-red-700 hover:underline focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]">Remover</button>
                        </div>
                    </li>
                @endforeach
            </ul>

            <label class="mt-5 block text-sm font-semibold" for="customer-name">Seu nome (opcional)</label>
            <input id="customer-name" type="text" wire:model="customerName" maxlength="40" autocomplete="given-name"
                class="mt-1 w-full rounded-xl border border-neutral-300 bg-white px-3 py-2 text-sm focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]" placeholder="Para o garçom saber de quem é">
            @error('customerName')
                <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p>
            @enderror

            <p class="mt-4 text-xs text-neutral-600">O valor vai para a conta da mesa e é pago no fechamento, com o garçom ou no caixa.</p>

            <div class="fixed inset-x-0 bottom-0 z-30 border-t border-neutral-200 bg-white px-4 py-3">
                <div class="mx-auto flex max-w-xl items-center gap-3">
                    <div>
                        <p class="text-xs text-neutral-600">Total</p>
                        <p class="text-lg font-bold">{{ $brl($cartTotal) }}</p>
                    </div>
                    <button type="button" wire:click="submit" wire:loading.attr="disabled" wire:target="submit"
                        class="min-h-11 flex-1 rounded-full bg-[var(--mc-red)] px-4 py-3 font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--mc-red)] disabled:opacity-60">
                        <span wire:loading.remove wire:target="submit">Enviar pedido</span>
                        <span wire:loading wire:target="submit">Enviando…</span>
                    </button>
                </div>
            </div>
        </section>
    @elseif ($view === 'sent')
        @php($request = $this->lastRequest)
        <section class="px-4 py-10 text-center"
            @if ($request && in_array($request->status, ['pending', 'processing'], true)) wire:poll.5s @endif>
            @if (! $request || $request->status === 'approved')
                <h2 class="text-xl font-bold">Pedido enviado!</h2>
                <p class="mt-2 text-sm text-neutral-600">Já está na cozinha. É só aguardar na mesa.</p>
            @elseif (in_array($request->status, ['pending', 'processing'], true))
                <h2 class="text-xl font-bold">Aguardando o garçom</h2>
                <p class="mt-2 text-sm text-neutral-600">O garçom confirma o seu pedido e ele segue para a cozinha.</p>
            @elseif ($request->status === 'rejected')
                <h2 class="text-xl font-bold">Pedido não confirmado</h2>
                <p class="mt-2 text-sm text-neutral-600">O garçom não confirmou este pedido. Chame-o na mesa, se precisar.</p>
            @else
                <h2 class="text-xl font-bold">Não deu para lançar o pedido</h2>
                <p class="mt-2 text-sm text-neutral-600">{{ $request->failure_reason ?: 'Chame o garçom para pedir.' }}</p>
            @endif

            <button type="button" wire:click="backToMenu"
                class="mt-6 rounded-full border border-neutral-300 px-5 py-2.5 text-sm font-semibold hover:bg-neutral-100">
                Pedir mais alguma coisa
            </button>
        </section>
    @elseif ($view === 'bill')
        @php($bill = $this->bill)
        <section class="px-4 py-4">
            <button type="button" wire:click="backToMenu" class="inline-flex min-h-11 items-center text-sm font-semibold text-neutral-700 hover:underline focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]">← Voltar ao cardápio</button>
            <h2 class="mt-3 text-xl font-bold">Conta da mesa</h2>

            @if ($bill['tabs'] === [])
                <p class="mt-4 text-sm text-neutral-600">Ainda não há consumo lançado nesta mesa.</p>
            @else
                @foreach ($bill['tabs'] as $tab)
                    <div class="mt-4 rounded-xl border border-neutral-200 bg-white" wire:key="tab-{{ $loop->index }}">
                        @if (count($bill['tabs']) > 1)
                            <p class="border-b border-neutral-200 px-3 py-2 text-sm font-semibold">{{ $tab['label'] }}</p>
                        @endif
                        <ul class="divide-y divide-neutral-100 text-sm">
                            @foreach ($tab['items'] as $item)
                                <li class="flex justify-between gap-3 px-3 py-2">
                                    <span>{{ $item['qty'] }}× {{ $item['name'] }}</span>
                                    <span class="shrink-0">{{ $brl($item['subtotal']) }}</span>
                                </li>
                            @endforeach
                            @if ($tab['service_fee'] > 0)
                                <li class="flex justify-between px-3 py-2 text-neutral-600"><span>Taxa de serviço</span><span>{{ $brl($tab['service_fee']) }}</span></li>
                            @endif
                            @if ($tab['couvert_fee'] > 0)
                                <li class="flex justify-between px-3 py-2 text-neutral-600"><span>Couvert</span><span>{{ $brl($tab['couvert_fee']) }}</span></li>
                            @endif
                            @if ($tab['discount'] > 0)
                                <li class="flex justify-between px-3 py-2 text-neutral-600"><span>Desconto</span><span>− {{ $brl($tab['discount']) }}</span></li>
                            @endif
                        </ul>
                    </div>
                @endforeach

                <div class="mt-4 flex items-center justify-between text-lg font-bold">
                    <span>Total</span>
                    <span>{{ $brl($bill['total']) }}</span>
                </div>

                @if ($bill['requested'])
                    <p role="status" class="mt-5 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-center text-sm font-semibold text-green-800">
                        Conta já solicitada. O garçom já está a caminho.
                    </p>
                @else
                    <button type="button" wire:click="requestBill" wire:loading.attr="disabled" wire:target="requestBill"
                        class="mt-5 min-h-11 w-full rounded-full bg-[var(--mc-red)] px-4 py-3 font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--mc-red)] disabled:opacity-60">
                        <span wire:loading.remove wire:target="requestBill">Pedir a conta</span>
                        <span wire:loading wire:target="requestBill">Avisando o garçom…</span>
                    </button>
                @endif
                <p class="mt-2 text-center text-xs text-neutral-600">O pagamento é feito com o garçom ou no caixa.</p>
            @endif
        </section>
    @else
        <section class="px-4 py-2">
            @forelse ($this->categories as $category)
                <div id="cat-{{ $category['id'] }}" class="scroll-mt-32 pt-4" wire:key="cat-{{ $category['id'] }}">
                    <h2 class="text-base font-bold">{{ $category['name'] }}</h2>
                    <ul class="mt-2 divide-y divide-neutral-200 rounded-xl border border-neutral-200 bg-white">
                        @foreach ($category['products'] as $product)
                            <li wire:key="p-{{ $product['id'] }}" class="flex items-center gap-2 pr-3">
                                <button type="button" wire:click="openProduct({{ $product['id'] }})"
                                    class="flex min-w-0 flex-1 items-center gap-3 px-3 py-3 text-left hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-[var(--mc-red)]">
                                    <div class="min-w-0 flex-1">
                                        <p class="font-semibold">{{ $product['name'] }}</p>
                                        @if ($product['description'])
                                            <p class="mt-0.5 line-clamp-2 text-xs text-neutral-600">{{ $product['description'] }}</p>
                                        @endif
                                        <p class="mt-1 text-sm font-semibold">
                                            @if ($product['has_options'] && $product['price'] <= 0)
                                                ver opções
                                            @else
                                                {{ $brl($product['price']) }}
                                            @endif
                                        </p>
                                    </div>
                                    @if ($product['image_url'])
                                        <img src="{{ $product['image_url'] }}" alt="" loading="lazy" class="h-16 w-16 shrink-0 rounded-lg object-cover">
                                    @endif
                                </button>
                                @if (! $product['has_options'] && $product['price'] > 0)
                                    <button type="button" wire:click="quickAdd({{ $product['id'] }})" wire:loading.attr="disabled" wire:target="quickAdd({{ $product['id'] }})"
                                        aria-label="Adicionar {{ $product['name'] }}"
                                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-neutral-900 text-lg font-bold text-white hover:bg-neutral-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--mc-red)] disabled:opacity-50">
                                        +
                                    </button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @empty
                <p class="py-10 text-center text-sm text-neutral-600">Nenhum item disponível agora. Chame o garçom.</p>
            @endforelse
        </section>

        @if ($cart !== [])
            <div class="fixed inset-x-0 bottom-0 z-30 border-t border-neutral-200 bg-white px-4 py-3">
                <button type="button" wire:click="showCart"
                    class="mx-auto flex min-h-11 w-full max-w-xl items-center justify-between rounded-full bg-[var(--mc-red)] px-5 py-3 font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--mc-red)]">
                    <span>Ver pedido ({{ $cartCount }})</span>
                    <span>{{ $brl($cartTotal) }}</span>
                </button>
            </div>
        @endif
    @endif
    </main>
</div>

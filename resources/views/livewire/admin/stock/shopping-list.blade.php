<div class="space-y-4">
    <div class="flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100 grow">Comprar</h1>

        @if (!$disabled && $branches->count() > 1)
            <flux:select wire:model.live="branchFilter" class="w-auto min-w-36">
                <flux:select.option value="">Todas as filiais</flux:select.option>
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
    </div>

    @if ($disabled)
        <div class="bg-zinc-50 border border-zinc-200 rounded-xl p-6 text-center dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-zinc-500 dark:text-zinc-400">O módulo de estoque de insumos não está ativo para esta empresa.</p>
            <a href="{{ route('admin.stock.settings') }}" class="mt-2 inline-block text-sm text-purple-600 hover:underline dark:text-purple-400">Ir para Ajustes de estoque</a>
        </div>
    @else
        @if ($supplyGroups->isEmpty() && $productItems->isEmpty())
            <div class="bg-white border border-zinc-200 rounded-xl p-8 text-center dark:bg-zinc-800 dark:border-zinc-700">
                <svg class="size-10 mx-auto text-zinc-300 mb-3" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>
                </svg>
                <p class="text-zinc-500 dark:text-zinc-400">Tudo bem por aqui — nenhum item abaixo do mínimo.</p>
            </div>
        @else
            {{-- Ações globais --}}
            <div class="flex flex-wrap gap-2">
                <flux:button
                    size="sm"
                    icon="clipboard-document"
                    x-data
                    x-on:click="
                        const text = $wire.listText(false, null);
                        text.then(t => navigator.clipboard.writeText(t));
                    "
                >
                    Copiar lista
                </flux:button>

                @if ($suppliers->isNotEmpty())
                    <div x-data="{ open: false }" class="relative">
                        <flux:button size="sm" icon="chat-bubble-left-ellipsis" x-on:click="open = !open">
                            WhatsApp por fornecedor
                        </flux:button>
                        <div x-show="open" x-on:click.away="open = false"
                            class="absolute left-0 mt-1 z-10 bg-white border border-zinc-200 rounded-xl shadow-lg min-w-48 dark:bg-zinc-800 dark:border-zinc-700">
                            @foreach ($suppliers as $supplier)
                                @php $waNum = \App\Livewire\Admin\Stock\ShoppingList::whatsappNumber($supplier->phone); @endphp
                                @if ($waNum)
                                    <button
                                        type="button"
                                        class="w-full text-left px-4 py-2.5 text-sm text-zinc-700 hover:bg-zinc-50 first:rounded-t-xl last:rounded-b-xl dark:text-zinc-200 dark:hover:bg-zinc-700"
                                        x-data
                                        x-on:click="
                                            open = false;
                                            const text = $wire.listText(true, {{ $supplier->id }});
                                            text.then(t => window.open('https://wa.me/{{ $waNum }}?text=' + encodeURIComponent(t), '_blank'));
                                        "
                                    >
                                        {{ $supplier->name }}
                                    </button>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>

            {{-- Insumos por fornecedor --}}
            @if ($supplyGroups->isNotEmpty())
                @foreach ($supplyGroups as $supplierName => $items)
                    @php
                        $first = $items->first();
                        $phone = \App\Livewire\Admin\Stock\ShoppingList::whatsappNumber($first->supplier_phone);
                    @endphp
                    <div class="bg-white border border-zinc-200 rounded-xl overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                        <div class="flex items-center gap-3 px-4 py-3 border-b border-zinc-100 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900/40">
                            <svg class="size-4 text-zinc-400 shrink-0" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 0 1-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 0 0-3.213-9.193 2.056 2.056 0 0 0-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 0 0-10.026 0 1.106 1.106 0 0 0-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12"/>
                            </svg>
                            <span class="font-semibold text-sm text-zinc-700 dark:text-zinc-200 grow">
                                {{ $supplierName ?: 'Sem fornecedor' }}
                            </span>
                            @if ($phone)
                                <a
                                    href="#"
                                    x-data
                                    x-on:click.prevent="
                                        const text = $wire.listText(true, {{ $first->supplier_id }});
                                        text.then(t => window.open('https://wa.me/{{ $phone }}?text=' + encodeURIComponent(t), '_blank'));
                                    "
                                    class="text-xs text-green-600 hover:text-green-700 flex items-center gap-1 dark:text-green-400"
                                >
                                    <svg class="size-3.5" viewBox="0 0 24 24" fill="currentColor"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413Z"/></svg>
                                    WhatsApp
                                </a>
                            @endif
                        </div>

                        <div class="divide-y divide-zinc-100 dark:divide-zinc-700">
                            @foreach ($items as $item)
                                <div class="grid grid-cols-[1fr_auto_auto] sm:grid-cols-[1fr_120px_120px_100px] items-center gap-3 px-4 py-3">
                                    <div>
                                        <p class="text-sm font-medium text-zinc-800 dark:text-zinc-100">{{ $item->item_name }}</p>
                                        <p class="text-xs text-zinc-400 mt-0.5">
                                            Atual: {{ $item->quantity_formatted }} &mdash; Mín: {{ $item->min_formatted }}
                                        </p>
                                    </div>
                                    <div class="hidden sm:block text-right">
                                        <p class="text-xs text-zinc-400">Precisa</p>
                                        <p class="text-sm font-medium text-orange-600 dark:text-orange-400">
                                            {{ rtrim(rtrim(number_format($item->needed, 3, ',', '.'), '0'), ',') }} {{ $item->unit }}
                                        </p>
                                    </div>
                                    <div>
                                        <label class="sr-only">Quantidade a pedir</label>
                                        <flux:input
                                            type="number"
                                            step="0.001"
                                            min="0"
                                            wire:model.blur="quantities.{{ $item->key }}"
                                            placeholder="{{ rtrim(rtrim(number_format($item->needed_purchase, 3, ',', '.'), '0'), ',') }}"
                                            class="w-28 text-sm"
                                        />
                                    </div>
                                    <div class="text-xs text-zinc-400 whitespace-nowrap">
                                        {{ $item->purchase_unit_name ?: $item->unit }}
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            @endif

            {{-- Produtos de revenda --}}
            @if ($productItems->isNotEmpty())
                <div class="bg-white border border-zinc-200 rounded-xl overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                    <div class="flex items-center gap-3 px-4 py-3 border-b border-zinc-100 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900/40">
                        <svg class="size-4 text-zinc-400 shrink-0" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m20.25 7.5-.625 10.632a2.25 2.25 0 0 1-2.247 2.118H6.622a2.25 2.25 0 0 1-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125Z"/>
                        </svg>
                        <span class="font-semibold text-sm text-zinc-700 dark:text-zinc-200">Produtos para repor</span>
                    </div>

                    <div class="divide-y divide-zinc-100 dark:divide-zinc-700">
                        @foreach ($productItems as $item)
                            <div class="grid grid-cols-[1fr_auto_auto] sm:grid-cols-[1fr_120px_120px_100px] items-center gap-3 px-4 py-3">
                                <div>
                                    <p class="text-sm font-medium text-zinc-800 dark:text-zinc-100">{{ $item->item_name }}</p>
                                    <p class="text-xs text-zinc-400 mt-0.5">
                                        Atual: {{ $item->quantity_formatted }} un &mdash; Mín: {{ $item->min_formatted }} un
                                    </p>
                                </div>
                                <div class="hidden sm:block text-right">
                                    <p class="text-xs text-zinc-400">Precisa</p>
                                    <p class="text-sm font-medium text-orange-600 dark:text-orange-400">
                                        {{ number_format($item->needed, 0, ',', '.') }} un
                                    </p>
                                </div>
                                <div>
                                    <label class="sr-only">Quantidade a pedir</label>
                                    <flux:input
                                        type="number"
                                        step="1"
                                        min="0"
                                        wire:model.blur="quantities.{{ $item->key }}"
                                        placeholder="{{ number_format($item->needed, 0, ',', '.') }}"
                                        class="w-28 text-sm"
                                    />
                                </div>
                                <div class="text-xs text-zinc-400">un</div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        @endif
    @endif
</div>

<div class="space-y-4">
    <x-admin.stock-nav current="shopping" />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Comprar</h1>
        @if (! $disabled && $canReceive)
            <flux:button size="sm" variant="primary" icon="inbox-arrow-down" :href="route('admin.stock.entries')" wire:navigate>
                Lançar entrada
            </flux:button>
        @endif
    </div>

    @if ($disabled)
        <div class="bg-white border rounded-xl shadow-sm p-8 text-center dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-neutral-500 dark:text-neutral-400">O módulo de estoque de insumos não está ativo para esta empresa.</p>
            @if ($isCompanyAdmin)
                <a href="{{ route('admin.stock.settings') }}" wire:navigate class="mt-2 inline-block text-sm font-medium text-amber-600 hover:underline dark:text-amber-400">
                    Ir para Ajustes de estoque →
                </a>
            @endif
        </div>
    @else
        @if ($branches->count() > 1)
            <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="shopping-filters-title">
                <div class="flex items-center justify-between gap-3">
                    <h2 id="shopping-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar lista</h2>
                    @if ($branchFilter !== null)
                        <flux:button wire:click="$set('branchFilter', null)" variant="ghost" size="sm" icon="x-mark">
                            Limpar filtro
                        </flux:button>
                    @endif
                </div>
                <div class="max-w-xs">
                    <flux:select wire:model.live="branchFilter" label="Filial">
                        <flux:select.option value="">Todas as filiais</flux:select.option>
                        @foreach ($branches as $branch)
                            <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            </section>
        @endif

        @if ($supplyGroups->isEmpty() && $productItems->isEmpty())
            <div class="bg-white border rounded-xl shadow-sm p-8 text-center dark:bg-zinc-800 dark:border-zinc-700">
                <svg class="size-10 mx-auto text-neutral-300 dark:text-zinc-600 mb-3" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>
                </svg>
                <p class="text-neutral-500 dark:text-neutral-400">Tudo bem por aqui — nenhum item abaixo do mínimo.</p>
            </div>
        @else
            {{-- Ações globais --}}
            <div class="flex flex-wrap gap-2">
                <flux:button
                    size="sm"
                    variant="primary"
                    icon="clipboard-document"
                    x-data="{ copied: false }"
                    x-on:click="
                        $wire.listText(false, null).then(t => {
                            navigator.clipboard.writeText(t);
                            copied = true;
                            setTimeout(() => copied = false, 2000);
                        });
                    "
                >
                    <span x-show="!copied">Copiar lista</span>
                    <span x-show="copied" x-cloak>Lista copiada!</span>
                </flux:button>

                @if ($suppliers->isNotEmpty())
                    <flux:dropdown position="bottom" align="start">
                        <flux:button size="sm" variant="ghost" icon="chat-bubble-left-ellipsis" icon-trailing="chevron-down">
                            WhatsApp por fornecedor
                        </flux:button>

                        <flux:menu>
                            @foreach ($suppliers as $supplier)
                                @php $waNum = \App\Livewire\Admin\Stock\ShoppingList::whatsappNumber($supplier->phone); @endphp
                                @if ($waNum)
                                    <flux:menu.item
                                        x-on:click="$wire.listText(true, {{ $supplier->id }}).then(t => window.open('https://wa.me/{{ $waNum }}?text=' + encodeURIComponent(t), '_blank'))"
                                    >
                                        {{ $supplier->name }}
                                    </flux:menu.item>
                                @endif
                            @endforeach
                        </flux:menu>
                    </flux:dropdown>
                @endif
            </div>

            {{-- Insumos por fornecedor --}}
            @if ($supplyGroups->isNotEmpty())
                @foreach ($supplyGroups as $supplierName => $items)
                    @php
                        $first = $items->first();
                        $phone = \App\Livewire\Admin\Stock\ShoppingList::whatsappNumber($first->supplier_phone);
                    @endphp
                    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                        <div class="flex items-center gap-3 px-4 py-3 border-b bg-neutral-50 dark:border-zinc-700 dark:bg-zinc-900/40">
                            <flux:icon name="truck" class="size-4 text-neutral-400 shrink-0" />
                            <span class="font-semibold text-sm text-neutral-700 dark:text-neutral-200 grow">
                                {{ $supplierName ?: 'Sem fornecedor' }}
                            </span>
                            @if ($phone)
                                <a
                                    href="#"
                                    x-data
                                    x-on:click.prevent="
                                        $wire.listText(true, {{ $first->supplier_id }}).then(t => window.open('https://wa.me/{{ $phone }}?text=' + encodeURIComponent(t), '_blank'));
                                    "
                                    class="text-xs font-medium text-green-600 hover:text-green-700 flex items-center gap-1 dark:text-green-400"
                                >
                                    WhatsApp
                                </a>
                            @endif
                        </div>

                        <div class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($items as $item)
                                <div class="grid grid-cols-[1fr_auto_auto] sm:grid-cols-[1fr_120px_120px_100px] items-center gap-3 px-4 py-3">
                                    <div>
                                        <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $item->item_name }}</p>
                                        <p class="text-xs text-neutral-400 mt-0.5">
                                            Atual: {{ $item->quantity_formatted }} &mdash; Mín: {{ $item->min_formatted }}
                                        </p>
                                    </div>
                                    <div class="hidden sm:block text-right">
                                        <p class="text-xs text-neutral-400">Precisa</p>
                                        <p class="text-sm font-medium text-amber-600 dark:text-amber-400">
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
                                    <div class="text-xs text-neutral-400 whitespace-nowrap">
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
                <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                    <div class="flex items-center gap-3 px-4 py-3 border-b bg-neutral-50 dark:border-zinc-700 dark:bg-zinc-900/40">
                        <flux:icon name="archive-box" class="size-4 text-neutral-400 shrink-0" />
                        <span class="font-semibold text-sm text-neutral-700 dark:text-neutral-200">Produtos para repor</span>
                    </div>

                    <div class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($productItems as $item)
                            <div class="grid grid-cols-[1fr_auto_auto] sm:grid-cols-[1fr_120px_120px_100px] items-center gap-3 px-4 py-3">
                                <div>
                                    <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $item->item_name }}</p>
                                    <p class="text-xs text-neutral-400 mt-0.5">
                                        Atual: {{ $item->quantity_formatted }} un &mdash; Mín: {{ $item->min_formatted }} un
                                    </p>
                                </div>
                                <div class="hidden sm:block text-right">
                                    <p class="text-xs text-neutral-400">Precisa</p>
                                    <p class="text-sm font-medium text-amber-600 dark:text-amber-400">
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
                                <div class="text-xs text-neutral-400">un</div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        @endif
    @endif
</div>

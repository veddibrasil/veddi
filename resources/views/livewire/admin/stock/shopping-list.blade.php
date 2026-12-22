<div class="space-y-4">
    <x-admin.unsaved-guard
        :save="['createDraftEntry', 'createDraftEntryFromForecast', 'createQuoteFromForecast', 'createQuoteFromShoppingList', 'setSuggestionMode', 'saveSupplierPhone']"
        :ignore="['branchFilter', 'suggestionMode', 'forecastDays', 'showPhoneModal']"
    />

    <x-admin.page-header title="Lista de compras" description="Itens abaixo do mínimo e quanto comprar.">
        <x-slot:actions>
            @if (! $disabled)
                <flux:button variant="ghost" icon="arrow-down-tray" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">
                    <span wire:loading.remove wire:target="exportCsv">Exportar CSV</span>
                    <span wire:loading wire:target="exportCsv">Exportando...</span>
                </flux:button>
            @endif
            @if (! $disabled && config('stock.quotes_enabled', true))
                <flux:button variant="ghost" :href="route('admin.stock.quotes')" wire:navigate>
                    Cotações
                </flux:button>
            @endif
            @if (! $disabled && $canReceive)
                <flux:button variant="ghost" icon="inbox-arrow-down" :href="route('admin.stock.entries')" wire:navigate>
                    Ir para Entradas
                </flux:button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.stock-nav current="shopping" />

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    <x-admin.flash-error />

    @if ($disabled)
        <div class="bg-white border rounded-xl shadow-sm p-8 text-center dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-neutral-500 dark:text-neutral-400">O módulo de estoque de insumos não está ativo para esta empresa.</p>
            @if ($isCompanyAdmin)
                <a href="{{ route('admin.stock.settings') }}" wire:navigate class="mt-2 inline-block text-sm font-medium text-brand-600 hover:underline dark:text-brand-400">
                    Ir para Ajustes de estoque →
                </a>
            @endif
        </div>
    @else
        @if ($branches->count() > 1)
            <section data-unsaved-ignore class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="shopping-filters-title">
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

        @if (config('stock.forecast_enabled', true))
            <div data-unsaved-ignore class="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-white p-3 dark:border-zinc-700 dark:bg-zinc-800">
                <div class="inline-flex rounded-lg border border-neutral-200 bg-neutral-50 p-0.5 dark:border-zinc-700 dark:bg-zinc-900" role="group" aria-label="Como calcular a sugestão de compra">
                    <button
                        type="button"
                        aria-pressed="{{ $suggestionMode === 'forecast' ? 'false' : 'true' }}"
                        wire:click="setSuggestionMode('min')"
                        class="min-h-9 max-sm:min-h-11 px-3 rounded-md text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $suggestionMode === 'forecast' ? 'text-neutral-600 hover:text-neutral-800 dark:text-neutral-300' : 'bg-white text-neutral-900 shadow-sm dark:bg-zinc-700 dark:text-neutral-100' }}"
                    >
                        Por mínimo/par
                    </button>
                    <button
                        type="button"
                        aria-pressed="{{ $suggestionMode === 'forecast' ? 'true' : 'false' }}"
                        wire:click="setSuggestionMode('forecast')"
                        class="min-h-9 max-sm:min-h-11 px-3 rounded-md text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $suggestionMode === 'forecast' ? 'bg-white text-neutral-900 shadow-sm dark:bg-zinc-700 dark:text-neutral-100' : 'text-neutral-600 hover:text-neutral-800 dark:text-neutral-300' }}"
                    >
                        Por previsão de consumo
                    </button>
                </div>
                @if ($suggestionMode === 'forecast')
                    <div class="flex items-center gap-2 text-sm">
                        <label for="forecast-days">Cobrir os próximos</label>
                        <flux:input id="forecast-days" wire:model.live.debounce.600ms="forecastDays" type="number" min="1" max="30" inputmode="numeric" class="w-20" />
                        <span>dias</span>
                    </div>
                @endif
            </div>
        @endif

        @if ($suggestionMode === 'forecast' && config('stock.forecast_enabled', true))
            @php
                $forecastCollection = collect($forecastItems ?? []);
                $hasHistory = $forecastCollection->contains(fn ($r) => $r['projected_consumption'] > 0);
                $hasSuggestedForecast = $forecastCollection->contains(fn ($r) => $r['suggested_buy_purchase'] > 0);
            @endphp
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs text-neutral-500 dark:text-neutral-400">
                    Previsão pelo consumo das últimas 8 semanas, por dia da semana (as 4 mais recentes pesam o dobro)
                    @if (! empty($forecastBranchName))
                        · Filial: <strong>{{ $forecastBranchName }}</strong>@if ($branches->count() > 1) (troque no filtro acima)@endif
                    @endif
                    . Sugestão = consumo previsto + estoque mínimo − saldo atual.
                </p>

                @if ($forecastCollection->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:button
                            size="sm"
                            variant="outline"
                            icon="clipboard-document"
                            x-data="{ copied: false, copyError: false }"
                            x-on:click="
                                $wire.forecastListText().then(async t => {
                                    if (!t) return;
                                    try {
                                        await navigator.clipboard.writeText(t);
                                        copied = true;
                                        copyError = false;
                                        setTimeout(() => copied = false, 2000);
                                    } catch (e) {
                                        copyError = true;
                                        setTimeout(() => copyError = false, 3000);
                                    }
                                });
                            "
                        >
                            <span x-show="!copied && !copyError">Copiar previsão</span>
                            <span x-show="copied" x-cloak>Previsão copiada!</span>
                            <span x-show="copyError" x-cloak>Não foi possível copiar</span>
                        </flux:button>

                        @if (($forecastSuppliers ?? collect())->isNotEmpty())
                            <flux:dropdown position="bottom" align="start">
                                <flux:button size="sm" variant="ghost" icon="chat-bubble-left-ellipsis" icon-trailing="chevron-down">
                                    WhatsApp
                                </flux:button>
                                <flux:menu>
                                    @foreach ($forecastSuppliers as $supplier)
                                        @php $waNum = \App\Livewire\Admin\Stock\ShoppingList::whatsappNumber($supplier->phone); @endphp
                                        @if ($waNum)
                                            <flux:menu.item
                                                x-on:click="
                                                    const popup = window.open('about:blank', '_blank');
                                                    $wire.forecastListText().then(t => {
                                                        if (!t) { popup?.close(); return; }
                                                        const url = 'https://wa.me/{{ $waNum }}?text=' + encodeURIComponent(t);
                                                        if (popup) {
                                                            popup.opener = null;
                                                            popup.location.href = url;
                                                        } else {
                                                            window.location.href = url;
                                                        }
                                                    }).catch(() => { popup?.close(); });
                                                "
                                            >
                                                {{ $supplier->name }}
                                            </flux:menu.item>
                                        @endif
                                    @endforeach
                                </flux:menu>
                            </flux:dropdown>
                        @endif

                        @if ($canReceive && config('stock.quotes_enabled', true))
                            <flux:button
                                size="sm"
                                variant="outline"
                                icon="document-text"
                                wire:click="createQuoteFromForecast"
                                wire:loading.attr="disabled"
                                wire:target="createQuoteFromForecast"
                            >
                                <span wire:loading.remove wire:target="createQuoteFromForecast">Criar cotação</span>
                                <span wire:loading wire:target="createQuoteFromForecast">Preparando...</span>
                            </flux:button>
                        @endif

                        @if ($canReceive)
                            <flux:button
                                size="sm"
                                variant="primary"
                                icon="inbox-arrow-down"
                                wire:click="createDraftEntryFromForecast"
                                wire:loading.attr="disabled"
                                wire:target="createDraftEntryFromForecast"
                            >
                                <span wire:loading.remove wire:target="createDraftEntryFromForecast">Gerar rascunho de entrada</span>
                                <span wire:loading wire:target="createDraftEntryFromForecast">Gerando...</span>
                            </flux:button>
                        @endif
                    </div>
                @endif
            </div>
            @if ($forecastCollection->isNotEmpty() && ! $hasHistory)
                <x-admin.alert variant="warning">Ainda não há vendas com baixa de estoque nas últimas 8 semanas nesta filial; a previsão fica zerada até a ficha técnica começar a baixar insumos.</x-admin.alert>
            @endif
            <div wire:loading.class="opacity-60 transition-opacity" wire:target="branchFilter,suggestionMode,forecastDays" class="overflow-hidden rounded-xl border bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-800">
                <div class="overflow-x-auto">
                <table class="table-stack w-full text-left text-sm">
                    <thead class="border-b bg-neutral-50 text-xs uppercase text-neutral-500 dark:border-zinc-700 dark:bg-zinc-900/40">
                        <tr>
                            <th scope="col" class="px-4 py-2.5">Insumo</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Saldo atual</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Previsto ({{ $forecastDaysShown }}d)</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Sugestão de compra</th>
                            <th scope="col" class="px-4 py-2.5">Memória de cálculo</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y dark:divide-zinc-700">
                        @forelse ($forecastItems ?? [] as $row)
                            @php $forecastInputId = 'forecast-qty-'.$row['stock_item_id']; @endphp
                            <tr wire:key="forecast-{{ $row['stock_item_id'] ?? $loop->index }}" class="{{ $row['suggested_buy_base'] <= 0 ? 'text-neutral-500 dark:text-neutral-400' : '' }}">
                                <td class="px-4 py-2.5 font-medium" data-label="Insumo">{{ $row['name'] }}</td>
                                <td class="px-4 py-2.5 num text-right" data-label="Saldo atual">{{ number_format($row['current_qty'], 2, ',', '.') }} {{ $row['unit'] }}</td>
                                <td class="px-4 py-2.5 num text-right" data-label="Previsto">{{ number_format($row['projected_consumption'], 2, ',', '.') }} {{ $row['unit'] }}</td>
                                <td class="px-4 py-2.5 num text-right font-semibold {{ $row['suggested_buy_base'] > 0 ? 'text-brand-700 dark:text-brand-300' : '' }}" data-label="Sugestão">
                                    @if ($row['suggested_buy_base'] > 0)
                                        <div class="inline-flex items-center justify-end gap-1.5">
                                            <label for="{{ $forecastInputId }}" class="sr-only">Quantidade prevista para {{ $row['name'] }}</label>
                                            <flux:input
                                                id="{{ $forecastInputId }}"
                                                type="number"
                                                step="0.001"
                                                min="0"
                                                wire:model.blur="quantities.forecast:{{ $row['stock_item_id'] }}"
                                                placeholder="{{ number_format($row['suggested_buy_purchase'], 2, ',', '.') }}"
                                                class="w-24 text-right text-sm"
                                            />
                                            <span class="text-xs font-normal text-neutral-600 dark:text-neutral-400">{{ $row['purchase_unit_name'] }}</span>
                                        </div>
                                    @else
                                        <span class="font-normal">Estoque suficiente</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-xs text-neutral-600 dark:text-neutral-400" data-label="Memória">{{ $row['explanation'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-6 text-center text-neutral-500">Nenhum insumo com saldo controlado nesta filial. Lance uma entrada ou contagem para começar.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                </div>
            </div>
        @endif

        @if ($suggestionMode !== 'forecast' || ! config('stock.forecast_enabled', true))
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
                    variant="outline"
                    icon="clipboard-document"
                    x-data="{ copied: false, copyError: false }"
                    x-on:click="
                        $wire.listText(false, null).then(async t => {
                            try {
                                await navigator.clipboard.writeText(t);
                                copied = true;
                                copyError = false;
                                setTimeout(() => copied = false, 2000);
                            } catch (e) {
                                copyError = true;
                                setTimeout(() => copyError = false, 3000);
                            }
                        });
                    "
                >
                    <span x-show="!copied && !copyError">Copiar lista</span>
                    <span x-show="copied" x-cloak>Lista copiada!</span>
                    <span x-show="copyError" x-cloak>Não foi possível copiar</span>
                </flux:button>

                @if ($canReceive && $supplyGroups->isNotEmpty() && config('stock.quotes_enabled', true))
                    <flux:button
                        size="sm"
                        variant="outline"
                        icon="document-text"
                        wire:click="createQuoteFromShoppingList"
                        wire:loading.attr="disabled"
                        wire:target="createQuoteFromShoppingList"
                    >
                        <span wire:loading.remove wire:target="createQuoteFromShoppingList">Cotar itens</span>
                        <span wire:loading wire:target="createQuoteFromShoppingList">Preparando...</span>
                    </flux:button>
                @endif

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
                                        x-on:click="
                                            const popup = window.open('about:blank', '_blank');
                                            $wire.listText(true, {{ $supplier->id }}).then(t => {
                                                const url = 'https://wa.me/{{ $waNum }}?text=' + encodeURIComponent(t);
                                                if (popup) {
                                                    popup.opener = null;
                                                    popup.location.href = url;
                                                } else {
                                                    window.location.href = url;
                                                }
                                            }).catch(() => { popup?.close(); });
                                        "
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
                        $entryTarget = 'createDraftEntry('.($first->supplier_id ? $first->supplier_id : 'null').', false)';
                    @endphp
                    <div wire:key="supply-group-{{ $first->supplier_id ?? 'none' }}" class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                        <div class="flex flex-wrap items-center gap-2 px-4 py-3 border-b bg-neutral-50 dark:border-zinc-700 dark:bg-zinc-900/40">
                            <flux:icon name="truck" class="size-4 text-neutral-400 shrink-0" aria-hidden="true" />
                            <span class="font-semibold text-sm text-neutral-700 dark:text-neutral-200 grow">
                                {{ $supplierName ?: 'Sem fornecedor' }}
                            </span>
                            @if ($phone)
                                <button
                                    type="button"
                                    x-data
                                    x-on:click="
                                        const popup = window.open('about:blank', '_blank');
                                        $wire.listText(true, {{ $first->supplier_id }}).then(t => {
                                            const url = 'https://wa.me/{{ $phone }}?text=' + encodeURIComponent(t);
                                            if (popup) {
                                                popup.opener = null;
                                                popup.location.href = url;
                                            } else {
                                                window.location.href = url;
                                            }
                                        }).catch(() => { popup?.close(); });
                                    "
                                    class="inline-flex items-center gap-1.5 min-h-9 px-3 rounded-lg text-xs font-medium border border-green-200 bg-green-50 text-green-700 hover:bg-green-100 dark:bg-green-900/20 dark:border-green-800 dark:text-green-300 transition-colors"
                                >
                                    <flux:icon name="chat-bubble-left-ellipsis" class="size-3.5" aria-hidden="true" />
                                    WhatsApp
                                </button>
                            @elseif ($first->supplier_id && $canManageSuppliers)
                                <flux:button
                                    size="xs"
                                    variant="ghost"
                                    icon="phone"
                                    wire:click="openSupplierPhoneModal({{ $first->supplier_id }})"
                                >
                                    Adicionar WhatsApp
                                </flux:button>
                            @elseif (! $first->supplier_id)
                                <flux:button
                                    size="xs"
                                    variant="ghost"
                                    :href="route('admin.stock.index')"
                                    wire:navigate
                                >
                                    Definir fornecedor nos itens
                                </flux:button>
                            @endif
                            @if ($canReceive)
                                <flux:button
                                    size="sm"
                                    variant="primary"
                                    icon="inbox-arrow-down"
                                    wire:click="{{ $entryTarget }}"
                                    wire:loading.attr="disabled"
                                    wire:target="{{ $entryTarget }}"
                                >
                                    <span wire:loading.remove wire:target="{{ $entryTarget }}">Gerar entrada</span>
                                    <span wire:loading wire:target="{{ $entryTarget }}">Gerando...</span>
                                </flux:button>
                            @endif
                        </div>

                        <div class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($items as $item)
                                @php $inputId = 'qty-'.md5($item->key); @endphp
                                <div wire:key="supply-item-{{ md5($item->key) }}" class="grid grid-cols-1 sm:grid-cols-[1fr_120px_120px_100px] items-center gap-3 px-4 py-3">
                                    <div>
                                        <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">
                                            {{ $item->item_name }}
                                            @if ($branches->count() > 1 && ! $branchFilter && ! empty($item->branch_name))
                                                <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[11px] font-normal bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">{{ $item->branch_name }}</span>
                                            @endif
                                        </p>
                                        <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-0.5">
                                            Atual: {{ $item->quantity_formatted }} &mdash; Mín: {{ $item->min_formatted }}
                                            <span class="sm:hidden">· Precisa: <strong>{{ \App\Support\StockUnit::format($item->needed, $item->unit) }}</strong></span>
                                        </p>
                                    </div>
                                    <div class="hidden sm:block text-right">
                                        <p class="text-xs text-neutral-600 dark:text-neutral-400">Precisa</p>
                                        <p class="text-sm font-medium text-brand-600 dark:text-brand-400">
                                            {{ \App\Support\StockUnit::format($item->needed, $item->unit) }}
                                        </p>
                                    </div>
                                    <div class="flex items-center gap-2 sm:block">
                                        <label for="{{ $inputId }}" class="sr-only">Quantidade a pedir de {{ $item->item_name }}</label>
                                        <flux:input
                                            id="{{ $inputId }}"
                                            type="number"
                                            step="0.001"
                                            min="0"
                                            aria-label="Quantidade a pedir de {{ $item->item_name }}"
                                            wire:model.blur="quantities.{{ $item->key }}"
                                            placeholder="{{ rtrim(rtrim(number_format($item->needed_purchase, 3, ',', '.'), '0'), ',') }}"
                                            class="w-28 text-sm"
                                        />
                                        <span class="sm:hidden text-xs text-neutral-600 dark:text-neutral-400 whitespace-nowrap">{{ $item->purchase_unit_name ?: $item->unit }}</span>
                                    </div>
                                    <div class="hidden sm:block text-xs text-neutral-600 dark:text-neutral-400 whitespace-nowrap">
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
                        <flux:icon name="archive-box" class="size-4 text-neutral-500 shrink-0" aria-hidden="true" />
                        <span class="font-semibold text-sm text-neutral-700 dark:text-neutral-200 grow">Produtos de revenda para repor</span>
                        @if ($canReceive)
                            <flux:button
                                size="sm"
                                variant="primary"
                                icon="inbox-arrow-down"
                                wire:click="createDraftEntry(null, true)"
                                wire:loading.attr="disabled"
                                wire:target="createDraftEntry(null, true)"
                            >
                                <span wire:loading.remove wire:target="createDraftEntry(null, true)">Gerar entrada</span>
                                <span wire:loading wire:target="createDraftEntry(null, true)">Gerando...</span>
                            </flux:button>
                        @endif
                    </div>

                    <div class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($productItems as $item)
                            @php $prodInputId = 'qty-'.md5($item->key); @endphp
                            <div wire:key="product-item-{{ md5($item->key) }}" class="grid grid-cols-1 sm:grid-cols-[1fr_120px_120px_100px] items-center gap-3 px-4 py-3">
                                <div>
                                    <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">
                                        {{ $item->item_name }}
                                        @if ($branches->count() > 1 && ! $branchFilter && ! empty($item->branch_name))
                                            <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[11px] font-normal bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">{{ $item->branch_name }}</span>
                                        @endif
                                    </p>
                                    <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-0.5">
                                        Atual: {{ $item->quantity_formatted }} un &mdash; Mín: {{ $item->min_formatted }} un
                                        <span class="sm:hidden">· Precisa: <strong>{{ number_format($item->needed, 0, ',', '.') }} un</strong></span>
                                    </p>
                                </div>
                                <div class="hidden sm:block text-right">
                                    <p class="text-xs text-neutral-600 dark:text-neutral-400">Precisa</p>
                                    <p class="text-sm font-medium text-brand-600 dark:text-brand-400">
                                        {{ number_format($item->needed, 0, ',', '.') }} un
                                    </p>
                                </div>
                                <div class="flex items-center gap-2 sm:block">
                                    <label for="{{ $prodInputId }}" class="sr-only">Quantidade a pedir de {{ $item->item_name }}</label>
                                    <flux:input
                                        id="{{ $prodInputId }}"
                                        type="number"
                                        step="1"
                                        min="0"
                                        aria-label="Quantidade a pedir de {{ $item->item_name }}"
                                        wire:model.blur="quantities.{{ $item->key }}"
                                        placeholder="{{ number_format($item->needed, 0, ',', '.') }}"
                                        class="w-28 text-sm"
                                    />
                                    <span class="sm:hidden text-xs text-neutral-600 dark:text-neutral-400">un</span>
                                </div>
                                <div class="hidden sm:block text-xs text-neutral-600 dark:text-neutral-400">un</div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        @endif
        @endif
    @endif

    @if ($canManageSuppliers)
        <flux:modal wire:model.self="showPhoneModal" class="w-full max-w-sm">
            <div x-enter-next="$wire.saveSupplierPhone()" class="space-y-4">
                <div>
                    <flux:heading size="lg">WhatsApp do fornecedor</flux:heading>
                    <flux:subheading class="mt-1">Informe o número de <strong>{{ $phoneSupplierName }}</strong> para enviar o pedido em 1 clique.</flux:subheading>
                </div>

                <div>
                    <flux:input wire:model="phoneInput" label="Telefone / WhatsApp *" placeholder="(11) 99999-9999" />
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" wire:click="$set('showPhoneModal', false)">Cancelar</flux:button>
                    <flux:button variant="primary" wire:click="saveSupplierPhone" wire:loading.attr="disabled" wire:target="saveSupplierPhone">
                        Salvar número
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>

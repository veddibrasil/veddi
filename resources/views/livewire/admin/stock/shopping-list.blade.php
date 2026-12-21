<div class="space-y-4">

    <x-admin.page-header title="Lista de compras" description="Itens abaixo do mínimo e quanto comprar.">
        <x-slot:actions>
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

        @if (config('stock.forecast_enabled', true))
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-white p-3 dark:border-zinc-700 dark:bg-zinc-800">
                <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Como calcular a sugestão de compra">
                    <flux:button size="sm" :variant="$suggestionMode === 'forecast' ? 'ghost' : 'primary'" aria-pressed="{{ $suggestionMode === 'forecast' ? 'false' : 'true' }}" wire:click="setSuggestionMode('min')">
                        Por mínimo/par
                    </flux:button>
                    <flux:button size="sm" :variant="$suggestionMode === 'forecast' ? 'primary' : 'ghost'" aria-pressed="{{ $suggestionMode === 'forecast' ? 'true' : 'false' }}" wire:click="setSuggestionMode('forecast')">
                        Por previsão de consumo
                    </flux:button>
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
            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                Previsão pelo consumo das últimas 8 semanas, por dia da semana (as 4 mais recentes pesam o dobro)
                @if (! empty($forecastBranchName))
                    · Filial: <strong>{{ $forecastBranchName }}</strong>@if ($branches->count() > 1) (troque no filtro acima)@endif
                @endif
                . Sugestão = consumo previsto + estoque mínimo − saldo atual.
            </p>
            @php $hasHistory = collect($forecastItems)->contains(fn ($r) => $r['projected_consumption'] > 0); @endphp
            @if (collect($forecastItems)->isNotEmpty() && ! $hasHistory)
                <x-admin.alert variant="warning">Ainda não há vendas com baixa de estoque nas últimas 8 semanas nesta filial; a previsão fica zerada até a ficha técnica começar a baixar insumos.</x-admin.alert>
            @endif
            <div class="overflow-hidden rounded-xl border bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-800">
                <table class="table-stack w-full text-left text-sm">
                    <thead class="border-b bg-neutral-50 text-xs uppercase text-neutral-500 dark:border-zinc-700 dark:bg-zinc-900/40">
                        <tr>
                            <th class="px-4 py-2.5">Insumo</th>
                            <th class="px-4 py-2.5 text-right">Saldo atual</th>
                            <th class="px-4 py-2.5 text-right">Previsto ({{ $forecastDaysShown }}d)</th>
                            <th class="px-4 py-2.5 text-right">Sugestão de compra</th>
                            <th class="px-4 py-2.5">Memória de cálculo</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y dark:divide-zinc-700">
                        @forelse ($forecastItems ?? [] as $row)
                            <tr class="{{ $row['suggested_buy_base'] <= 0 ? 'text-neutral-500 dark:text-neutral-400' : '' }}">
                                <td class="px-4 py-2.5 font-medium" data-label="Insumo">{{ $row['name'] }}</td>
                                <td class="px-4 py-2.5 num text-right" data-label="Saldo atual">{{ number_format($row['current_qty'], 2, ',', '.') }} {{ $row['unit'] }}</td>
                                <td class="px-4 py-2.5 num text-right" data-label="Previsto">{{ number_format($row['projected_consumption'], 2, ',', '.') }} {{ $row['unit'] }}</td>
                                <td class="px-4 py-2.5 num text-right font-semibold {{ $row['suggested_buy_base'] > 0 ? 'text-brand-700 dark:text-brand-300' : '' }}" data-label="Sugestão">
                                    @if ($row['suggested_buy_base'] > 0)
                                        {{ number_format($row['suggested_buy_purchase'], 2, ',', '.') }} {{ $row['purchase_unit_name'] }}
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
                        <div class="flex flex-wrap items-center gap-2 px-4 py-3 border-b bg-neutral-50 dark:border-zinc-700 dark:bg-zinc-900/40">
                            <flux:icon name="truck" class="size-4 text-neutral-400 shrink-0" />
                            <span class="font-semibold text-sm text-neutral-700 dark:text-neutral-200 grow">
                                {{ $supplierName ?: 'Sem fornecedor' }}
                            </span>
                            @if ($phone)
                                <button
                                    type="button"
                                    x-data
                                    x-on:click="
                                        $wire.listText(true, {{ $first->supplier_id }}).then(t => window.open('https://wa.me/{{ $phone }}?text=' + encodeURIComponent(t), '_blank'));
                                    "
                                    class="inline-flex items-center gap-1.5 min-h-9 px-3 rounded-lg text-xs font-medium border border-green-200 bg-green-50 text-green-700 hover:bg-green-100 dark:bg-green-900/20 dark:border-green-800 dark:text-green-300 transition-colors"
                                >
                                    <flux:icon name="chat-bubble-left-ellipsis" class="size-3.5" />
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
                                    variant="filled"
                                    icon="inbox-arrow-down"
                                    wire:click="createDraftEntry({{ $first->supplier_id ? $first->supplier_id : 'null' }}, false)"
                                    wire:loading.attr="disabled"
                                    wire:target="createDraftEntry"
                                >
                                    <span wire:loading.remove wire:target="createDraftEntry">Gerar entrada</span>
                                    <span wire:loading wire:target="createDraftEntry">Gerando...</span>
                                </flux:button>
                            @endif
                        </div>

                        <div class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($items as $item)
                                @php $inputId = 'qty-'.md5($item->key); @endphp
                                <div class="grid grid-cols-[1fr_auto_auto] sm:grid-cols-[1fr_120px_120px_100px] items-center gap-3 px-4 py-3">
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
                                    <div>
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
                                    </div>
                                    <div class="text-xs text-neutral-600 dark:text-neutral-400 whitespace-nowrap">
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
                                variant="filled"
                                icon="inbox-arrow-down"
                                wire:click="createDraftEntry(null, true)"
                                wire:loading.attr="disabled"
                                wire:target="createDraftEntry"
                            >
                                <span wire:loading.remove wire:target="createDraftEntry">Gerar entrada</span>
                                <span wire:loading wire:target="createDraftEntry">Gerando...</span>
                            </flux:button>
                        @endif
                    </div>

                    <div class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($productItems as $item)
                            @php $prodInputId = 'qty-'.md5($item->key); @endphp
                            <div class="grid grid-cols-[1fr_auto_auto] sm:grid-cols-[1fr_120px_120px_100px] items-center gap-3 px-4 py-3">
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
                                <div>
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
                                </div>
                                <div class="text-xs text-neutral-600 dark:text-neutral-400">un</div>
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
                    @error('phoneInput') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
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

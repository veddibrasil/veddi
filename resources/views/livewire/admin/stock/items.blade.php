<div class="space-y-4">

    <x-admin.page-header title="Estoque" description="Insumos e embalagens, com saldo e mínimo por filial.">
        <x-slot:actions>
            @if ($canManage || ($canReceive && $branches->count() >= 2))
                <div class="flex flex-wrap items-center gap-2">
                    @if (($canManage || $canReceive) && $branches->count() >= 2)
                        <flux:button variant="ghost" icon="arrows-right-left" wire:click="openTransferModal">
                            Transferir entre filiais
                        </flux:button>
                    @endif
                    @if ($canManage)
                        <flux:button variant="ghost" icon="sparkles" wire:click="openStarterKits">
                            Usar lista pronta
                        </flux:button>
                        <flux:dropdown position="bottom" align="end">
                            <flux:button variant="ghost" icon="ellipsis-horizontal" aria-label="Mais ações de itens">
                                Mais ações
                            </flux:button>
                            <flux:menu>
                                <flux:menu.item icon="arrow-up-tray" x-on:click="$flux.modal('csv-import').show()">
                                    Importar CSV
                                </flux:menu.item>
                                <flux:menu.item icon="arrow-down-tray" wire:click="exportCsv">
                                    Exportar CSV
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                        <flux:button variant="primary" icon="plus" wire:click="openCreate" data-stock-new-btn>
                            Novo item
                        </flux:button>
                    @endif
                </div>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.stock-nav current="items" />

    @if ($setupStep !== null && $canManage)
        <div class="flex flex-wrap items-center justify-end gap-2">
            <flux:button variant="outline" icon="sparkles" wire:click="openStarterKits">
                Usar lista pronta
            </flux:button>
            <flux:button variant="primary" icon="plus" wire:click="openCreate" data-stock-new-btn>
                Novo item
            </flux:button>
        </div>
    @endif

    <x-admin.sales-suggestions context="stock" />

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    <x-admin.barcode-bar placeholder="Bipe ou digite o código de barras para buscar ou cadastrar..." />

    @if ($canManage && $totalActiveItems === 0 && ! $showArchived)
        <div class="bg-white border border-neutral-200 rounded-xl shadow-sm p-4 space-y-2 dark:bg-zinc-800 dark:border-zinc-700">
            <h2 class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Primeiros passos no Estoque Geral</h2>
            <ol class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2 text-xs text-neutral-600 dark:text-neutral-300">
                <li class="rounded-lg bg-neutral-50 dark:bg-zinc-900/50 p-2.5 flex flex-col justify-between gap-2">
                    <div>
                        <strong class="block text-neutral-800 dark:text-neutral-100">1. Cadastrar insumos</strong>
                        Importe uma lista pronta ou cadastre manualmente.
                    </div>
                    <button type="button" wire:click="openStarterKits" class="inline-flex min-h-8 items-center font-semibold text-brand-700 hover:underline dark:text-brand-300 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 rounded">
                        Usar lista pronta →
                    </button>
                </li>
                <li class="rounded-lg bg-neutral-50 dark:bg-zinc-900/50 p-2.5 flex flex-col justify-between gap-2">
                    <div>
                        <strong class="block text-neutral-800 dark:text-neutral-100">2. Saldo inicial</strong>
                        Lance uma entrada (XML NF-e) ou abra uma contagem.
                    </div>
                    <a href="{{ route('admin.stock.entries') }}" wire:navigate class="inline-flex min-h-8 items-center font-semibold text-brand-700 hover:underline dark:text-brand-300">
                        Ir para Entradas →
                    </a>
                </li>
                <li class="rounded-lg bg-neutral-50 dark:bg-zinc-900/50 p-2.5 flex flex-col justify-between gap-2">
                    <div>
                        <strong class="block text-neutral-800 dark:text-neutral-100">3. Fichas técnicas</strong>
                        Vincule insumos aos produtos na aba Fichas pendentes.
                    </div>
                    <a href="{{ route('admin.stock.coverage') }}" wire:navigate class="inline-flex min-h-8 items-center font-semibold text-brand-700 hover:underline dark:text-brand-300">
                        Abrir Fichas pendentes →
                    </a>
                </li>
                <li class="rounded-lg bg-neutral-50 dark:bg-zinc-900/50 p-2.5 flex flex-col justify-between gap-2">
                    <div>
                        <strong class="block text-neutral-800 dark:text-neutral-100">4. Mínimos e alertas</strong>
                        Defina estoque mínimo para gerar a lista de compras.
                    </div>
                    <a href="{{ route('admin.stock.shopping') }}" wire:navigate class="inline-flex min-h-8 items-center font-semibold text-brand-700 hover:underline dark:text-brand-300">
                        Ver Lista de compras →
                    </a>
                </li>
            </ol>
        </div>
    @endif

    @if ($unknownBarcode)
        <div role="alert" class="flex flex-wrap items-center justify-between gap-3 bg-yellow-50 border border-yellow-300 text-yellow-900 px-4 py-3 rounded-xl text-sm dark:bg-yellow-900/20 dark:border-yellow-700 dark:text-yellow-200">
            <div>
                Código <code class="font-mono font-semibold">{{ $unknownBarcode }}</code> não encontrado no cadastro de insumos.
            </div>
            <div class="flex items-center gap-2">
                @if ($canManage)
                    <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreateWithBarcode('{{ $unknownBarcode }}')">
                        Cadastrar com este código
                    </flux:button>
                @endif
                <flux:button size="sm" variant="ghost" wire:click="$set('unknownBarcode', null)">Dispensar</flux:button>
            </div>
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="items-filters-title">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 id="items-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar itens</h2>
                <p class="text-xs text-neutral-600 dark:text-neutral-400" aria-live="polite">
                    {{ $items->total() }} {{ $items->total() === 1 ? 'item encontrado' : 'itens encontrados' }}
                    @if ($showArchived) (arquivados) @endif
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                @if ($canManage && ($archivedCount > 0 || $showArchived))
                    <label for="items-show-archived" class="inline-flex items-center gap-2 text-xs font-medium text-neutral-700 dark:text-neutral-300 cursor-pointer">
                        <flux:checkbox wire:model.live="showArchived" id="items-show-archived" aria-label="Mostrar arquivados" />
                        <span>Mostrar arquivados ({{ $archivedCount }})</span>
                    </label>
                @endif
                @if ($hasFilters)
                    <flux:button wire:click="resetFilters" variant="ghost" size="sm" icon="x-mark">
                        Limpar filtros
                    </flux:button>
                @endif
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <flux:input
                wire:model.live.debounce.300ms="search"
                label="Buscar por nome"
                placeholder="Nome do insumo..."
                icon="magnifying-glass"
                clearable
            />
            <flux:select wire:model.live="kindFilter" label="Tipo">
                <flux:select.option value="">Todos os tipos</flux:select.option>
                @foreach ($kinds as $val => $label)
                    <flux:select.option value="{{ $val }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="supplierFilter" label="Fornecedor">
                <flux:select.option value="">Todos os fornecedores</flux:select.option>
                @foreach ($suppliers as $sup)
                    <flux:select.option value="{{ $sup->id }}">{{ $sup->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="branchFilter" label="Filial">
                <flux:select.option value="">Todas as filiais</flux:select.option>
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </section>

    {{-- Tabela --}}
    <div wire:loading.class="opacity-60 transition-opacity" wire:target="search,kindFilter,branchFilter,supplierFilter,showArchived,resetFilters" class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($items->isEmpty())
            <div class="text-center py-14 px-4 text-neutral-600 dark:text-neutral-400 space-y-3">
                <p class="text-sm">{{ $showArchived ? 'Nenhum item arquivado.' : 'Nenhum item encontrado.' }}</p>
                @if ($canManage && ! $hasFilters)
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Comece rápido importando um kit pronto para o seu segmento (embalagens, limpeza, hamburgueria, pizzaria...).</p>
                    <div class="flex flex-wrap justify-center gap-2 pt-1">
                        <flux:button size="sm" variant="primary" icon="sparkles" wire:click="openStarterKits">
                            Começar com lista pronta
                        </flux:button>
                        <flux:button size="sm" variant="ghost" icon="plus" wire:click="openCreate">
                            Cadastrar manualmente
                        </flux:button>
                    </div>
                @endif
            </div>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th scope="col" class="px-4 py-2.5 text-left">Item</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Tipo</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Unidade</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Saldo</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Fornecedor</th>
                        @if ($canManage || $canViewMovements)
                            <th scope="col" class="px-4 py-2.5 text-right">Ações</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($items as $item)
                        @php
                            $pivots = $item->branchPivots;
                            $totalQty = $pivots->sum('quantity');
                            $hasNegative = $pivots->some(fn($p) => $p->quantity < 0);
                        @endphp
                        <tr id="stock-item-row-{{ $item->id }}" wire:key="stock-item-{{ $item->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Item" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">
                                <div>{{ $item->name }}</div>
                                <div class="flex flex-wrap items-center gap-1.5 mt-0.5">
                                    @if (! $item->active)
                                        <flux:badge size="sm" color="zinc">Inativo</flux:badge>
                                    @endif
                                    @if ($item->barcode)
                                        <span class="text-xs font-mono text-neutral-500 dark:text-neutral-400">{{ $item->barcode }}</span>
                                    @endif
                                    @php
                                        $locations = $pivots->pluck('location')->filter()->unique();
                                        $hasAutoPause = $pivots->contains(fn ($p) => (bool) $p->pause_products_when_empty);
                                    @endphp
                                    @foreach ($locations as $loc)
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[11px] bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">{{ $loc }}</span>
                                    @endforeach
                                    @if ($hasAutoPause)
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[11px] bg-yellow-100 text-yellow-900 dark:bg-yellow-900/30 dark:text-yellow-300" title="Pausa produtos automaticamente quando zerar">Auto-pausa</span>
                                    @endif
                                </div>
                            </td>
                            <td data-label="Tipo" class="px-4 py-3 text-sm text-neutral-600 dark:text-neutral-400">
                                {{ $kinds[$item->kind] ?? $item->kind }}
                            </td>
                            <td data-label="Unidade" class="px-4 py-3 text-sm text-neutral-600 dark:text-neutral-400">
                                {{ $item->unit }}
                                @if ($item->purchase_unit_name)
                                    <span class="text-xs text-neutral-500 dark:text-neutral-400">({{ \App\Support\StockUnit::format((float) $item->purchase_unit_factor, $item->unit) }}/{{ $item->purchase_unit_name }})</span>
                                @endif
                            </td>
                            <td data-label="Saldo" class="px-4 py-3 text-sm font-mono {{ $hasNegative ? 'text-red-600 dark:text-red-400 font-semibold' : 'text-neutral-800 dark:text-neutral-100' }}">
                                @if ($branchFilter)
                                    @php $singlePivot = $pivots->first(); @endphp
                                    {{ \App\Support\StockUnit::format((float) ($singlePivot?->quantity ?? 0), $item->unit) }}
                                    @if ($hasNegative)
                                        <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-sans font-semibold bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300">Negativo</span>
                                    @endif
                                    @if ($singlePivot && ($singlePivot->min_quantity !== null || $singlePivot->par_quantity !== null))
                                        <div class="text-[11px] font-sans text-neutral-500 dark:text-neutral-400">
                                            @if ($singlePivot->min_quantity !== null) Mín: {{ \App\Support\StockUnit::format((float) $singlePivot->min_quantity, $item->unit) }} @endif
                                            @if ($singlePivot->par_quantity !== null) · Ideal: {{ \App\Support\StockUnit::format((float) $singlePivot->par_quantity, $item->unit) }} @endif
                                        </div>
                                    @endif
                                @else
                                    {{ \App\Support\StockUnit::format((float) $totalQty, $item->unit) }}
                                    @if ($hasNegative)
                                        <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-sans font-semibold bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300">Negativo</span>
                                    @endif
                                    @if ($pivots->count() > 1)
                                        <span class="text-xs font-sans text-neutral-500 dark:text-neutral-400">({{ $pivots->count() }} filiais)</span>
                                    @endif
                                @endif
                            </td>
                            <td data-label="Fornecedor" class="px-4 py-3 text-sm text-neutral-600 dark:text-neutral-400">
                                {{ $item->defaultSupplier?->name ?? '—' }}
                            </td>
                            @if ($canManage || $canViewMovements)
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <div class="flex items-center justify-end gap-1 flex-wrap">
                                        @if ($item->trashed())
                                            @if ($canManage)
                                                <flux:button size="sm" variant="primary" wire:click="restore({{ $item->id }})" wire:loading.attr="disabled">
                                                    Restaurar
                                                </flux:button>
                                            @endif
                                        @else
                                            @if ($canManage)
                                                <x-admin.row-action icon="pencil-square" tip="Editar" aria-label="Editar {{ $item->name }}" wire:click="edit({{ $item->id }})" />
                                                <x-admin.row-menu label="Mais ações de {{ $item->name }}">
                                                    @if ($canViewMovements)
                                                        <flux:menu.item icon="queue-list" :href="route('admin.stock.movements', ['item' => $item->id])" wire:navigate>Extrato</flux:menu.item>
                                                    @endif
                                                    <flux:menu.item icon="adjustments-horizontal" wire:click="openBranchConfig({{ $item->id }})">Mínimo e local</flux:menu.item>
                                                    <flux:menu.item icon="trash" variant="danger"
                                                        wire:click="archive({{ $item->id }})"
                                                        wire:confirm="Arquivar ou remover “{{ $item->name }}”?"
                                                        data-confirm-title="Remover insumo?"
                                                        data-confirm-action="Remover"
                                                        data-confirm-variant="danger">Remover</flux:menu.item>
                                                </x-admin.row-menu>
                                            @elseif ($canViewMovements)
                                                <x-admin.row-action icon="queue-list" tip="Extrato" aria-label="Extrato de {{ $item->name }}" :href="route('admin.stock.movements', ['item' => $item->id])" wire:navigate />
                                            @endif
                                        @endif
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($items->hasPages())
                <div class="px-4 py-3 border-t dark:border-zinc-700">
                    {{ $items->links() }}
                </div>
            @endif
        @endif
    </div>

    {{-- Modal: formulário de item --}}
    @if ($canManage)
        <flux:modal name="item-form" class="w-full max-w-lg">
            <div
                x-data="{ savedAnother: false }"
                x-on:item-saved-another.window="savedAnother = true; $nextTick(() => { document.getElementById('item-form-barcode')?.focus(); }); setTimeout(() => savedAnother = false, 2500)"
                x-enter-next="$wire.save()"
                class="space-y-4"
            >
                <div>
                    <flux:heading size="lg">{{ $editingId ? 'Editar item' : 'Novo item' }}</flux:heading>
                    <flux:subheading class="mt-1">Cadastre insumos, embalagens e materiais usados nas fichas técnicas e entradas.</flux:subheading>
                </div>

                <div x-show="savedAnother" x-cloak role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-800 dark:border-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">
                    Item salvo! Pronto para cadastrar o próximo.
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 max-h-[60dvh] overflow-y-auto pr-1">
                    <div class="sm:col-span-2">
                        <label for="item-form-barcode" class="block text-sm font-medium text-neutral-800 dark:text-neutral-200 mb-1.5">
                            Código de barras <span class="text-xs font-normal text-neutral-500 dark:text-neutral-400">(opcional — preenche nome e unidade se encontrado)</span>
                        </label>
                        <div class="flex items-center gap-1.5">
                            <div class="flex-1">
                                <flux:input id="item-form-barcode" wire:model="form_barcode" data-modal-barcode-target placeholder="Bipe ou digite EAN-13, EAN-8..." />
                            </div>
                            <button
                                type="button"
                                x-on:click="window.dispatchEvent(new CustomEvent('open-stock-camera', { detail: { continuous: false } }))"
                                class="inline-flex items-center justify-center min-h-10 min-w-10 rounded-lg border border-neutral-200 text-neutral-600 hover:bg-neutral-100 dark:border-zinc-600 dark:text-neutral-300 dark:hover:bg-zinc-700"
                                aria-label="Ler código de barras pela câmera"
                                title="Ler pela câmera"
                            >
                                <flux:icon name="camera" class="size-4" />
                            </button>
                            @if ($gtinLookupEnabled)
                                <button
                                    type="button"
                                    wire:click="lookupGtin"
                                    wire:loading.attr="disabled"
                                    wire:target="lookupGtin"
                                    class="inline-flex items-center justify-center min-h-10 px-3 rounded-lg border border-neutral-200 text-xs font-medium text-neutral-700 hover:bg-brand-50 hover:border-brand-300 dark:border-zinc-600 dark:text-neutral-200 dark:hover:bg-zinc-700"
                                    title="Preencher nome e unidade pelo GTIN/EAN"
                                    aria-label="Preencher pelo código GTIN"
                                >
                                    <span wire:loading.remove wire:target="lookupGtin">Buscar</span>
                                    <span wire:loading wire:target="lookupGtin">...</span>
                                </button>
                            @endif
                        </div>
                        @if ($gtinFeedback)
                            <p class="text-xs text-amber-700 dark:text-amber-300 mt-1">{{ $gtinFeedback }}</p>
                        @endif
                        @error('form_barcode') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <flux:input wire:model="form_name" label="Nome *" placeholder="Ex: Farinha de trigo" />
                    </div>
                    <div>
                        <flux:select wire:model="form_kind" label="Tipo *">
                            <flux:select.option value="ingredient">Ingrediente</flux:select.option>
                            <flux:select.option value="packaging">Embalagem</flux:select.option>
                            <flux:select.option value="cleaning">Limpeza</flux:select.option>
                            <flux:select.option value="disposable">Descartável</flux:select.option>
                            <flux:select.option value="other">Outro</flux:select.option>
                        </flux:select>
                    </div>
                    <div>
                        <flux:select wire:model.live="form_unit" label="Unidade base *">
                            <flux:select.option value="un">un (unidade)</flux:select.option>
                            <flux:select.option value="g">g (gramas)</flux:select.option>
                            <flux:select.option value="ml">ml (mililitros)</flux:select.option>
                        </flux:select>
                        @if ($editingId)
                            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-1">Não pode ser alterada após o primeiro movimento.</p>
                        @endif
                    </div>
                    <div class="sm:col-span-2">
                        <span class="block text-xs font-medium text-neutral-500 dark:text-neutral-400 mb-1.5">Atalhos de unidade de compra ({{ $form_unit }})</span>
                        <div class="flex flex-wrap gap-1.5">
                            @foreach (($purchasePresets[$form_unit] ?? []) as $preset)
                                <button
                                    type="button"
                                    wire:click="applyPurchasePreset('{{ $preset['name'] }}', '{{ $preset['factor'] }}')"
                                    class="px-2.5 py-1 rounded-full text-xs font-medium border border-neutral-200 bg-neutral-50 text-neutral-700 hover:bg-brand-50 hover:border-brand-300 hover:text-brand-800 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-200 dark:hover:bg-brand-900/30 transition-colors"
                                >
                                    {{ $preset['label'] }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                    <div>
                        <flux:input wire:model="form_purchase_unit_name" label="Unidade de compra" placeholder="Ex: pacote, caixa" />
                    </div>
                    <div>
                        <flux:input wire:model="form_purchase_unit_factor" label="Fator (und. base por compra)" type="number" step="0.001" min="0.001" />
                    </div>
                    <div class="sm:col-span-2">
                        <div class="flex items-center justify-between gap-2 mb-1.5">
                            <label for="item-form-supplier" class="text-sm font-medium text-neutral-800 dark:text-neutral-200">Fornecedor padrão</label>
                            @if ($canManageSuppliers)
                                <button
                                    type="button"
                                    wire:click="toggleInlineSupplierForm"
                                    class="text-xs font-medium text-brand-600 hover:text-brand-700 hover:underline dark:text-brand-400"
                                >
                                    {{ $showInlineSupplierForm ? 'Fechar cadastro rápido' : 'Novo fornecedor' }}
                                </button>
                            @endif
                        </div>
                        <flux:select id="item-form-supplier" aria-label="Fornecedor padrão" wire:model="form_supplier_id">
                            <flux:select.option value="">— Nenhum —</flux:select.option>
                            @foreach ($suppliers as $sup)
                                <flux:select.option value="{{ $sup->id }}">{{ $sup->name }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($showInlineSupplierForm && $canManageSuppliers)
                            <div x-reveal x-enter-next="$wire.saveInlineSupplier()" class="mt-2.5 rounded-xl border border-amber-200 bg-amber-50/50 dark:bg-zinc-900/50 dark:border-amber-800/50 p-3 space-y-2.5">
                                <p class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Cadastrar fornecedor rápido</p>
                                <div class="flex items-center gap-1.5">
                                    <div class="flex-1">
                                        <flux:input size="sm" wire:model="quickSupplierDocument" aria-label="CNPJ ou CPF do fornecedor" placeholder="CNPJ / CPF (opcional)" />
                                    </div>
                                    <flux:button type="button" size="xs" variant="ghost" wire:click="lookupQuickSupplierCnpj" wire:loading.attr="disabled" wire:target="lookupQuickSupplierCnpj">
                                        Buscar CNPJ
                                    </flux:button>
                                </div>
                                @if ($quickSupplierCnpjFeedback)
                                    <p class="text-[11px] text-amber-700 dark:text-amber-300">{{ $quickSupplierCnpjFeedback }}</p>
                                @endif
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                    <div>
                                        <flux:input size="sm" wire:model="quickSupplierName" aria-label="Nome do fornecedor" placeholder="Nome do fornecedor *" />
                                        @error('quickSupplierName') <p class="text-[11px] text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                    </div>
                                    <flux:input size="sm" wire:model="quickSupplierPhone" aria-label="WhatsApp do fornecedor" placeholder="WhatsApp (opcional)" />
                                </div>
                                <div class="flex justify-end gap-2">
                                    <flux:button type="button" size="xs" variant="ghost" wire:click="toggleInlineSupplierForm">Cancelar</flux:button>
                                    <flux:button type="button" size="xs" variant="primary" wire:click="saveInlineSupplier" wire:loading.attr="disabled" wire:target="saveInlineSupplier">
                                        Salvar fornecedor
                                    </flux:button>
                                </div>
                            </div>
                        @endif
                    </div>
                    <div class="sm:col-span-2">
                        <details class="rounded-lg border border-neutral-200 dark:border-zinc-700 p-3" @if (count($form_extra_barcodes) > 0) open @endif>
                            <summary class="cursor-pointer text-xs font-medium text-neutral-600 dark:text-neutral-300 select-none">
                                Códigos adicionais (caixa / fardo) {{ count($form_extra_barcodes) > 0 ? '('.count($form_extra_barcodes).')' : '' }}
                            </summary>
                            <div class="mt-3 space-y-2.5">
                                @foreach ($form_extra_barcodes as $idx => $extra)
                                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-start" wire:key="extra-bc-{{ $idx }}">
                                        <div class="sm:col-span-5">
                                            <flux:input size="sm" wire:model="form_extra_barcodes.{{ $idx }}.barcode" aria-label="Código adicional {{ $idx + 1 }}" placeholder="Código (ITF-14/EAN)" />
                                            @error("form_extra_barcodes.{$idx}.barcode")
                                                <p class="text-[11px] text-red-500 mt-0.5">{{ $message }}</p>
                                            @enderror
                                        </div>
                                        <div class="sm:col-span-3">
                                            <flux:input size="sm" wire:model="form_extra_barcodes.{{ $idx }}.unit_label" aria-label="Unidade do código adicional {{ $idx + 1 }}" placeholder="Ex: Caixa 12" />
                                        </div>
                                        <div class="sm:col-span-3">
                                            <flux:input size="sm" type="number" step="0.001" min="0.001" wire:model="form_extra_barcodes.{{ $idx }}.factor_override" aria-label="Fator do código adicional {{ $idx + 1 }}" placeholder="Fator" />
                                        </div>
                                        <div class="sm:col-span-1 flex justify-end">
                                            <flux:button size="xs" variant="ghost" icon="x-mark" aria-label="Remover código adicional" wire:click="removeExtraBarcode({{ $idx }})" wire:loading.attr="disabled" wire:target="removeExtraBarcode({{ $idx }})" />
                                        </div>
                                    </div>
                                @endforeach
                                <flux:button size="xs" variant="ghost" icon="plus" wire:click="addExtraBarcode">
                                    Adicionar código de caixa/fardo
                                </flux:button>
                            </div>
                        </details>
                    </div>
                    @if (config('stock.fefo_enabled', true))
                        <div class="sm:col-span-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" x-data>
                            <div class="flex items-start gap-2">
                                <flux:checkbox wire:model.live="form_track_expiration" id="form_track_expiration" aria-label="Controlar validade e lote" />
                                <label for="form_track_expiration" class="cursor-pointer text-sm">
                                    <span class="font-medium text-neutral-800 dark:text-neutral-100">Controlar validade e lote</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Cada entrada passa a pedir lote e validade; o consumo sai primeiro do lote que vence antes (FEFO) e o sistema avisa quando um lote estiver vencendo.</span>
                                </label>
                            </div>
                            @if ($form_track_expiration)
                                <div class="mt-3 max-w-[14rem]">
                                    <flux:input type="number" min="1" max="365" size="sm" label="Avisar quantos dias antes" wire:model="form_expiration_alert_days" />
                                </div>
                            @endif
                        </div>
                    @endif
                    <div class="flex items-center gap-2 sm:col-span-2">
                        <flux:checkbox wire:model="form_active" id="form_active" aria-label="Ativo" />
                        <label for="form_active" class="text-sm text-neutral-600 dark:text-neutral-300 cursor-pointer">Ativo</label>
                    </div>
                </div>

                <div class="flex flex-wrap justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancelar</flux:button>
                    </flux:modal.close>
                    @if (! $editingId)
                        <flux:button variant="ghost" wire:click="saveAndCreateAnother" wire:loading.attr="disabled" wire:target="save,saveAndCreateAnother">
                            Salvar e criar outro
                        </flux:button>
                    @endif
                    <flux:button variant="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save,saveAndCreateAnother">
                        <span wire:loading.remove wire:target="save">Salvar item</span>
                        <span wire:loading wire:target="save">Salvando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- Modal: configuração por filial --}}
        <flux:modal name="branch-config" class="w-full max-w-2xl">
            <div x-enter-next="$wire.saveBranchConfig()" class="space-y-5">
                <div>
                    <flux:heading size="lg">Configurar por filial — {{ $configItemName }}</flux:heading>
                    <flux:subheading class="mt-1">
                        Defina estoque mínimo, estoque ideal (para a lista de compras), local físico (para contagem) e pausa automática. Valores em {{ $configItemUnit }}.
                    </flux:subheading>
                </div>

                <div class="space-y-4 max-h-[60vh] overflow-y-auto pr-1">
                    @foreach ($branchConfigs as $bId => $cfg)
                        <div class="border rounded-xl p-4 space-y-3 bg-neutral-50/70 dark:bg-zinc-900/40 dark:border-zinc-700" wire:key="branch-cfg-{{ $bId }}">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-semibold text-sm text-neutral-800 dark:text-neutral-100">{{ $cfg['branch_name'] }}</span>
                                <span class="text-xs font-mono text-neutral-500 dark:text-neutral-400">Saldo atual: {{ \App\Support\StockUnit::format((float) $cfg['quantity'], $configItemUnit) }}</span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <div>
                                    <flux:input
                                        wire:model="branchConfigs.{{ $bId }}.min_quantity"
                                        label="Mínimo ({{ $configItemUnit }})"
                                        type="number" step="0.001" min="0"
                                        placeholder="Ex: 500"
                                    />
                                </div>
                                <div>
                                    <flux:input
                                        wire:model="branchConfigs.{{ $bId }}.par_quantity"
                                        label="Ideal ({{ $configItemUnit }})"
                                        type="number" step="0.001" min="0"
                                        placeholder="Ex: 2000"
                                    />
                                </div>
                                <div>
                                    <flux:input
                                        wire:model="branchConfigs.{{ $bId }}.location"
                                        label="Local físico"
                                        placeholder="Ex: Freezer, Estoque seco"
                                    />
                                </div>
                            </div>

                            <div class="flex flex-wrap gap-1">
                                @foreach ($locationSuggestions as $locChip)
                                    <button
                                        type="button"
                                        wire:click="$set('branchConfigs.{{ $bId }}.location', '{{ addslashes($locChip) }}')"
                                        class="px-2 py-0.5 rounded-full text-[11px] border border-neutral-200 bg-white text-neutral-600 hover:bg-brand-50 hover:border-brand-300 dark:bg-zinc-800 dark:border-zinc-600 dark:text-neutral-300"
                                    >
                                        {{ $locChip }}
                                    </button>
                                @endforeach
                            </div>

                            <div class="flex items-center gap-2 pt-1">
                                <flux:checkbox wire:model="branchConfigs.{{ $bId }}.pause_products_when_empty" id="pause-{{ $bId }}" aria-label="Pausar produtos que usam este item quando o saldo zerar" />
                                <label for="pause-{{ $bId }}" class="text-sm text-neutral-600 dark:text-neutral-300 cursor-pointer">
                                    Pausar produtos que usam este item quando o saldo zerar
                                </label>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancelar</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="saveBranchConfig" wire:loading.attr="disabled" wire:target="saveBranchConfig">
                        <span wire:loading.remove wire:target="saveBranchConfig">Salvar configurações</span>
                        <span wire:loading wire:target="saveBranchConfig">Salvando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- Modal: starter kits por segmento --}}
        <flux:modal name="starter-kits" class="w-full max-w-2xl">
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">Começar com lista pronta</flux:heading>
                    <flux:subheading class="mt-1">
                        Escolha um kit do seu segmento e desmarque o que não usa. Itens que você já cadastrou não serão duplicados.
                    </flux:subheading>
                </div>

                <div class="flex flex-wrap gap-1.5">
                    @foreach ($starterKits as $kitKey => $kit)
                        <button
                            type="button"
                            wire:click="selectKit('{{ $kitKey }}')"
                            aria-pressed="{{ $selectedKit === $kitKey ? 'true' : 'false' }}"
                            class="px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors {{ $selectedKit === $kitKey
                                ? 'bg-brand-500 border-brand-500 text-white'
                                : 'border-neutral-200 bg-neutral-50 text-neutral-700 hover:bg-brand-50 dark:bg-zinc-800 dark:border-zinc-700 dark:text-neutral-200' }}"
                        >
                            {{ $kit['label'] }}
                        </button>
                    @endforeach
                </div>

                @php $activeKit = $starterKits[$selectedKit] ?? null; @endphp
                @if ($activeKit)
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $activeKit['description'] }}</p>

                    <div class="max-h-72 overflow-y-auto border rounded-xl divide-y dark:border-zinc-700 dark:divide-zinc-700">
                        @foreach ($activeKit['items'] as $kitItem)
                            <label wire:key="kit-item-{{ $selectedKit }}-{{ $kitItem['key'] }}" class="flex items-center justify-between gap-3 px-3 py-2 text-sm hover:bg-neutral-50 dark:hover:bg-zinc-700/40 cursor-pointer">
                                <div class="flex items-center gap-2.5">
                                    <input
                                        type="checkbox"
                                        wire:model="selectedKitItems"
                                        value="{{ $kitItem['key'] }}"
                                        class="rounded border-neutral-300 text-brand-600 focus:ring-brand-500"
                                    />
                                    <div>
                                        <span class="font-medium text-neutral-800 dark:text-neutral-100">{{ $kitItem['name'] }}</span>
                                        <span class="text-xs text-neutral-500 dark:text-neutral-400 ml-1">· {{ $kitItem['location'] }}</span>
                                    </div>
                                </div>
                                <span class="text-xs text-neutral-500 dark:text-neutral-400 whitespace-nowrap">
                                    {{ $kitItem['unit'] }} ({{ $kitItem['purchase_unit_factor'] }} {{ $kitItem['unit'] }}/{{ $kitItem['purchase_unit_name'] }})
                                </span>
                            </label>
                        @endforeach
                    </div>

                    @if ($selectedKit === 'delivery_packaging')
                        <div class="flex items-center gap-2">
                            <flux:checkbox wire:model="createKitPackagingRules" id="kit-packaging-rules" aria-label="Criar regras automáticas de embalagem por pedido delivery" />
                            <label for="kit-packaging-rules" class="text-sm text-neutral-700 dark:text-neutral-300 cursor-pointer">
                                Criar regras automáticas de embalagem por pedido delivery (1 sacola + 2 guardanapos)
                            </label>
                        </div>
                    @endif
                @endif

                <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancelar</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="installSelectedKit" wire:loading.attr="disabled" wire:target="installSelectedKit">
                        <span wire:loading.remove wire:target="installSelectedKit">Importar itens selecionados</span>
                        <span wire:loading wire:target="installSelectedKit">Importando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- Modal: importar CSV --}}
        <flux:modal name="csv-import" class="w-full max-w-md">
            <div class="space-y-5">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading size="lg">Importar itens via CSV</flux:heading>
                        <flux:subheading class="mt-1">
                            Colunas esperadas: <code class="text-xs bg-neutral-100 dark:bg-zinc-700 px-1 rounded">nome, tipo, unidade, unidade_compra, fator_compra, fornecedor</code>.
                            Máx. 500 linhas e 1 MB.
                        </flux:subheading>
                    </div>
                    <flux:button size="xs" variant="outline" icon="arrow-down-tray" wire:click="downloadCsvTemplate" wire:loading.attr="disabled" wire:target="downloadCsvTemplate">
                        Modelo CSV
                    </flux:button>
                </div>

                @if ($csvError)
                    <div role="alert" class="bg-red-50 border border-red-200 text-red-700 px-3 py-2 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
                        {{ $csvError }}
                    </div>
                @endif
                @if ($csvSuccess)
                    <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-3 py-2 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
                        {{ $csvSuccess }}
                    </div>
                @endif
                @if (! empty($csvSkippedRows))
                    <details class="rounded-lg border border-amber-200 bg-amber-50/70 p-2.5 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" open>
                        <summary class="cursor-pointer font-semibold">Linhas ignoradas ({{ count($csvSkippedRows) }})</summary>
                        <ul class="mt-1.5 max-h-32 overflow-y-auto space-y-1 pl-4 list-disc">
                            @foreach ($csvSkippedRows as $sr)
                                <li>Linha {{ $sr['line'] }}: {{ $sr['reason'] }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif

                <div>
                    <label for="csv-upload-input" class="block text-sm font-medium text-neutral-800 dark:text-neutral-200 mb-1.5">Arquivo CSV *</label>
                    <input id="csv-upload-input" type="file" wire:model="csvFile" accept=".csv,.txt"
                        class="block w-full text-sm text-neutral-700 dark:text-neutral-200 file:mr-3 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-medium file:bg-neutral-100 file:text-neutral-700 dark:file:bg-zinc-700 dark:file:text-neutral-200 hover:file:bg-neutral-200 dark:hover:file:bg-zinc-600" />
                    @error('csvFile') <p role="alert" class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Fechar</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="importCsv" wire:loading.attr="disabled" wire:target="importCsv,csvFile">
                        <span wire:loading.remove wire:target="importCsv,csvFile">Importar</span>
                        <span wire:loading wire:target="importCsv,csvFile">Importando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif

    @if (($canManage || $canReceive) && $branches->count() >= 2)
        <flux:modal name="transfer-stock" class="w-full max-w-lg">
            <div x-enter-next class="space-y-4">
                <div>
                    <flux:heading size="lg">Transferir insumos entre filiais</flux:heading>
                    <flux:subheading class="mt-1">
                        Dá baixa na filial de origem e entrada na filial de destino mantendo o custo médio.
                    </flux:subheading>
                </div>

                <div class="space-y-3 max-h-[60dvh] overflow-y-auto pr-1">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <flux:select wire:model="transferFromBranchId" label="Filial de origem *">
                            @foreach ($branches as $branch)
                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model="transferToBranchId" label="Filial de destino *">
                            @foreach ($branches as $branch)
                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    <div class="space-y-2">
                        <p class="text-sm font-medium text-neutral-800 dark:text-neutral-200">Insumos a transferir *</p>
                        @foreach ($transferLines as $tIdx => $tLine)
                            <div wire:key="transfer-line-{{ $tIdx }}" class="grid grid-cols-1 sm:grid-cols-[1fr_7.5rem_auto] gap-2 items-start">
                                <div>
                                    <flux:select wire:model="transferLines.{{ $tIdx }}.stock_item_id" aria-label="Insumo {{ $tIdx + 1 }}">
                                        <flux:select.option value="">Selecione...</flux:select.option>
                                        @foreach ($transferItems as $ti)
                                            <flux:select.option value="{{ $ti->id }}">{{ $ti->name }} ({{ $ti->unit }})</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    @error("transferLines.{$tIdx}.stock_item_id") <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <flux:input wire:model="transferLines.{{ $tIdx }}.quantity" aria-label="Quantidade {{ $tIdx + 1 }}" type="number" step="0.001" min="0.001" placeholder="Qtd base" />
                                    @error("transferLines.{$tIdx}.quantity") <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                </div>
                                <flux:button type="button" size="sm" variant="ghost" icon="x-mark" aria-label="Remover linha {{ $tIdx + 1 }}" wire:click="removeTransferLine({{ $tIdx }})" :disabled="count($transferLines) < 2" />
                            </div>
                        @endforeach
                        <flux:button type="button" size="xs" variant="ghost" icon="plus" wire:click="addTransferLine">
                            Adicionar outro insumo
                        </flux:button>
                    </div>

                    <flux:input wire:model="transferNotes" label="Observações (opcional)" placeholder="Ex: Reposição de emergência" />
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancelar</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="executeTransfer" wire:loading.attr="disabled" wire:target="executeTransfer">
                        <span wire:loading.remove wire:target="executeTransfer">Confirmar transferência</span>
                        <span wire:loading wire:target="executeTransfer">Transferindo...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>

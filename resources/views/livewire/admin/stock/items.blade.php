<div class="space-y-4">
    <x-admin.stock-nav current="items" />

    <x-admin.sales-suggestions context="stock" />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Itens de Estoque</h1>
        @if ($canManage)
            <div class="flex flex-wrap items-center gap-2">
                <flux:button wire:click="exportCsv" size="sm" variant="ghost" icon="arrow-down-tray">
                    Exportar CSV
                </flux:button>
                <flux:button size="sm" variant="ghost" icon="arrow-up-tray" x-on:click="$flux.modal('csv-import').show()">
                    Importar CSV
                </flux:button>
                <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreate">
                    Novo item
                </flux:button>
            </div>
        @endif
    </div>

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="items-filters-title">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 id="items-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar itens</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $items->total() }} {{ $items->total() === 1 ? 'item encontrado' : 'itens encontrados' }}
                </p>
            </div>
            @if ($hasFilters)
                <flux:button wire:click="resetFilters" variant="ghost" size="sm" icon="x-mark">
                    Limpar filtros
                </flux:button>
            @endif
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <flux:input
                wire:model.live.debounce.300ms="search"
                label="Buscar"
                placeholder="Nome do item..."
                icon="magnifying-glass"
                clearable
            />
            <flux:select wire:model.live="kindFilter" label="Tipo">
                <flux:select.option value="">Todos os tipos</flux:select.option>
                @foreach ($kinds as $val => $label)
                    <flux:select.option value="{{ $val }}">{{ $label }}</flux:select.option>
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
    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($items->isEmpty())
            <div class="text-center py-16 text-neutral-400 dark:text-neutral-500">
                <p class="text-sm">Nenhum item encontrado.</p>
            </div>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2.5 text-left">Item</th>
                        <th class="px-4 py-2.5 text-left">Tipo</th>
                        <th class="px-4 py-2.5 text-left">Unidade</th>
                        <th class="px-4 py-2.5 text-left">Saldo</th>
                        <th class="px-4 py-2.5 text-left">Fornecedor</th>
                        @if ($canManage || $canViewMovements)
                            <th class="px-4 py-2.5 text-right">Ações</th>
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
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Item" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">
                                {{ $item->name }}
                                @if (! $item->active)
                                    <flux:badge size="sm" color="zinc">Inativo</flux:badge>
                                @endif
                            </td>
                            <td data-label="Tipo" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $kinds[$item->kind] ?? $item->kind }}
                            </td>
                            <td data-label="Unidade" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $item->unit }}
                                @if ($item->purchase_unit_name)
                                    <span class="text-xs text-neutral-400">({{ $item->purchase_unit_factor }} {{ $item->unit }}/{{ $item->purchase_unit_name }})</span>
                                @endif
                            </td>
                            <td data-label="Saldo" class="px-4 py-3 text-sm font-mono {{ $hasNegative ? 'text-red-600 dark:text-red-400 font-semibold' : 'text-neutral-800 dark:text-neutral-100' }}">
                                @if ($branchFilter)
                                    {{ $pivots->first()?->quantity ?? 0 }} {{ $item->unit }}
                                @else
                                    {{ $totalQty }} {{ $item->unit }}
                                    @if ($pivots->count() > 1)
                                        <span class="text-xs text-neutral-400">({{ $pivots->count() }} filiais)</span>
                                    @endif
                                @endif
                            </td>
                            <td data-label="Fornecedor" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $item->defaultSupplier?->name ?? '—' }}
                            </td>
                            @if ($canManage || $canViewMovements)
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <div class="flex items-center justify-end gap-1">
                                        @if ($canViewMovements)
                                            <flux:button size="sm" variant="ghost" :href="route('admin.stock.movements', ['item' => $item->id])" wire:navigate>
                                                Extrato
                                            </flux:button>
                                        @endif
                                        @if ($canManage)
                                            <flux:button size="sm" variant="ghost" wire:click="edit({{ $item->id }})">
                                                Editar
                                            </flux:button>
                                            <flux:button size="sm" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                                wire:click="archive({{ $item->id }})"
                                                wire:confirm="Arquivar ou remover '{{ addslashes($item->name) }}'?">
                                                Remover
                                            </flux:button>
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
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ $editingId ? 'Editar item' : 'Novo item' }}</flux:heading>
                    <flux:subheading class="mt-1">Cadastre insumos, embalagens e materiais usados nas fichas técnicas e entradas.</flux:subheading>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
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
                        <flux:select wire:model="form_unit" label="Unidade base *">
                            <flux:select.option value="un">un (unidade)</flux:select.option>
                            <flux:select.option value="g">g (gramas)</flux:select.option>
                            <flux:select.option value="ml">ml (mililitros)</flux:select.option>
                        </flux:select>
                        @if ($editingId)
                            <p class="text-xs text-neutral-400 mt-1">Não pode ser alterada após o primeiro movimento.</p>
                        @endif
                    </div>
                    <div>
                        <flux:input wire:model="form_purchase_unit_name" label="Unidade de compra" placeholder="Ex: pacote, caixa" />
                    </div>
                    <div>
                        <flux:input wire:model="form_purchase_unit_factor" label="Fator (und. base por compra)" type="number" step="0.001" min="0.001" />
                    </div>
                    <div>
                        <flux:input wire:model="form_barcode" label="Código de barras" />
                    </div>
                    <div>
                        <flux:select wire:model="form_supplier_id" label="Fornecedor padrão">
                            <flux:select.option value="">— Nenhum —</flux:select.option>
                            @foreach ($suppliers as $sup)
                                <flux:select.option value="{{ $sup->id }}">{{ $sup->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <div class="flex items-center gap-2 sm:col-span-2">
                        <flux:checkbox wire:model="form_active" id="form_active" />
                        <label for="form_active" class="text-sm text-neutral-600 dark:text-neutral-300 cursor-pointer">Ativo</label>
                    </div>
                </div>

                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancelar</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">Salvar</span>
                        <span wire:loading wire:target="save">Salvando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- Modal: importar CSV --}}
        <flux:modal name="csv-import" class="w-full max-w-md">
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">Importar itens via CSV</flux:heading>
                    <flux:subheading class="mt-1">
                        Colunas esperadas: <code class="text-xs bg-neutral-100 dark:bg-zinc-700 px-1 rounded">nome, tipo, unidade, unidade_compra, fator_compra, fornecedor</code>.
                        Máx. 500 linhas e 1 MB.
                    </flux:subheading>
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

                <div>
                    <flux:label class="block mb-1.5">Arquivo CSV *</flux:label>
                    <input type="file" wire:model="csvFile" accept=".csv,.txt"
                        class="block w-full text-sm text-neutral-700 dark:text-neutral-200 file:mr-3 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-medium file:bg-neutral-100 file:text-neutral-700 dark:file:bg-zinc-700 dark:file:text-neutral-200 hover:file:bg-neutral-200 dark:hover:file:bg-zinc-600" />
                    @error('csvFile') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Fechar</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="importCsv" wire:loading.attr="disabled" wire:target="importCsv">
                        <span wire:loading.remove wire:target="importCsv">Importar</span>
                        <span wire:loading wire:target="importCsv">Importando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>

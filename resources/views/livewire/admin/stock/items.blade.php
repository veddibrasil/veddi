<div class="space-y-4"
    x-data="{}"
    x-init="
        $watch(() => $wire.editingId !== undefined, () => {});
    ">
    <x-admin.sales-suggestions context="stock" />

    <div class="flex items-center justify-between">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Itens de Estoque</h1>
        @if ($canManage)
            <div class="flex gap-2">
                <flux:button wire:click="exportCsv" size="sm" variant="ghost" icon="arrow-down-tray">
                    Exportar CSV
                </flux:button>
                <flux:button size="sm" variant="ghost" icon="arrow-up-tray" x-on:click="$flux.modal('csv-import').show()">
                    Importar CSV
                </flux:button>
                <flux:button size="sm" icon="plus" x-on:click="$wire.openCreate(); $flux.modal('item-form').show()">
                    Novo item
                </flux:button>
            </div>
        @endif
    </div>

    @if (session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Filtros --}}
    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap gap-3 items-end">
            <div class="flex-1 min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Buscar</label>
                <flux:input wire:model.live.debounce.300ms="search" placeholder="Nome do item..." />
            </div>
            <div class="flex-1 min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Tipo</label>
                <flux:select wire:model.live="kindFilter">
                    <flux:select.option value="">Todos os tipos</flux:select.option>
                    @foreach ($kinds as $val => $label)
                        <flux:select.option value="{{ $val }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div class="flex-1 min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial</label>
                <flux:select wire:model.live="branchFilter">
                    <flux:select.option value="">Todas as filiais</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </div>
    </div>

    {{-- Tabela --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($items->isEmpty())
            <div class="text-center py-16 text-neutral-400 dark:text-neutral-500">
                <p class="text-sm">Nenhum item encontrado.</p>
            </div>
        @else
            <table class="min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2 text-left">Item</th>
                        <th class="px-4 py-2 text-left">Tipo</th>
                        <th class="px-4 py-2 text-left">Unidade</th>
                        <th class="px-4 py-2 text-left">Saldo</th>
                        <th class="px-4 py-2 text-left">Fornecedor</th>
                        @if ($canManage)
                            <th class="px-4 py-2 text-right">Ações</th>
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
                            <td class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">
                                {{ $item->name }}
                                @if (! $item->active)
                                    <flux:badge size="sm" color="zinc">Inativo</flux:badge>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $kinds[$item->kind] ?? $item->kind }}
                            </td>
                            <td class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $item->unit }}
                                @if ($item->purchase_unit_name)
                                    <span class="text-xs text-neutral-400">({{ $item->purchase_unit_factor }} {{ $item->unit }}/{{ $item->purchase_unit_name }})</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-sm font-mono {{ $hasNegative ? 'text-red-600 dark:text-red-400 font-semibold' : 'text-neutral-800 dark:text-neutral-100' }}">
                                @if ($branchFilter)
                                    {{ $pivots->first()?->quantity ?? 0 }} {{ $item->unit }}
                                @else
                                    {{ $totalQty }} {{ $item->unit }}
                                    @if ($pivots->count() > 1)
                                        <span class="text-xs text-neutral-400">({{ $pivots->count() }} filiais)</span>
                                    @endif
                                @endif
                            </td>
                            <td class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $item->defaultSupplier?->name ?? '—' }}
                            </td>
                            @if ($canManage)
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <flux:button size="sm" variant="ghost"
                                        x-on:click="$wire.edit({{ $item->id }}); $flux.modal('item-form').show()">
                                        Editar
                                    </flux:button>
                                    <flux:button size="sm" variant="ghost" class="text-red-500"
                                        wire:click="archive({{ $item->id }})"
                                        wire:confirm="Arquivar ou remover '{{ addslashes($item->name) }}'?">
                                        Remover
                                    </flux:button>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="px-4 py-3 border-t dark:border-zinc-700">
                {{ $items->links() }}
            </div>
        @endif
    </div>

    {{-- Modal: formulário de item --}}
    @if ($canManage)
        <flux:modal name="item-form" class="max-w-lg">
            <div class="space-y-4 p-4">
                <h3 class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">
                    {{ $editingId ? 'Editar item' : 'Novo item' }}
                </h3>

                <div class="grid grid-cols-2 gap-3">
                    <div class="col-span-2">
                        <flux:input wire:model="form_name" label="Nome *" placeholder="Ex: Farinha de trigo" />
                        @error('form_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Tipo *</label>
                        <flux:select wire:model="form_kind">
                            <flux:select.option value="ingredient">Ingrediente</flux:select.option>
                            <flux:select.option value="packaging">Embalagem</flux:select.option>
                            <flux:select.option value="cleaning">Limpeza</flux:select.option>
                            <flux:select.option value="disposable">Descartável</flux:select.option>
                            <flux:select.option value="other">Outro</flux:select.option>
                        </flux:select>
                        @error('form_kind') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Unidade base *</label>
                        <flux:select wire:model="form_unit">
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
                        @error('form_purchase_unit_factor') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <flux:input wire:model="form_barcode" label="Código de barras" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Fornecedor padrão</label>
                        <flux:select wire:model="form_supplier_id">
                            <flux:select.option value="">— Nenhum —</flux:select.option>
                            @foreach ($suppliers as $sup)
                                <flux:select.option value="{{ $sup->id }}">{{ $sup->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <div class="flex items-center gap-2 col-span-2">
                        <flux:checkbox wire:model="form_active" id="form_active" />
                        <label for="form_active" class="text-sm text-neutral-600 dark:text-neutral-400">Ativo</label>
                    </div>
                </div>

                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" x-on:click="$flux.modal('item-form').close()">Cancelar</flux:button>
                    <flux:button wire:click="save" wire:loading.attr="disabled">
                        <span wire:loading.remove wire:target="save">Salvar</span>
                        <span wire:loading wire:target="save">Salvando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- Modal: importar CSV --}}
        <flux:modal name="csv-import" class="max-w-md">
            <div class="space-y-4 p-4">
                <h3 class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">Importar itens via CSV</h3>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">
                    Colunas esperadas: <code class="text-xs bg-neutral-100 dark:bg-zinc-700 px-1 rounded">nome, tipo, unidade, unidade_compra, fator_compra, fornecedor</code>.<br>
                    Máx. 500 linhas e 1 MB.
                </p>

                @if ($csvError)
                    <div class="bg-red-50 border border-red-200 text-red-700 px-3 py-2 rounded text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
                        {{ $csvError }}
                    </div>
                @endif
                @if ($csvSuccess)
                    <div class="bg-green-50 border border-green-200 text-green-700 px-3 py-2 rounded text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
                        {{ $csvSuccess }}
                    </div>
                @endif

                <div>
                    <input type="file" wire:model="csvFile" accept=".csv,.txt" class="text-sm" />
                    @error('csvFile') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" x-on:click="$flux.modal('csv-import').close()">Fechar</flux:button>
                    <flux:button wire:click="importCsv" wire:loading.attr="disabled">
                        <span wire:loading.remove wire:target="importCsv">Importar</span>
                        <span wire:loading wire:target="importCsv">Importando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>

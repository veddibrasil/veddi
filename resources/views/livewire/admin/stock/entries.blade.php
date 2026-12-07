<div class="space-y-4">
    <x-admin.stock-nav current="entries" />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Entradas de Estoque</h1>
        @if ($canReceive)
            <div class="flex flex-wrap items-center gap-2">
                @if ($hasFocusReceivedNfe)
                    <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="syncFocusNfes" wire:loading.attr="disabled">
                        Buscar Focus NFe
                    </flux:button>
                @endif
                <flux:button size="sm" variant="ghost" icon="document-arrow-up" wire:click="openXmlImport">
                    Importar XML NF-e
                </flux:button>
                <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreate">
                    Nova entrada
                </flux:button>
            </div>
        @endif
    </div>

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if (session('error'))
        <div role="alert" class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    {{-- Formulário inline --}}
    @if ($showForm)
        <div class="bg-white border rounded-xl shadow-sm p-5 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-neutral-800 dark:text-neutral-100">
                    {{ $editingId ? 'Editar rascunho' : 'Nova entrada' }}
                </h2>
                <flux:button size="sm" variant="ghost" wire:click="closeForm">Cancelar</flux:button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <flux:select wire:model="form_branch_id" label="Filial *">
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="form_supplier_id" label="Fornecedor">
                    <flux:select.option value="">Sem fornecedor</flux:select.option>
                    @foreach ($suppliers as $s)
                        <flux:select.option value="{{ $s->id }}">{{ $s->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input type="date" wire:model="form_entry_date" label="Data *" />

                <flux:input wire:model="form_reference_number" label="Número / referência" placeholder="NF 1234..." />

                <div class="sm:col-span-2">
                    <flux:input wire:model="form_notes" label="Observações" placeholder="Opcional" />
                </div>
            </div>

            {{-- Linhas --}}
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-semibold text-neutral-700 dark:text-neutral-300">Itens da entrada</h3>
                    <div x-data="{ open: false, search: '', items: @js($stockItems) }" class="relative">
                        <flux:button size="sm" variant="primary" icon="plus" x-on:click="open = !open">Adicionar item</flux:button>
                        <div x-show="open" x-cloak x-on:click.outside="open = false"
                             class="absolute right-0 mt-1 w-72 bg-white border border-neutral-200 rounded-xl shadow-lg z-20 dark:bg-zinc-800 dark:border-zinc-700 p-2">
                            <input type="text" x-model="search" placeholder="Buscar item..."
                                   class="w-full text-sm border border-neutral-200 rounded-lg px-2.5 py-1.5 mb-2 focus:outline-none focus:ring-2 focus:ring-amber-400 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100" />
                            <div class="max-h-48 overflow-y-auto space-y-0.5">
                                <template x-for="item in items.filter(i => i.name.toLowerCase().includes(search.toLowerCase()))" :key="item.id">
                                    <button type="button"
                                            x-on:click="$wire.addLine(item.id); open = false; search = ''"
                                            class="w-full text-left text-sm px-2.5 py-1.5 text-neutral-800 dark:text-neutral-100 hover:bg-neutral-100 dark:hover:bg-zinc-700 rounded-lg">
                                        <span x-text="item.name"></span>
                                        <span class="text-neutral-400 text-xs ml-1" x-text="item.unit"></span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>

                @error('lines')
                    <p role="alert" class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror

                @if (count($lines) > 0)
                    <div class="border rounded-xl overflow-x-auto dark:border-zinc-700">
                        <table class="table-stack w-full text-sm">
                            <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                                <tr>
                                    <th class="text-left px-3 py-2.5">Item</th>
                                    <th class="text-right px-3 py-2.5 w-28">Qtd</th>
                                    <th class="text-left px-3 py-2.5 w-24">Unid. compra</th>
                                    <th class="text-right px-3 py-2.5 w-32">Custo/unid.</th>
                                    <th class="text-right px-3 py-2.5 w-28">Total</th>
                                    <th class="w-10"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                                @foreach ($lines as $i => $line)
                                    <tr>
                                        <td data-label="Item" class="px-3 py-2 font-medium dark:text-neutral-200">
                                            @if (empty($line['stock_item_id']) && empty($line['product_id']))
                                                <div class="space-y-1">
                                                    <div class="text-xs text-amber-600 dark:text-amber-400">
                                                        Sem vínculo: {{ $line['supplier_name'] ?? $line['item_label'] }}
                                                        @if (! empty($line['supplier_code']))
                                                            <span class="font-mono">({{ $line['supplier_code'] }})</span>
                                                        @endif
                                                    </div>
                                                    <flux:select size="sm" wire:model="lines.{{ $i }}.stock_item_id">
                                                        <flux:select.option value="">Vincular a um insumo...</flux:select.option>
                                                        @foreach ($stockItems as $si)
                                                            <flux:select.option value="{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</flux:select.option>
                                                        @endforeach
                                                    </flux:select>
                                                </div>
                                            @else
                                                {{ $line['item_label'] }}
                                            @endif
                                        </td>
                                        <td data-label="Qtd" class="px-3 py-2">
                                            <flux:input type="number" step="0.001" min="0.001" size="sm"
                                                        aria-label="Quantidade de {{ $line['item_label'] }}"
                                                        wire:model.blur="lines.{{ $i }}.qty" class="text-right w-full" />
                                            @error("lines.{$i}.qty") <p class="text-xs text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                        </td>
                                        <td data-label="Unid. compra" class="px-3 py-2 text-neutral-500 dark:text-neutral-400 text-xs">
                                            {{ $line['unit_name'] ?: '—' }}
                                        </td>
                                        <td data-label="Custo/unid." class="px-3 py-2">
                                            <flux:input type="number" step="0.01" min="0" size="sm"
                                                        aria-label="Custo unitário de {{ $line['item_label'] }}"
                                                        wire:model.blur="lines.{{ $i }}.unit_cost" class="text-right w-full" placeholder="0,00" />
                                            @error("lines.{$i}.unit_cost") <p class="text-xs text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                        </td>
                                        <td data-label="Total" class="px-3 py-2 text-right text-neutral-700 dark:text-neutral-300">
                                            R$ {{ number_format((float)($line['qty'] ?? 0) * (float)($line['unit_cost'] ?? 0), 2, ',', '.') }}
                                        </td>
                                        <td class="px-3 py-2 text-right">
                                            <flux:button size="xs" variant="ghost" icon="x-mark"
                                                         aria-label="Remover linha"
                                                         wire:click="removeLine({{ $i }})" />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot class="bg-neutral-50 dark:bg-zinc-700/50">
                                <tr>
                                    <td colspan="4" class="px-3 py-2 text-right text-sm font-medium text-neutral-700 dark:text-neutral-300">Total:</td>
                                    <td class="px-3 py-2 text-right font-semibold text-neutral-900 dark:text-neutral-100">
                                        R$ {{ number_format(collect($lines)->sum(fn($l) => (float)($l['qty'] ?? 0) * (float)($l['unit_cost'] ?? 0)), 2, ',', '.') }}
                                    </td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @else
                    <p class="text-sm text-neutral-400 dark:text-neutral-500 text-center py-4">
                        Nenhum item adicionado.
                    </p>
                @endif
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="closeForm">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="saveDraft" wire:loading.attr="disabled" wire:target="saveDraft">
                    <span wire:loading.remove wire:target="saveDraft">Salvar rascunho</span>
                    <span wire:loading wire:target="saveDraft">Salvando...</span>
                </flux:button>
            </div>
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="entries-filters-title">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 id="entries-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar entradas</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $entries->total() }} {{ $entries->total() === 1 ? 'entrada encontrada' : 'entradas encontradas' }}
                </p>
            </div>
            @if ($hasFilters)
                <flux:button wire:click="resetFilters" variant="ghost" size="sm" icon="x-mark">
                    Limpar filtros
                </flux:button>
            @endif
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <flux:select wire:model.live="statusFilter" label="Status">
                <flux:select.option value="">Todos</flux:select.option>
                <flux:select.option value="draft">Rascunho</flux:select.option>
                <flux:select.option value="posted">Lançado</flux:select.option>
                <flux:select.option value="reversed">Estornado</flux:select.option>
            </flux:select>

            <flux:select wire:model.live="branchFilter" label="Filial">
                <flux:select.option value="">Todas as filiais</flux:select.option>
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </section>

    {{-- Lista --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        @if ($entries->isEmpty())
            <div class="text-center text-neutral-400 dark:text-neutral-500 py-10 text-sm">
                Nenhuma entrada encontrada.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="text-left px-4 py-3">Data</th>
                            <th class="text-left px-4 py-3">Filial</th>
                            <th class="text-left px-4 py-3">Fornecedor</th>
                            <th class="text-left px-4 py-3">Referência</th>
                            <th class="text-right px-4 py-3">Total</th>
                            <th class="text-center px-4 py-3">Status</th>
                            <th class="text-right px-4 py-3">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($entries as $entry)
                            <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td data-label="Data" class="px-4 py-3 dark:text-neutral-200">
                                    {{ $entry->entry_date->format('d/m/Y') }}
                                </td>
                                <td data-label="Filial" class="px-4 py-3 text-neutral-700 dark:text-neutral-300">
                                    {{ $entry->branch?->name ?? '—' }}
                                </td>
                                <td data-label="Fornecedor" class="px-4 py-3 text-neutral-700 dark:text-neutral-300">
                                    {{ $entry->supplier?->name ?? '—' }}
                                </td>
                                <td data-label="Referência" class="px-4 py-3 text-neutral-500 dark:text-neutral-400">
                                    {{ $entry->reference_number ?? '—' }}
                                    @if ($entry->source === 'focus')
                                        <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300">Focus NFe</span>
                                    @elseif ($entry->source === 'xml')
                                        <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">XML</span>
                                    @endif
                                </td>
                                <td data-label="Total" class="px-4 py-3 text-right font-medium dark:text-neutral-200">
                                    R$ {{ number_format($entry->total ?? 0, 2, ',', '.') }}
                                </td>
                                <td data-label="Status" class="px-4 py-3 text-center">
                                    @if ($entry->status === 'draft')
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-400">
                                            Rascunho
                                        </span>
                                    @elseif ($entry->status === 'posted')
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400">
                                            Lançado
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-400">
                                            Estornado
                                        </span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    @if ($canReceive)
                                        <div class="flex gap-1 justify-end flex-wrap">
                                            @if ($entry->status === 'draft')
                                                <flux:button size="xs" variant="ghost" wire:click="openEdit({{ $entry->id }})">
                                                    Editar
                                                </flux:button>
                                                <flux:button size="xs" variant="primary" wire:click="post({{ $entry->id }})"
                                                             wire:confirm="Lançar esta entrada? Isso ajustará o saldo dos itens.">
                                                    Lançar
                                                </flux:button>
                                                <flux:button size="xs" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                                             wire:click="deleteDraft({{ $entry->id }})"
                                                             wire:confirm="Excluir este rascunho?">
                                                    Excluir
                                                </flux:button>
                                            @elseif ($entry->status === 'posted')
                                                <flux:button size="xs" variant="ghost"
                                                             wire:click="correct({{ $entry->id }})"
                                                             wire:confirm="Abrir rascunho de correção? Isso estornará a entrada atual.">
                                                    Corrigir
                                                </flux:button>
                                                <flux:button size="xs" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                                             wire:click="reverse({{ $entry->id }})"
                                                             wire:confirm="Estornar esta entrada? O saldo dos itens será revertido.">
                                                    Estornar
                                                </flux:button>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($entries->hasPages())
                <div class="px-4 py-3 border-t dark:border-zinc-700">
                    {{ $entries->links() }}
                </div>
            @endif
        @endif
    </div>

    {{-- Modal: Importar XML NF-e --}}
    <flux:modal wire:model.self="showXmlImport" class="w-full max-w-lg">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Importar XML NF-e</flux:heading>
                <flux:subheading class="mt-1">
                    Selecione a filial e o arquivo XML da nota fiscal. Um rascunho de entrada será criado para você conferir antes de lançar.
                </flux:subheading>
            </div>

            @if ($xmlError)
                <flux:callout color="red" icon="exclamation-triangle">
                    <flux:callout.heading>Erro na importação</flux:callout.heading>
                    <flux:callout.text>{{ $xmlError }}</flux:callout.text>
                </flux:callout>
            @endif

            <div class="space-y-4">
                <flux:select wire:model="xmlBranchId" label="Filial *">
                    <flux:select.option value="">Selecione...</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div>
                    <flux:label class="block mb-1.5">Arquivo XML *</flux:label>
                    <input type="file" wire:model="xmlFile" accept=".xml,application/xml,text/xml"
                           class="block w-full text-sm text-neutral-700 dark:text-neutral-200 file:mr-3 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-medium file:bg-neutral-100 file:text-neutral-700 dark:file:bg-zinc-700 dark:file:text-neutral-200 hover:file:bg-neutral-200 dark:hover:file:bg-zinc-600">
                    @error('xmlFile')
                        <p class="text-xs text-red-500 mt-1">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="closeXmlImport">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="importXml" wire:loading.attr="disabled" wire:target="importXml">
                    <span wire:loading.remove wire:target="importXml">Importar</span>
                    <span wire:loading wire:target="importXml">Processando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>

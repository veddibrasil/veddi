<div class="space-y-4">
    <x-admin.unsaved-guard
        :save="['saveDraft', 'saveAndPost', 'closeForm']"
        :dirty-on="['addLine', 'removeLine', 'loadLastFromSupplier', 'handleBarcodeScan']"
        :ignore="['statusFilter', 'branchFilter', 'entryFilter', 'showViewModal', 'viewingEntryId', 'showXmlImport']"
    />

    <x-admin.page-header title="Entradas de estoque" description="Compras que aumentam o saldo e atualizam o custo dos insumos.">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2">
                <flux:button variant="ghost" icon="arrow-down-tray" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">
                    <span wire:loading.remove wire:target="exportCsv">Exportar CSV</span>
                    <span wire:loading wire:target="exportCsv">Exportando...</span>
                </flux:button>
                @if ($canReceive)
                    @if ($hasFocusReceivedNfe)
                        <flux:button variant="ghost" icon="arrow-path" wire:click="syncFocusNfes" wire:loading.attr="disabled" wire:target="syncFocusNfes">
                            <span wire:loading.remove wire:target="syncFocusNfes">Buscar Focus NFe</span>
                            <span wire:loading wire:target="syncFocusNfes">Buscando...</span>
                        </flux:button>
                    @endif
                    <flux:button variant="ghost" icon="document-arrow-up" wire:click="openXmlImport">
                        Importar XML NF-e
                    </flux:button>
                    <flux:button variant="primary" icon="plus" wire:click="openCreate" data-stock-new-btn>
                        Nova entrada
                    </flux:button>
                @endif
            </div>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.stock-nav current="entries" />

    @if ($setupStep !== null && $canReceive)
        <div class="flex flex-wrap items-center justify-end gap-2">
            <flux:button variant="outline" icon="document-arrow-up" wire:click="openXmlImport">
                Importar XML NF-e
            </flux:button>
            <flux:button variant="primary" icon="plus" wire:click="openCreate" data-stock-new-btn>
                Nova entrada
            </flux:button>
        </div>
    @endif

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if (session('warning'))
        <x-admin.alert variant="warning">{{ session('warning') }}</x-admin.alert>
    @endif

    @if (session('error'))
        <div role="alert" class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    @if ($canReceive)
        <x-admin.barcode-bar
            :continuous-camera="true"
            :placeholder="! $showForm
                ? 'Bipe um produto para abrir nova entrada automaticamente...'
                : (in_array($form_source, ['xml', 'focus'], true)
                    ? 'Bipe os produtos físicos para conferir contra a NF-e...'
                    : 'Bipe um código de barras para adicionar ou somar +1...')"
        />
    @endif

    {{-- Formulário inline --}}
    @if ($showForm)
        <div x-reveal.mount="editingId" x-enter-next="document.activeElement?.blur(); $nextTick(() => $wire.saveDraft())" class="bg-white border rounded-xl shadow-sm p-5 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-base font-semibold text-neutral-800 dark:text-neutral-100">
                    {{ $editingId ? 'Editar rascunho' : 'Nova entrada' }}
                </h2>
                <flux:button size="sm" variant="ghost" icon="x-mark" aria-label="Fechar formulário" wire:click="closeForm" />
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <flux:select wire:model="form_branch_id" label="Filial *">
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div>
                    <div class="flex items-center justify-between gap-2 mb-1.5">
                        <label for="entry-supplier-select" class="text-sm font-medium text-neutral-800 dark:text-neutral-200">Fornecedor</label>
                        @if ($canManageSuppliers)
                            <button
                                type="button"
                                wire:click="openQuickSupplierModal"
                                class="inline-flex min-h-8 items-center text-xs font-medium text-brand-600 hover:text-brand-700 hover:underline dark:text-brand-400"
                            >
                                Novo fornecedor
                            </button>
                        @endif
                    </div>
                    <flux:select id="entry-supplier-select" aria-label="Fornecedor" wire:model.live="form_supplier_id">
                        <flux:select.option value="">Sem fornecedor</flux:select.option>
                        @foreach ($suppliers as $s)
                            <flux:select.option value="{{ $s->id }}">{{ $s->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <flux:input type="date" wire:model="form_entry_date" label="Data *" />

                <flux:input wire:model="form_reference_number" label="Número / referência" placeholder="NF 1234..." />

                <div class="sm:col-span-2">
                    <flux:input wire:model="form_notes" label="Observações" placeholder="Opcional" />
                </div>
            </div>

            @if ($lastSupplierEntryDate)
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-900 dark:bg-amber-900/20 dark:border-amber-700 dark:text-amber-200">
                    <span>Última compra deste fornecedor em <strong>{{ $lastSupplierEntryDate }}</strong>.</span>
                    <flux:button size="xs" variant="ghost" icon="arrow-path" wire:click="loadLastFromSupplier" wire:loading.attr="disabled" wire:target="loadLastFromSupplier">
                        Carregar itens da última compra
                    </flux:button>
                </div>
            @endif

            {{-- Linhas --}}
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-semibold text-neutral-700 dark:text-neutral-300">Itens da entrada</h3>
                    @php
                        $entryPickerKey = 'entry-picker-'.count($stockItems).'-'.count($trackableProducts).'-'.($form_branch_id ?: '0').'-'.($form_supplier_id ?: '0').'-'.md5($stockItems->pluck('id')->join(',').'|'.$trackableProducts->pluck('id')->join(','));
                    @endphp
                    <div wire:key="{{ $entryPickerKey }}"
                         x-data="{ open: false, search: '', items: @js($stockItems), products: @js($trackableProducts) }"
                         x-on:keydown.escape.window="if (open) open = false"
                         class="relative">
                        <flux:button
                            size="sm"
                            variant="ghost"
                            icon="plus"
                            x-on:click="open = !open; if (open) $nextTick(() => $refs.pickerSearch?.focus())"
                            x-bind:aria-expanded="open ? 'true' : 'false'"
                            aria-haspopup="listbox"
                        >
                            Adicionar item
                        </flux:button>
                        <div x-show="open" x-cloak x-on:click.outside="open = false"
                             class="absolute right-0 mt-1 w-80 max-w-[calc(100vw-2rem)] bg-white border border-neutral-200 rounded-xl shadow-lg z-20 dark:bg-zinc-800 dark:border-zinc-700 p-2">
                            <input type="text" x-ref="pickerSearch" x-model="search" placeholder="Buscar insumo ou produto..."
                                   aria-label="Buscar insumo ou produto"
                                   class="w-full text-sm border border-neutral-200 rounded-lg px-2.5 py-1.5 mb-2 focus:outline-none focus:ring-2 focus:ring-brand-400 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100" />
                            <div role="listbox" aria-label="Insumos e produtos disponíveis" class="max-h-56 overflow-y-auto space-y-0.5">
                                <template x-if="items.filter(i => i.name.toLowerCase().includes(search.toLowerCase())).length > 0">
                                    <div role="presentation" class="px-2 py-1 text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Insumos</div>
                                </template>
                                <template x-for="item in items.filter(i => i.name.toLowerCase().includes(search.toLowerCase()))" :key="'item-' + item.id">
                                    <button type="button"
                                            role="option"
                                            aria-selected="false"
                                            x-on:click="$wire.addLine(item.id); open = false; search = ''"
                                            class="w-full text-left text-sm px-2.5 py-1.5 text-neutral-800 dark:text-neutral-100 hover:bg-neutral-100 dark:hover:bg-zinc-700 rounded-lg flex items-center justify-between gap-2">
                                        <span x-text="item.name"></span>
                                        <span class="text-neutral-500 dark:text-neutral-400 text-xs" x-text="item.unit"></span>
                                    </button>
                                </template>
                                <template x-if="products.filter(p => p.name.toLowerCase().includes(search.toLowerCase())).length > 0">
                                    <div role="presentation" class="px-2 pt-2 pb-1 text-[11px] font-semibold uppercase tracking-wide text-brand-600 dark:text-brand-400 border-t border-neutral-100 dark:border-zinc-700 mt-1">Produtos (revenda)</div>
                                </template>
                                <template x-for="prod in products.filter(p => p.name.toLowerCase().includes(search.toLowerCase()))" :key="'prod-' + prod.id">
                                    <button type="button"
                                            role="option"
                                            aria-selected="false"
                                            x-on:click="$wire.addProductLine(prod.id); open = false; search = ''"
                                            class="w-full text-left text-sm px-2.5 py-1.5 text-neutral-800 dark:text-neutral-100 hover:bg-neutral-100 dark:hover:bg-zinc-700 rounded-lg flex items-center justify-between gap-2">
                                        <span x-text="prod.name"></span>
                                        <span class="text-brand-600 dark:text-brand-400 text-[11px]">Revenda</span>
                                    </button>
                                </template>
                                <template x-if="items.filter(i => i.name.toLowerCase().includes(search.toLowerCase())).length === 0 && products.filter(p => p.name.toLowerCase().includes(search.toLowerCase())).length === 0">
                                    <p class="px-2.5 py-2 text-xs text-neutral-500 dark:text-neutral-400">Nenhum item encontrado.</p>
                                </template>
                            </div>
                            @if ($canManage)
                                <div class="pt-2 mt-2 border-t border-neutral-100 dark:border-zinc-700">
                                    <button
                                        type="button"
                                        x-on:click="$wire.openQuickItemModal(search, null); open = false; search = ''"
                                        class="w-full text-left text-xs font-medium px-2.5 py-2 rounded-lg text-brand-700 bg-brand-50 hover:bg-brand-100 dark:bg-brand-900/30 dark:text-brand-300 dark:hover:bg-brand-900/50 transition-colors"
                                    >
                                        Criar insumo<span x-show="search.trim() !== ''" x-text="' «' + search.trim() + '»'"></span>
                                    </button>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                @error('lines')
                    <p role="alert" class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror

                @if (count($lines) > 0)
                    @php $trackedItemIds = $stockItems->where('track_expiration', true)->pluck('id')->map(fn ($id) => (int) $id)->all(); @endphp
                    <div class="border rounded-xl overflow-x-auto dark:border-zinc-700">
                        <table class="table-stack w-full text-sm">
                            <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                                <tr>
                                    <th scope="col" class="text-left px-3 py-2.5">Item</th>
                                    <th scope="col" class="text-right px-3 py-2.5 w-28">Qtd</th>
                                    @if (in_array($form_source, ['xml', 'focus'], true))
                                        <th scope="col" class="text-center px-3 py-2.5 w-24">Conferido</th>
                                    @endif
                                    <th scope="col" class="text-left px-3 py-2.5 w-36">Unid. / Fator</th>
                                    <th scope="col" class="text-right px-3 py-2.5 w-32">Custo/unid.</th>
                                    <th scope="col" class="text-right px-3 py-2.5 w-28">Total</th>
                                    <th scope="col" class="w-10"><span class="sr-only">Ações</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                                @foreach ($lines as $i => $line)
                                    <tr id="entry-line-{{ $i }}" wire:key="entry-line-{{ $i }}-{{ $line['stock_item_id'] ?? $line['product_id'] ?? md5((string) ($line['supplier_code'] ?? $line['supplier_name'] ?? $i)) }}">
                                        <td data-label="Item" class="px-3 py-2 font-medium dark:text-neutral-200">
                                            @if (empty($line['stock_item_id']) && empty($line['product_id']))
                                                <div class="space-y-1">
                                                    <div class="text-xs font-medium text-yellow-800 dark:text-yellow-300">
                                                        Sem vínculo: {{ $line['supplier_name'] ?? $line['item_label'] }}
                                                        @if (! empty($line['supplier_code']))
                                                            <span class="font-mono">({{ $line['supplier_code'] }})</span>
                                                        @endif
                                                    </div>
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <select
                                                            aria-label="Vincular linha {{ $i + 1 }}"
                                                            x-on:change="$wire.linkLine({{ $i }}, $event.target.value)"
                                                            class="flex-1 min-w-[160px] text-sm border border-neutral-300 rounded-lg px-2.5 py-1.5 bg-white text-neutral-800 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100"
                                                        >
                                                            <option value="">Vincular a insumo ou produto...</option>
                                                            @if ($stockItems->isNotEmpty())
                                                                <optgroup label="Insumos">
                                                                    @foreach ($stockItems as $si)
                                                                        <option value="item:{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</option>
                                                                    @endforeach
                                                                </optgroup>
                                                            @endif
                                                            @if ($trackableProducts->isNotEmpty())
                                                                <optgroup label="Produtos (revenda)">
                                                                    @foreach ($trackableProducts as $prod)
                                                                        <option value="product:{{ $prod->id }}">{{ $prod->name }} (revenda)</option>
                                                                    @endforeach
                                                                </optgroup>
                                                            @endif
                                                        </select>
                                                        @if ($canManage)
                                                            <flux:button
                                                                size="xs"
                                                                variant="ghost"
                                                                icon="plus"
                                                                wire:click="openQuickItemModal('{{ addslashes($line['supplier_name'] ?? '') }}', {{ $i }})"
                                                            >
                                                                Criar insumo
                                                            </flux:button>
                                                        @endif
                                                    </div>
                                                </div>
                                            @else
                                                <span>{{ $line['item_label'] }}</span>
                                                @if (! empty($line['product_id']))
                                                    <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300">Revenda</span>
                                                @endif
                                                @if (config('stock.fefo_enabled', true) && ! empty($line['stock_item_id']) && in_array((int) $line['stock_item_id'], $trackedItemIds, true))
                                                    <div class="mt-2 grid grid-cols-2 gap-2 font-normal max-sm:grid-cols-1">
                                                        <div>
                                                            <flux:input size="sm" maxlength="64" label="Lote"
                                                                        wire:model.blur="lines.{{ $i }}.lot_code" placeholder="Ex.: L2412" />
                                                        </div>
                                                        <div>
                                                            <flux:input size="sm" type="date" label="Validade"
                                                                        wire:model.blur="lines.{{ $i }}.expires_at" />
                                                        </div>
                                                    </div>
                                                @endif
                                            @endif
                                        </td>
                                        <td data-label="Qtd" class="px-3 py-2">
                                            <flux:input type="number" step="0.001" min="0.001" size="sm"
                                                        aria-label="Quantidade de {{ $line['item_label'] }}"
                                                        wire:model.blur="lines.{{ $i }}.qty" class="text-right w-full" />
                                            @error("lines.{$i}.qty") <p class="text-xs text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                        </td>
                                        @if (in_array($form_source, ['xml', 'focus'], true))
                                            @php
                                                $checkedQty = (float) ($line['checked_qty'] ?? 0);
                                                $lineQty = (float) ($line['qty'] ?? 0);
                                                $checkClass = $checkedQty <= 0
                                                    ? 'bg-neutral-100 text-neutral-500 dark:bg-zinc-700 dark:text-neutral-400'
                                                    : (abs($checkedQty - $lineQty) < 0.001
                                                        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300'
                                                        : 'bg-yellow-100 text-yellow-900 dark:bg-yellow-900/40 dark:text-yellow-300');
                                            @endphp
                                            <td data-label="Conferido" class="px-3 py-2 text-center">
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium {{ $checkClass }}">
                                                    {{ $checkedQty }} / {{ $lineQty }}
                                                </span>
                                            </td>
                                        @endif
                                        <td data-label="Unid. / Fator" class="px-3 py-2 text-xs">
                                            @php
                                                $baseUnit = $line['base_unit'] ?? 'un';
                                                $lineFactor = is_numeric($line['factor'] ?? null) ? (float) $line['factor'] : 1.0;
                                                $lineQtyCalc = is_numeric($line['qty'] ?? null) ? (float) $line['qty'] : 0.0;
                                                $baseTotal = $lineQtyCalc * $lineFactor;
                                            @endphp
                                            <div class="flex items-center gap-1">
                                                <span class="text-neutral-600 dark:text-neutral-300 truncate max-w-[68px]" title="{{ $line['unit_name'] ?: $baseUnit }}">{{ $line['unit_name'] ?: $baseUnit }}</span>
                                                <flux:input type="number" step="0.001" min="0.001" size="xs"
                                                            aria-label="Fator de conversão de {{ $line['item_label'] }}"
                                                            wire:model.blur="lines.{{ $i }}.factor"
                                                            class="w-20 text-right" />
                                            </div>
                                            @if ($baseTotal > 0)
                                                <p class="text-[11px] text-neutral-600 dark:text-neutral-400 mt-0.5">
                                                    = {{ \App\Support\StockUnit::format($baseTotal, $baseUnit) }}
                                                </p>
                                            @endif
                                            @error("lines.{$i}.factor") <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                        </td>
                                        <td data-label="Custo/unid." class="px-3 py-2">
                                            <flux:input type="number" step="0.01" min="0" size="sm"
                                                        aria-label="Custo unitário de {{ $line['item_label'] }}"
                                                        wire:model.blur="lines.{{ $i }}.unit_cost" class="text-right w-full" placeholder="0,00" />
                                            @if (isset($line['last_unit_cost']) && $line['last_unit_cost'] !== null && (float) $line['last_unit_cost'] > 0)
                                                @php
                                                    $refCost = (float) $line['last_unit_cost'];
                                                    $curCost = is_numeric($line['unit_cost'] ?? null) ? (float) $line['unit_cost'] : null;
                                                    $variation = ($curCost !== null && $refCost > 0) ? abs($curCost - $refCost) / $refCost : 0;
                                                @endphp
                                                <p class="text-[11px] mt-0.5 text-right {{ $variation > 0.30 ? 'text-yellow-800 dark:text-yellow-300 font-medium' : 'text-neutral-500 dark:text-neutral-400' }}">
                                                    Último: R$ {{ number_format($refCost, 2, ',', '.') }}
                                                    @if ($variation > 0.30)
                                                        · variação > 30%
                                                    @endif
                                                </p>
                                            @endif
                                            @error("lines.{$i}.unit_cost") <p class="text-xs text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                        </td>
                                        <td data-label="Total" class="px-3 py-2 text-right text-neutral-700 dark:text-neutral-300">
                                            R$ {{ number_format((float)($line['qty'] ?? 0) * (float)($line['unit_cost'] ?? 0), 2, ',', '.') }}
                                        </td>
                                        <td class="px-3 py-2 text-right">
                                            <flux:button size="xs" variant="ghost" icon="x-mark"
                                                         aria-label="Remover {{ $line['item_label'] }}"
                                                         wire:click="removeLine({{ $i }})"
                                                         wire:loading.attr="disabled"
                                                         wire:target="removeLine({{ $i }})" />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot class="bg-neutral-50 dark:bg-zinc-700/50">
                                <tr>
                                    <td colspan="{{ in_array($form_source, ['xml', 'focus'], true) ? 5 : 4 }}" class="px-3 py-2 text-right text-sm font-medium text-neutral-700 dark:text-neutral-300">Total:</td>
                                    <td colspan="2" class="px-3 py-2 text-right font-semibold text-neutral-900 dark:text-neutral-100">
                                        R$ {{ number_format(collect($lines)->sum(fn($l) => (float)($l['qty'] ?? 0) * (float)($l['unit_cost'] ?? 0)), 2, ',', '.') }}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @else
                    <p class="text-sm text-neutral-500 dark:text-neutral-400 text-center py-4">
                        Nenhum item adicionado.
                    </p>
                @endif
            </div>

            <div class="flex flex-wrap justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="closeForm">Cancelar</flux:button>
                <flux:button variant="ghost" wire:click="saveDraft" wire:loading.attr="disabled" wire:target="saveDraft,saveAndPost">
                    <span wire:loading.remove wire:target="saveDraft">Salvar rascunho</span>
                    <span wire:loading wire:target="saveDraft">Salvando...</span>
                </flux:button>
                <flux:button variant="primary"
                    wire:click="saveAndPost"
                    wire:confirm="Lançar esta entrada agora? Os saldos e custos médios serão atualizados no estoque."
                    data-confirm-title="Lançar entrada no estoque?"
                    data-confirm-action="Lançar entrada"
                    data-confirm-variant="primary"
                    wire:loading.attr="disabled"
                    wire:target="saveDraft,saveAndPost">
                    <span wire:loading.remove wire:target="saveAndPost">Salvar e lançar</span>
                    <span wire:loading wire:target="saveAndPost">Lançando...</span>
                </flux:button>
            </div>
        </div>
    @endif

    {{-- Filtros --}}
    <section data-unsaved-ignore class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="entries-filters-title">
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
    <div wire:loading.class="opacity-60 transition-opacity" wire:target="statusFilter,branchFilter,resetFilters" class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        @if ($entries->isEmpty())
            <div class="text-center text-neutral-500 dark:text-neutral-400 py-12 px-4 space-y-3">
                <p class="text-sm">Nenhuma entrada encontrada.</p>
                @if ($canReceive && ! $hasFilters)
                    <div class="flex flex-wrap justify-center gap-2">
                        <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreate">
                            Nova entrada
                        </flux:button>
                        <flux:button size="sm" variant="ghost" icon="document-arrow-up" wire:click="openXmlImport">
                            Importar XML NF-e
                        </flux:button>
                    </div>
                @endif
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                        <tr>
                            <th scope="col" class="text-left px-4 py-3">Data</th>
                            <th scope="col" class="text-left px-4 py-3">Filial</th>
                            <th scope="col" class="text-left px-4 py-3">Fornecedor</th>
                            <th scope="col" class="text-left px-4 py-3">Referência</th>
                            <th scope="col" class="text-right px-4 py-3">Total</th>
                            <th scope="col" class="text-center px-4 py-3">Status</th>
                            <th scope="col" class="text-right px-4 py-3">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($entries as $entry)
                            <tr wire:key="entry-{{ $entry->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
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
                                <td class="px-4 py-3 text-right">
                                    <div class="flex gap-1 justify-end flex-wrap">
                                        @if ($entry->status !== 'draft')
                                            <x-admin.row-action icon="eye" tip="Ver detalhes" aria-label="Ver detalhes da entrada de {{ $entry->entry_date->format('d/m/Y') }}" wire:click="openView({{ $entry->id }})" />
                                        @endif
                                        @if ($canReceive && $entry->status === 'draft')
                                            {{-- Lançar fica à vista: é o passo que falta no rascunho. --}}
                                            <flux:button size="sm" variant="primary" class="max-sm:!h-11" wire:click="post({{ $entry->id }})"
                                                         wire:loading.attr="disabled"
                                                         wire:target="post({{ $entry->id }})"
                                                         wire:confirm="Isso ajustará o saldo dos itens no estoque."
                                                         data-confirm-title="Lançar esta entrada?"
                                                         data-confirm-action="Lançar entrada"
                                                         data-confirm-variant="primary">
                                                Lançar
                                            </flux:button>
                                            <x-admin.row-menu label="Mais ações do rascunho">
                                                <flux:menu.item icon="pencil-square" wire:click="openEdit({{ $entry->id }})">Editar</flux:menu.item>
                                                <flux:menu.item icon="trash" variant="danger"
                                                    wire:click="deleteDraft({{ $entry->id }})"
                                                    wire:confirm="Este rascunho de entrada será removido permanentemente."
                                                    data-confirm-title="Excluir rascunho?"
                                                    data-confirm-action="Excluir"
                                                    data-confirm-variant="danger">Excluir</flux:menu.item>
                                            </x-admin.row-menu>
                                        @elseif ($canReceive && $entry->status === 'posted')
                                            <x-admin.row-menu label="Mais ações da entrada">
                                                <flux:menu.item icon="document-duplicate" wire:click="duplicate({{ $entry->id }})">Duplicar</flux:menu.item>
                                                <flux:menu.item icon="pencil-square"
                                                    wire:click="correct({{ $entry->id }})"
                                                    wire:confirm="Isso estornará a entrada atual para criar uma nova versão editável."
                                                    data-confirm-title="Abrir rascunho de correção?"
                                                    data-confirm-action="Abrir correção"
                                                    data-confirm-variant="warning">Corrigir</flux:menu.item>
                                                <flux:menu.item icon="arrow-uturn-left" variant="danger"
                                                    wire:click="reverse({{ $entry->id }})"
                                                    wire:confirm="O saldo dos itens será revertido."
                                                    data-confirm-title="Estornar esta entrada?"
                                                    data-confirm-action="Estornar"
                                                    data-confirm-variant="danger">Estornar</flux:menu.item>
                                            </x-admin.row-menu>
                                        @endif
                                    </div>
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
                <x-admin.alert variant="danger" heading="Erro na importação">
                    {{ $xmlError }}
                </x-admin.alert>
            @endif

            <div class="space-y-4">
                <flux:select wire:model="xmlBranchId" label="Filial *">
                    <flux:select.option value="">Selecione...</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div>
                    <label for="xml-upload-input" class="block text-sm font-medium text-neutral-800 dark:text-neutral-200 mb-1.5">Arquivo XML *</label>
                    <input id="xml-upload-input" type="file" wire:model="xmlFile" accept=".xml,application/xml,text/xml"
                           class="block w-full text-sm text-neutral-700 dark:text-neutral-200 file:mr-3 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-medium file:bg-neutral-100 file:text-neutral-700 dark:file:bg-zinc-700 dark:file:text-neutral-200 hover:file:bg-neutral-200 dark:hover:file:bg-zinc-600">
                    @error('xmlFile')
                        <p role="alert" class="text-xs text-red-500 mt-1">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="closeXmlImport">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="importXml" wire:loading.attr="disabled" wire:target="importXml,xmlFile">
                    <span wire:loading.remove wire:target="importXml,xmlFile">Importar</span>
                    <span wire:loading wire:target="importXml,xmlFile">Processando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Micro-modal: vínculo em 1 passo para código desconhecido --}}
    <flux:modal wire:model.self="showBarcodeLinkModal" class="w-full max-w-lg">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Código não encontrado</flux:heading>
                <flux:subheading class="mt-1">
                    Código <code class="font-mono font-semibold text-neutral-800 dark:text-neutral-200">{{ $unknownBarcode }}</code> não está cadastrado. Vincule a um item existente ou cadastre agora sem perder a entrada.
                </flux:subheading>
            </div>

            <div class="space-y-3 rounded-xl border border-neutral-200 p-3.5 dark:border-zinc-700">
                <h3 class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Vincular a item existente</h3>
                <select
                    wire:model="linkTarget"
                    aria-label="Selecionar item para vincular código"
                    class="w-full text-sm border border-neutral-300 rounded-lg px-2.5 py-2 bg-white text-neutral-800 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100"
                >
                    <option value="">Escolha um insumo ou produto...</option>
                    @if ($stockItems->isNotEmpty())
                        <optgroup label="Insumos">
                            @foreach ($stockItems as $si)
                                <option value="item:{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</option>
                            @endforeach
                        </optgroup>
                    @endif
                    @if ($trackableProducts->isNotEmpty())
                        <optgroup label="Produtos (revenda)">
                            @foreach ($trackableProducts as $prod)
                                <option value="product:{{ $prod->id }}">{{ $prod->name }} (revenda)</option>
                            @endforeach
                        </optgroup>
                    @endif
                </select>
                @error('linkTarget') <p role="alert" class="text-xs text-red-500">{{ $message }}</p> @enderror
                <div class="flex justify-end">
                    <flux:button size="sm" variant="primary" wire:click="linkUnknownBarcode" wire:loading.attr="disabled" wire:target="linkUnknownBarcode">
                        <span wire:loading.remove wire:target="linkUnknownBarcode">Vincular e adicionar</span>
                        <span wire:loading wire:target="linkUnknownBarcode">Vinculando...</span>
                    </flux:button>
                </div>
            </div>

            @if ($canManage)
                <div class="space-y-3 rounded-xl border border-neutral-200 p-3.5 dark:border-zinc-700">
                    <h3 class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Ou criar novo insumo rápido</h3>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="sm:col-span-2">
                            <flux:input wire:model="quickItemName" label="Nome *" placeholder="Ex: Leite integral 1L" />
                        </div>
                        <flux:select wire:model="quickItemKind" label="Tipo">
                            <flux:select.option value="ingredient">Ingrediente</flux:select.option>
                            <flux:select.option value="packaging">Embalagem</flux:select.option>
                            <flux:select.option value="cleaning">Limpeza</flux:select.option>
                            <flux:select.option value="disposable">Descartável</flux:select.option>
                            <flux:select.option value="other">Outro</flux:select.option>
                        </flux:select>
                        <flux:select wire:model="quickItemUnit" label="Unidade">
                            <flux:select.option value="un">un</flux:select.option>
                            <flux:select.option value="g">g</flux:select.option>
                            <flux:select.option value="ml">ml</flux:select.option>
                        </flux:select>
                    </div>
                    <div class="flex justify-end">
                        <flux:button size="sm" variant="ghost" wire:click="quickCreateBarcodeItem" wire:loading.attr="disabled" wire:target="quickCreateBarcodeItem">
                            <span wire:loading.remove wire:target="quickCreateBarcodeItem">Criar e adicionar à entrada</span>
                            <span wire:loading wire:target="quickCreateBarcodeItem">Criando...</span>
                        </flux:button>
                    </div>
                </div>
            @endif

            <div class="flex justify-end pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="$set('showBarcodeLinkModal', false)">Fechar</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Micro-modal: cadastrar fornecedor sem perder o rascunho --}}
    @if ($canManageSuppliers)
        <flux:modal wire:model.self="showQuickSupplierModal" class="w-full max-w-md">
            <div x-enter-next="$wire.saveQuickSupplier()" class="space-y-4">
                <div>
                    <flux:heading size="lg">Novo fornecedor</flux:heading>
                    <flux:subheading class="mt-1">Será cadastrado e selecionado automaticamente nesta entrada.</flux:subheading>
                </div>

                <div class="space-y-3">
                    <div>
                        <label for="quick-supplier-doc" class="block text-sm font-medium text-neutral-800 dark:text-neutral-200 mb-1.5">
                            CNPJ / CPF <span class="text-xs font-normal text-neutral-500 dark:text-neutral-400">(opcional — busca dados automáticos)</span>
                        </label>
                        <div class="flex items-center gap-2">
                            <div class="flex-1">
                                <flux:input id="quick-supplier-doc" wire:model="quickSupplierDocument" placeholder="00.000.000/0001-00" />
                            </div>
                            <flux:button type="button" size="sm" variant="ghost" icon="magnifying-glass" wire:click="lookupQuickSupplierCnpj" wire:loading.attr="disabled" wire:target="lookupQuickSupplierCnpj">
                                <span wire:loading.remove wire:target="lookupQuickSupplierCnpj">Buscar</span>
                                <span wire:loading wire:target="lookupQuickSupplierCnpj">...</span>
                            </flux:button>
                        </div>
                        @if ($quickSupplierCnpjFeedback)
                            <p class="text-xs text-amber-700 dark:text-amber-300 mt-1">{{ $quickSupplierCnpjFeedback }}</p>
                        @endif
                    </div>

                    <div>
                        <flux:input wire:model="quickSupplierName" label="Nome *" placeholder="Ex: Distribuidora Central" />
                    </div>

                    <div>
                        <flux:input wire:model="quickSupplierPhone" label="Telefone / WhatsApp (opcional)" placeholder="(11) 99999-9999" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" wire:click="$set('showQuickSupplierModal', false)">Cancelar</flux:button>
                    <flux:button variant="primary" wire:click="saveQuickSupplier" wire:loading.attr="disabled" wire:target="saveQuickSupplier">
                        Salvar e selecionar
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif

    {{-- Micro-modal: cadastrar insumo rápido sem perder a entrada --}}
    @if ($canManage)
        <flux:modal wire:model.self="showQuickItemModal" class="w-full max-w-md">
            <div x-enter-next="$wire.saveQuickItem()" class="space-y-4">
                <div>
                    <flux:heading size="lg">Novo insumo rápido</flux:heading>
                    <flux:subheading class="mt-1">
                        {{ $quickItemLinkLineIndex !== null ? 'O insumo será criado e vinculado automaticamente a esta linha da nota.' : 'O insumo será criado e adicionado automaticamente à entrada.' }}
                    </flux:subheading>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="sm:col-span-2">
                        <flux:input wire:model="quickModalItemName" label="Nome *" placeholder="Ex: Mussarela fatiada" />
                    </div>
                    <flux:select wire:model="quickModalItemKind" label="Tipo *">
                        <flux:select.option value="ingredient">Ingrediente</flux:select.option>
                        <flux:select.option value="packaging">Embalagem</flux:select.option>
                        <flux:select.option value="cleaning">Limpeza</flux:select.option>
                        <flux:select.option value="disposable">Descartável</flux:select.option>
                        <flux:select.option value="other">Outro</flux:select.option>
                    </flux:select>
                    <flux:select wire:model="quickModalItemUnit" label="Unidade base *">
                        <flux:select.option value="un">un (unidade)</flux:select.option>
                        <flux:select.option value="g">g (gramas)</flux:select.option>
                        <flux:select.option value="ml">ml (mililitros)</flux:select.option>
                    </flux:select>
                    <div class="sm:col-span-2">
                        <flux:input wire:model="quickModalItemBarcode" data-modal-barcode-target label="Código de barras (opcional)" placeholder="EAN-13, EAN-8..." />
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" wire:click="$set('showQuickItemModal', false)">Cancelar</flux:button>
                    <flux:button variant="primary" wire:click="saveQuickItem" wire:loading.attr="disabled" wire:target="saveQuickItem">
                        {{ $quickItemLinkLineIndex !== null ? 'Criar e vincular' : 'Criar e adicionar' }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif

    {{-- Modal: visualização somente leitura de entrada lançada/estornada --}}
    <flux:modal wire:model.self="showViewModal" @close="closeView" class="w-full max-w-2xl">
        @if ($viewingEntry)
            <div class="space-y-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <flux:heading size="lg">Entrada #{{ $viewingEntry->id }}</flux:heading>
                        <flux:subheading class="mt-1">
                            {{ $viewingEntry->entry_date?->format('d/m/Y') }} · {{ $viewingEntry->branch?->name ?? '—' }}
                            @if ($viewingEntry->supplier) · {{ $viewingEntry->supplier->name }} @endif
                        </flux:subheading>
                    </div>
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {{ $viewingEntry->status === 'posted' ? 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400' : 'bg-neutral-100 text-neutral-700 dark:bg-zinc-700 dark:text-neutral-300' }}">
                        {{ $viewingEntry->status === 'posted' ? 'Lançado' : ($viewingEntry->status === 'reversed' ? 'Estornado' : 'Rascunho') }}
                    </span>
                </div>

                <div class="max-h-[60dvh] overflow-y-auto space-y-4 pr-1">
                @if ($viewingEntry->reference_number || $viewingEntry->access_key || $viewingEntry->original_access_key || $viewingEntry->notes)
                    <div class="rounded-lg bg-neutral-50 dark:bg-zinc-900/50 border border-neutral-200 dark:border-zinc-700 p-3 text-xs space-y-1 text-neutral-700 dark:text-neutral-300">
                        @if ($viewingEntry->reference_number)
                            <div><strong>Referência:</strong> {{ $viewingEntry->reference_number }}</div>
                        @endif
                        @if ($viewingEntry->access_key || $viewingEntry->original_access_key)
                            <div class="break-all"><strong>Chave NF-e:</strong> <span class="font-mono">{{ $viewingEntry->access_key ?? $viewingEntry->original_access_key }}</span></div>
                        @endif
                        @if ($viewingEntry->notes)
                            <div><strong>Observações:</strong> {{ $viewingEntry->notes }}</div>
                        @endif
                    </div>
                @endif

                <div class="border rounded-xl overflow-x-auto dark:border-zinc-700">
                    <table class="table-stack w-full text-sm">
                        <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-xs uppercase tracking-wide text-neutral-600 dark:text-neutral-300">
                            <tr>
                                <th scope="col" class="text-left px-3 py-2">Item</th>
                                <th scope="col" class="text-right px-3 py-2">Qtd compra</th>
                                <th scope="col" class="text-right px-3 py-2">Qtd base</th>
                                <th scope="col" class="text-right px-3 py-2">Custo/unid.</th>
                                <th scope="col" class="text-right px-3 py-2">Total</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($viewingEntry->lines as $vl)
                                @php
                                    $vLabel = $vl->product?->name ?? $vl->stockItem?->name ?? $vl->supplier_name ?? '—';
                                    $vBaseUnit = $vl->product_id ? 'un' : ($vl->stockItem?->unit ?? 'un');
                                    $vBaseQty = (float) $vl->quantity * (float) ($vl->purchase_unit_factor ?: 1);
                                @endphp
                                <tr wire:key="view-entry-line-{{ $vl->id }}">
                                    <td data-label="Item" class="px-3 py-2 text-neutral-800 dark:text-neutral-100">
                                        {{ $vLabel }}
                                        @if ($vl->product_id)
                                            <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-neutral-100 text-neutral-700 dark:bg-zinc-700 dark:text-neutral-300">Revenda</span>
                                        @endif
                                    </td>
                                    <td data-label="Qtd compra" class="px-3 py-2 text-right font-mono text-xs text-neutral-600 dark:text-neutral-300">
                                        {{ rtrim(rtrim(number_format((float) $vl->quantity, 3, ',', '.'), '0'), ',') }} {{ $vl->purchase_unit_name ?: $vBaseUnit }}
                                    </td>
                                    <td data-label="Qtd base" class="px-3 py-2 text-right font-mono text-xs text-neutral-600 dark:text-neutral-300">
                                        {{ \App\Support\StockUnit::format($vBaseQty, $vBaseUnit) }}
                                    </td>
                                    <td data-label="Custo/unid." class="px-3 py-2 text-right font-mono text-xs text-neutral-600 dark:text-neutral-300">
                                        R$ {{ number_format((float) $vl->unit_cost, 2, ',', '.') }}
                                    </td>
                                    <td data-label="Total" class="px-3 py-2 text-right font-mono font-medium text-neutral-800 dark:text-neutral-100">
                                        R$ {{ number_format((float) $vl->quantity * (float) $vl->unit_cost, 2, ',', '.') }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-neutral-50 dark:bg-zinc-700/50">
                            <tr>
                                <td colspan="4" class="px-3 py-2 text-right text-sm font-medium text-neutral-700 dark:text-neutral-300">Total:</td>
                                <td class="px-3 py-2 text-right font-mono font-semibold text-neutral-900 dark:text-neutral-100">
                                    R$ {{ number_format((float) ($viewingEntry->total ?? 0), 2, ',', '.') }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                </div>
                <div class="flex justify-end pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" wire:click="closeView">Fechar</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>

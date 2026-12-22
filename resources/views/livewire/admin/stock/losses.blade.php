<div class="space-y-4">
    <x-admin.unsaved-guard
        :save="['saveLoss', 'saveAndAddAnother']"
        :ignore="['branchFilter', 'itemFilter', 'showForm', 'showQuickItemModal']"
    />

    <x-admin.page-header title="Perdas e uso interno" description="Registre o que saiu sem venda para o saldo e o custo ficarem certos.">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2">
                <flux:button variant="ghost" icon="arrow-down-tray" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">
                    <span wire:loading.remove wire:target="exportCsv">Exportar CSV</span>
                    <span wire:loading wire:target="exportCsv">Exportando...</span>
                </flux:button>
                @if ($canLoss)
                    <flux:button variant="primary" icon="plus" wire:click="openForm" data-stock-new-btn>
                        Lançar perda
                    </flux:button>
                @endif
            </div>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.stock-nav current="losses" />

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if (isset($expiringLots) && $expiringLots->isNotEmpty())
        @php $multiBranch = $expiringLots->pluck('branch_id')->unique()->count() > 1; @endphp
        <section aria-labelledby="lots-title" class="overflow-hidden rounded-xl border border-amber-300 bg-white dark:border-amber-700/60 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-amber-200 bg-amber-50 px-4 py-3 dark:border-amber-700/50 dark:bg-amber-900/20">
                <div>
                    <h2 id="lots-title" class="text-sm font-semibold text-amber-900 dark:text-amber-200">Validade: {{ $expiringLots->count() }} {{ $expiringLots->count() === 1 ? 'lote vencido ou vencendo' : 'lotes vencidos ou vencendo' }}</h2>
                    <p class="text-xs text-amber-800 dark:text-amber-300">Use primeiro o que vence antes (o sistema já baixa nessa ordem). O que não der para usar, descarte como perda.</p>
                </div>
            </div>
            <div class="overflow-x-auto">
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-500 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th scope="col" class="px-4 py-2">Insumo / Lote</th>
                        <th scope="col" class="px-4 py-2">Validade</th>
                        <th scope="col" class="px-4 py-2 text-right">Saldo</th>
                        <th scope="col" class="px-4 py-2 text-right">Custo em risco</th>
                        <th scope="col" class="px-4 py-2 text-right"><span class="sr-only">Ação</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @foreach ($expiringLots as $lot)
                        @php
                            $daysLeft = (int) now()->startOfDay()->diffInDays($lot->expires_at->copy()->startOfDay(), false);
                            $expired = $daysLeft < 0;
                            $qtyFmt = number_format((float) $lot->remaining_quantity, 2, ',', '.').' '.$lot->stockItem?->unit;
                            $risk = (float) $lot->remaining_quantity * (float) $lot->unit_cost;
                        @endphp
                        <tr wire:key="lot-{{ $lot->id }}">
                            <td class="px-4 py-2" data-label="Insumo / Lote">
                                <span class="font-medium">{{ $lot->stockItem?->name }}</span>
                                <span class="block text-xs text-zinc-600 dark:text-zinc-400">Lote {{ $lot->lot_code }}@if ($multiBranch) · {{ $lot->branch?->name }}@endif</span>
                            </td>
                            <td class="px-4 py-2" data-label="Validade">
                                <span class="num">{{ $lot->expires_at->format('d/m/Y') }}</span>
                                <span class="ml-1 inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $expired ? 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300' : 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200' }}">
                                    @if ($expired)
                                        Vencido há {{ abs($daysLeft) }} {{ abs($daysLeft) === 1 ? 'dia' : 'dias' }}
                                    @elseif ($daysLeft === 0)
                                        Vence hoje
                                    @else
                                        Vence em {{ $daysLeft }} {{ $daysLeft === 1 ? 'dia' : 'dias' }}
                                    @endif
                                </span>
                            </td>
                            <td class="px-4 py-2 num text-right" data-label="Saldo">{{ $qtyFmt }}</td>
                            <td class="px-4 py-2 num text-right" data-label="Custo em risco">{{ $risk > 0 ? 'R$ '.number_format($risk, 2, ',', '.') : '—' }}</td>
                            <td class="px-4 py-2 text-right" data-label="Ação">
                                @if ($canLoss)
                                    <flux:button size="sm" variant="danger" class="max-sm:min-h-11" wire:click="discardExpiringLot({{ $lot->id }})" wire:loading.attr="disabled" wire:target="discardExpiringLot({{ $lot->id }})"
                                        wire:confirm="Descartar {{ $qtyFmt }} do lote {{ $lot->lot_code }} ({{ $lot->stockItem?->name }}) como perda? A baixa sai do saldo e entra no custo de perdas."
                                        data-confirm-title="Descartar lote?"
                                        data-confirm-action="Descartar lote"
                                        data-confirm-variant="danger">
                                        Descartar lote
                                    </flux:button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </section>
    @endif

    @if ($canLoss)
        <x-admin.barcode-bar placeholder="Bipe um item para selecionar na perda..." />
    @endif

    {{-- Formulário --}}
    @if ($showForm)
        <div x-reveal x-enter-next class="bg-white border rounded-xl shadow-sm p-5 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-neutral-800 dark:text-neutral-100">Nova perda / uso interno</h2>
                <flux:button size="sm" variant="ghost" wire:click="$set('showForm', false)">Cancelar</flux:button>
            </div>

            @if ($unknownBarcode)
                <div role="alert" class="rounded-lg bg-yellow-50 border border-yellow-300 p-3 text-sm space-y-2 dark:bg-yellow-900/20 dark:border-yellow-700">
                    <p class="text-yellow-900 dark:text-yellow-200">
                        Código <code class="font-mono font-semibold">{{ $unknownBarcode }}</code> não encontrado. Vincule a um insumo:
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <select wire:model="linkStockItemId" aria-label="Insumo para vincular" class="flex-1 min-w-[180px] text-sm border border-neutral-300 rounded-lg px-2.5 py-1.5 bg-white dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100">
                            <option value="">Selecione um insumo...</option>
                            @foreach ($stockItems as $item)
                                <option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</option>
                            @endforeach
                        </select>
                        <flux:button size="sm" variant="primary" wire:click="linkUnknownBarcodeToItem" wire:loading.attr="disabled" wire:target="linkUnknownBarcodeToItem">Vincular</flux:button>
                        @if ($canManage)
                            <flux:button size="sm" variant="ghost" icon="plus" wire:click="openQuickItemModal('{{ $unknownBarcode }}')">
                                Criar novo insumo
                            </flux:button>
                        @endif
                        <flux:button size="sm" variant="ghost" wire:click="$set('unknownBarcode', '')">Fechar</flux:button>
                    </div>
                </div>
            @endif

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-medium text-neutral-600 dark:text-neutral-300">Tipo de item:</span>
                <div class="inline-flex rounded-lg border border-neutral-200 dark:border-zinc-700 p-0.5 bg-neutral-50 dark:bg-zinc-900">
                    <button type="button" wire:click="$set('form_target_type', 'supply')"
                        aria-pressed="{{ $form_target_type === 'supply' ? 'true' : 'false' }}"
                        class="min-h-8 max-sm:min-h-11 px-3 rounded-md text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $form_target_type === 'supply' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}">
                        Insumo
                    </button>
                    <button type="button" wire:click="$set('form_target_type', 'resale')"
                        aria-pressed="{{ $form_target_type === 'resale' ? 'true' : 'false' }}"
                        class="min-h-8 max-sm:min-h-11 px-3 rounded-md text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $form_target_type === 'resale' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}">
                        Produto de revenda
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <flux:select wire:model.live="form_branch_id" label="Filial *">
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($form_target_type === 'resale')
                    <div>
                        <flux:select wire:model="form_product_id" label="Produto de revenda *">
                            <flux:select.option value="">Selecione...</flux:select.option>
                            @foreach ($resaleProducts as $rp)
                                <flux:select.option value="{{ $rp->id }}">
                                    {{ $rp->name }} — saldo: {{ $rp->quantity }} un
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    <flux:input id="loss-qty-input" type="number" step="1" min="1" wire:model="form_quantity" label="Quantidade (un) *" placeholder="1" />
                @else
                    <div>
                        <div class="flex items-center justify-between gap-2 mb-1.5">
                            <label for="loss-stock-item-select" class="text-sm font-medium text-neutral-800 dark:text-neutral-200">Item *</label>
                            @if ($canManage)
                                <button
                                    type="button"
                                    wire:click="openQuickItemModal"
                                    class="inline-flex min-h-8 items-center text-xs font-medium text-brand-600 hover:text-brand-700 hover:underline dark:text-brand-400"
                                >
                                    Novo insumo
                                </button>
                            @endif
                        </div>
                        <flux:select id="loss-stock-item-select" aria-label="Item" wire:model.live="form_stock_item_id">
                            <flux:select.option value="">Selecione...</flux:select.option>
                            @foreach ($stockItems as $item)
                                @php $bal = $branchBalances[$item->id] ?? null; @endphp
                                <flux:select.option value="{{ $item->id }}">
                                    {{ $item->name }} ({{ $item->unit }})@if ($bal !== null) — saldo: {{ (float) $bal }} {{ $item->unit }}@endif
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                        @error('form_stock_item_id') <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>

                    <flux:input id="loss-qty-input" type="number" step="0.001" min="0.001" wire:model="form_quantity" label="Quantidade *" placeholder="0,000" />

                    @if (($availableLots ?? collect())->isNotEmpty())
                        <div class="sm:col-span-2">
                            <flux:select wire:model="form_lot_id" label="Lote (validade FEFO)">
                                <flux:select.option value="">Automático (FEFO — vence primeiro)</flux:select.option>
                                @foreach ($availableLots as $lot)
                                    <flux:select.option value="{{ $lot->id }}">
                                        Lote {{ $lot->lot_code }} — vence {{ $lot->expires_at->format('d/m/Y') }} (saldo: {{ rtrim(rtrim(number_format((float) $lot->remaining_quantity, 3, ',', '.'), '0'), ',') }})
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    @endif
                @endif

                <div>
                    <flux:input wire:model="form_reason" label="Motivo *" placeholder="Vencido, quebrado, uso interno..." />
                    <div class="flex flex-wrap gap-1.5 mt-2">
                        @foreach ($reasonChips as $chip)
                            <button
                                type="button"
                                wire:click="$set('form_reason', '{{ addslashes($chip) }}')"
                                aria-pressed="{{ $form_reason === $chip ? 'true' : 'false' }}"
                                class="max-sm:min-h-11 px-2.5 py-1 rounded-full text-xs font-medium border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $form_reason === $chip
                                    ? 'bg-brand-500 border-brand-500 text-white'
                                    : 'border-neutral-200 bg-neutral-50 text-neutral-700 hover:bg-brand-50 hover:border-brand-300 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-200' }}"
                            >
                                {{ $chip }}
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="sm:col-span-2">
                    <flux:input wire:model="form_notes" label="Observações" placeholder="Opcional" />
                </div>
            </div>

            <div class="flex flex-wrap justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="$set('showForm', false)">Cancelar</flux:button>
                <flux:button variant="ghost" wire:click="saveAndAddAnother" wire:loading.attr="disabled" wire:target="saveLoss,saveAndAddAnother">
                    Lançar e adicionar outra
                </flux:button>
                <flux:button variant="primary" wire:click="saveLoss" wire:loading.attr="disabled" wire:target="saveLoss,saveAndAddAnother">
                    <span wire:loading.remove wire:target="saveLoss">Lançar perda</span>
                    <span wire:loading wire:target="saveLoss">Salvando...</span>
                </flux:button>
            </div>
        </div>
    @endif

    {{-- Filtros --}}
    <section data-unsaved-ignore class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="losses-filters-title">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 id="losses-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar perdas</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $movements->total() }} {{ $movements->total() === 1 ? 'registro encontrado' : 'registros encontrados' }}
                </p>
            </div>
            @if ($hasFilters)
                <flux:button wire:click="resetFilters" variant="ghost" size="sm" icon="x-mark">
                    Limpar filtros
                </flux:button>
            @endif
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <flux:select wire:model.live="branchFilter" label="Filial">
                <flux:select.option value="">Todas as filiais</flux:select.option>
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="itemFilter" label="Item">
                <flux:select.option value="">Todos os itens</flux:select.option>
                @foreach ($stockItems as $item)
                    <flux:select.option value="{{ $item->id }}">{{ $item->name }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </section>

    {{-- Lista --}}
    <div wire:loading.class="opacity-60 transition-opacity" wire:target="branchFilter,itemFilter,resetFilters" class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        @if ($movements->isEmpty())
            <div class="text-center text-neutral-600 dark:text-neutral-400 py-12 px-4 space-y-3">
                <p class="text-sm">Nenhuma perda registrada.</p>
                @if ($canLoss && ! $hasFilters)
                    <div>
                        <flux:button size="sm" variant="primary" icon="plus" wire:click="openForm">
                            Lançar perda
                        </flux:button>
                    </div>
                @endif
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-600 dark:text-neutral-300 text-xs uppercase tracking-wide">
                        <tr>
                            <th scope="col" class="text-left px-4 py-3">Data</th>
                            <th scope="col" class="text-left px-4 py-3">Item</th>
                            <th scope="col" class="text-left px-4 py-3">Filial</th>
                            <th scope="col" class="text-right px-4 py-3">Qtd</th>
                            <th scope="col" class="text-left px-4 py-3">Motivo</th>
                            <th scope="col" class="text-left px-4 py-3">Usuário</th>
                            <th scope="col" class="text-center px-4 py-3">Tipo</th>
                            <th scope="col" class="text-right px-4 py-3">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($movements as $mov)
                            <tr wire:key="loss-mov-{{ $mov->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td data-label="Data" class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs whitespace-nowrap">
                                    {{ $mov->created_at->format('d/m/Y H:i') }}
                                </td>
                                <td data-label="Item" class="px-4 py-3 font-medium dark:text-neutral-200">
                                    {{ $mov->stockItem?->name ?? '—' }}
                                </td>
                                <td data-label="Filial" class="px-4 py-3 text-neutral-700 dark:text-neutral-300">
                                    {{ $mov->branch?->name ?? '—' }}
                                </td>
                                <td data-label="Qtd" class="px-4 py-3 text-right font-mono font-medium
                                    {{ $mov->quantity < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                                    {{ $mov->quantity < 0 ? '−' : '+' }}{{ \App\Support\StockUnit::format(abs((float) $mov->quantity), $mov->stockItem?->unit ?? 'un') }}
                                </td>
                                <td data-label="Motivo" class="px-4 py-3 text-neutral-700 dark:text-neutral-300">
                                    {{ $mov->reason ?? '—' }}
                                </td>
                                <td data-label="Usuário" class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs">
                                    {{ $mov->user?->name ?? '—' }}
                                </td>
                                <td data-label="Tipo" class="px-4 py-3 text-center">
                                    @if ($mov->type === 'loss')
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400">
                                            Perda
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-400">
                                            Estorno
                                        </span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right">
                                    @if ($canLoss && $mov->type === 'loss' && ! isset($reversedReasons["Estorno da perda #{$mov->id}"]))
                                        <flux:button size="xs" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                                     wire:click="reverseLoss({{ $mov->id }})"
                                                     wire:loading.attr="disabled"
                                                     wire:target="reverseLoss({{ $mov->id }})"
                                                     wire:confirm="O saldo do item será devolvido ao estoque."
                                                     data-confirm-title="Estornar esta perda?"
                                                     data-confirm-action="Estornar"
                                                     data-confirm-variant="danger">
                                            Estornar
                                        </flux:button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($movements->hasPages())
                <div class="px-4 py-3 border-t dark:border-zinc-700">
                    {{ $movements->links() }}
                </div>
            @endif
        @endif
    </div>

    @if ($canManage)
        <flux:modal wire:model.self="showQuickItemModal" class="w-full max-w-md">
            <div x-enter-next="$wire.saveQuickItem()" class="space-y-4">
                <div>
                    <flux:heading size="lg">Novo insumo rápido</flux:heading>
                    <flux:subheading class="mt-1">O insumo será criado e selecionado automaticamente nesta perda.</flux:subheading>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="sm:col-span-2">
                        <flux:input wire:model="quickItemName" label="Nome *" placeholder="Ex: Tomate italiano" />
                    </div>
                    <flux:select wire:model="quickItemKind" label="Tipo *">
                        <flux:select.option value="ingredient">Ingrediente</flux:select.option>
                        <flux:select.option value="packaging">Embalagem</flux:select.option>
                        <flux:select.option value="cleaning">Limpeza</flux:select.option>
                        <flux:select.option value="disposable">Descartável</flux:select.option>
                        <flux:select.option value="other">Outro</flux:select.option>
                    </flux:select>
                    <flux:select wire:model="quickItemUnit" label="Unidade base *">
                        <flux:select.option value="un">un (unidade)</flux:select.option>
                        <flux:select.option value="g">g (gramas)</flux:select.option>
                        <flux:select.option value="ml">ml (mililitros)</flux:select.option>
                    </flux:select>
                    <div class="sm:col-span-2">
                        <flux:input wire:model="quickItemBarcode" data-modal-barcode-target label="Código de barras (opcional)" placeholder="EAN-13, EAN-8..." />
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" wire:click="$set('showQuickItemModal', false)">Cancelar</flux:button>
                    <flux:button variant="primary" wire:click="saveQuickItem" wire:loading.attr="disabled" wire:target="saveQuickItem">
                        Criar e selecionar
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif

</div>

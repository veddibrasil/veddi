<div class="space-y-4">
    <x-admin.stock-nav current="losses" />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Perdas e uso interno</h1>
        @if ($canLoss)
            <flux:button size="sm" variant="primary" icon="plus" wire:click="openForm">
                Lançar perda
            </flux:button>
        @endif
    </div>

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Formulário --}}
    @if ($showForm)
        <div class="bg-white border rounded-xl shadow-sm p-5 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-neutral-800 dark:text-neutral-100">Nova perda / uso interno</h2>
                <flux:button size="sm" variant="ghost" wire:click="$set('showForm', false)">Cancelar</flux:button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <flux:select wire:model="form_branch_id" label="Filial *">
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="form_stock_item_id" label="Item *">
                    <flux:select.option value="">Selecione...</flux:select.option>
                    @foreach ($stockItems as $item)
                        <flux:select.option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input type="number" step="0.001" min="0.001" wire:model="form_quantity" label="Quantidade *" placeholder="0,000" />

                <flux:input wire:model="form_reason" label="Motivo *" placeholder="Vencido, quebrado, uso interno..." />

                <div class="sm:col-span-2">
                    <flux:input wire:model="form_notes" label="Observações" placeholder="Opcional" />
                </div>
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="$set('showForm', false)">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="saveLoss" wire:loading.attr="disabled" wire:target="saveLoss">
                    <span wire:loading.remove wire:target="saveLoss">Lançar perda</span>
                    <span wire:loading wire:target="saveLoss">Salvando...</span>
                </flux:button>
            </div>
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="losses-filters-title">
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
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        @if ($movements->isEmpty())
            <div class="text-center text-neutral-400 dark:text-neutral-500 py-10 text-sm">
                Nenhuma perda registrada.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="text-left px-4 py-3">Data</th>
                            <th class="text-left px-4 py-3">Item</th>
                            <th class="text-left px-4 py-3">Filial</th>
                            <th class="text-right px-4 py-3">Qtd</th>
                            <th class="text-left px-4 py-3">Motivo</th>
                            <th class="text-left px-4 py-3">Usuário</th>
                            <th class="text-center px-4 py-3">Tipo</th>
                            <th class="text-right px-4 py-3">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($movements as $mov)
                            <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td data-label="Data" class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs whitespace-nowrap">
                                    {{ $mov->created_at->format('d/m/Y H:i') }}
                                </td>
                                <td data-label="Item" class="px-4 py-3 font-medium dark:text-neutral-200">
                                    {{ $mov->stockItem?->name ?? '—' }}
                                </td>
                                <td data-label="Filial" class="px-4 py-3 text-neutral-700 dark:text-neutral-300">
                                    {{ $mov->branch?->name ?? '—' }}
                                </td>
                                <td data-label="Qtd" class="px-4 py-3 text-right font-medium
                                    {{ $mov->quantity < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                                    {{ number_format(abs($mov->quantity), 3, ',', '.') }}
                                    {{ $mov->stockItem?->unit ?? '' }}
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
                                                     wire:confirm="Estornar esta perda? O saldo será devolvido.">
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
</div>

<div class="space-y-4">
    <div class="flex items-center justify-between">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Extrato de Estoque</h1>
        <flux:button size="sm" variant="ghost" wire:click="resetFilters" icon="arrow-path">
            Limpar filtros
        </flux:button>
    </div>

    {{-- Filtros --}}
    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap gap-3 items-end">
            <div class="flex-1 min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial</label>
                <flux:select wire:model.live="branchFilter">
                    <flux:select.option value="">Todas</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div class="flex-1 min-w-40">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Item</label>
                <flux:select wire:model.live="itemFilter">
                    <flux:select.option value="">Todos</flux:select.option>
                    @foreach ($stockItems as $item)
                        <flux:select.option value="{{ $item->id }}">{{ $item->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div class="flex-1 min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Tipo</label>
                <flux:select wire:model.live="typeFilter">
                    <flux:select.option value="">Todos</flux:select.option>
                    @foreach ($types as $value => $label)
                        <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div class="min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">De</label>
                <flux:input type="date" wire:model.live="fromFilter" />
            </div>
            <div class="min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Até</label>
                <flux:input type="date" wire:model.live="toFilter" />
            </div>
            <div class="min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Pedido</label>
                <flux:input type="number" wire:model.live="orderFilter" placeholder="Nº do pedido" />
            </div>
        </div>
    </div>

    {{-- Tabela --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        @if ($movements->isEmpty())
            <div class="text-center text-neutral-400 dark:text-neutral-500 py-10 text-sm">
                Nenhum movimento encontrado.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs">
                        <tr>
                            <th class="text-left px-4 py-3">Data</th>
                            <th class="text-left px-4 py-3">Item</th>
                            <th class="text-left px-4 py-3">Filial</th>
                            <th class="text-left px-4 py-3">Tipo</th>
                            <th class="text-right px-4 py-3">Qtd</th>
                            @if ($showCost)
                                <th class="text-right px-4 py-3">Custo unit.</th>
                                <th class="text-right px-4 py-3">Saldo após</th>
                            @endif
                            <th class="text-left px-4 py-3">Ref.</th>
                            <th class="text-left px-4 py-3">Usuário</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($movements as $mov)
                            <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs whitespace-nowrap">
                                    {{ $mov->created_at->format('d/m/Y H:i') }}
                                </td>
                                <td class="px-4 py-3 font-medium dark:text-neutral-200">
                                    {{ $mov->stockItem?->name ?? '—' }}
                                </td>
                                <td class="px-4 py-3 text-neutral-700 dark:text-neutral-300">
                                    {{ $mov->branch?->name ?? '—' }}
                                </td>
                                <td class="px-4 py-3">
                                    <span class="text-xs text-neutral-600 dark:text-neutral-400">
                                        {{ $types[$mov->type] ?? $mov->type }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right font-medium
                                    {{ $mov->quantity > 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400' }}">
                                    {{ $mov->quantity > 0 ? '+' : '' }}{{ number_format($mov->quantity, 3, ',', '.') }}
                                </td>
                                @if ($showCost)
                                    <td class="px-4 py-3 text-right text-neutral-600 dark:text-neutral-400">
                                        @if ($mov->unit_cost)
                                            R$ {{ number_format($mov->unit_cost, 4, ',', '.') }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right text-neutral-700 dark:text-neutral-300">
                                        @if ($mov->quantity_after !== null)
                                            {{ number_format($mov->quantity_after, 3, ',', '.') }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                @endif
                                <td class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs">
                                    @if ($mov->order_id)
                                        Pedido #{{ $mov->order_id }}
                                    @elseif ($mov->stock_entry_id)
                                        Entrada #{{ $mov->stock_entry_id }}
                                    @elseif ($mov->stock_count_id)
                                        Contagem #{{ $mov->stock_count_id }}
                                    @elseif ($mov->reason)
                                        {{ Str::limit($mov->reason, 30) }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs">
                                    {{ $mov->user?->name ?? '—' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3 border-t dark:border-zinc-700">
                {{ $movements->links() }}
            </div>
        @endif
    </div>
</div>

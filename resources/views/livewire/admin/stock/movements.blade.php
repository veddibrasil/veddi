<div class="space-y-4">

    <x-admin.page-header title="Extrato de estoque" description="Cada entrada e saída, com data, motivo e responsável.">
        <x-slot:actions>
            <flux:button variant="ghost" icon="arrow-down-tray" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">
                <span wire:loading.remove wire:target="exportCsv">Exportar CSV</span>
                <span wire:loading wire:target="exportCsv">Exportando...</span>
            </flux:button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.stock-nav current="movements" />

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="movements-filters-title">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 id="movements-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar movimentos</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $movements->total() }} {{ $movements->total() === 1 ? 'movimento encontrado' : 'movimentos encontrados' }}
                </p>
            </div>
            @if ($hasFilters && $movements->isNotEmpty())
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

            <flux:input type="date" wire:model.live="fromFilter" label="De" />

            <flux:input type="date" wire:model.live="toFilter" label="Até" />

        <details class="col-span-full rounded-lg border border-zinc-200 px-3 dark:border-zinc-700" x-data x-init="$el.open = window.innerWidth >= 768 || @js((bool) ($typeFilter || $orderFilter))">
            @php
                $criteria = collect([
                    $types[$typeFilter] ?? null,
                    filled($orderFilter) ? 'Pedido #'.$orderFilter : null,
                ])->filter(fn ($value) => filled($value));
            @endphp
            <summary class="cursor-pointer py-3 text-sm font-medium">Mais filtros ({{ $criteria->count() }})
                @if ($criteria->isNotEmpty())
                    <span class="break-words font-normal">· {{ $criteria->implode(' · ') }}</span>
                @endif
            </summary>
            <div class="grid gap-3 pb-4 sm:grid-cols-2">
                <flux:select wire:model.live="typeFilter" label="Tipo">
                    <flux:select.option value="">Todos os tipos</flux:select.option>
                    @foreach ($types as $value => $label)
                        <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input type="number" wire:model.live.debounce.300ms="orderFilter" label="Pedido" placeholder="Nº do pedido" clearable />
            </div>
        </details>
        </div>
    </section>

    {{-- Tabela --}}
    <div wire:loading.class="opacity-60 transition-opacity" wire:target="branchFilter,itemFilter,typeFilter,fromFilter,toFilter,orderFilter,resetFilters" class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        @if ($movements->isEmpty())
            <div class="text-center text-neutral-600 dark:text-neutral-400 py-10 text-sm space-y-2">
                <p>Nenhum movimento encontrado.</p>
                @if ($hasFilters)
                    <flux:button size="sm" variant="ghost" wire:click="resetFilters">Limpar filtros</flux:button>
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
                            <th scope="col" class="text-left px-4 py-3">Tipo</th>
                            <th scope="col" class="text-right px-4 py-3">Qtd</th>
                            @if ($showCost)
                                <th scope="col" class="text-right px-4 py-3">Custo unit.</th>
                                <th scope="col" class="text-right px-4 py-3">Saldo após</th>
                            @endif
                            <th scope="col" class="text-left px-4 py-3">Ref.</th>
                            <th scope="col" class="text-left px-4 py-3">Usuário</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($movements as $mov)
                            <tr wire:key="movement-{{ $mov->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td data-label="Data" class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs whitespace-nowrap">
                                    {{ $mov->created_at->format('d/m/Y H:i') }}
                                </td>
                                <td data-label="Item" class="px-4 py-3 font-medium dark:text-neutral-200">
                                    {{ $mov->stockItem?->name ?? '—' }}
                                </td>
                                <td data-label="Filial" class="px-4 py-3 text-neutral-700 dark:text-neutral-300">
                                    {{ $mov->branch?->name ?? '—' }}
                                </td>
                                <td data-label="Tipo" class="px-4 py-3">
                                    <span class="text-xs text-neutral-600 dark:text-neutral-400">
                                        {{ $types[$mov->type] ?? $mov->type }}
                                    </span>
                                </td>
                                @php $movUnit = $mov->stockItem?->unit ?? 'un'; @endphp
                                <td data-label="Qtd" class="px-4 py-3 text-right font-medium whitespace-nowrap
                                    {{ $mov->quantity > 0 ? 'text-green-700 dark:text-green-400' : 'text-red-700 dark:text-red-400' }}">
                                    {{ $mov->quantity > 0 ? '+' : '' }}{{ \App\Support\StockUnit::format((float) $mov->quantity, $movUnit) }}
                                </td>
                                @if ($showCost)
                                    <td data-label="Custo unit." class="px-4 py-3 text-right text-neutral-600 dark:text-neutral-300 whitespace-nowrap">
                                        @if ($mov->unit_cost)
                                            R$ {{ number_format($mov->unit_cost, 4, ',', '.') }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td data-label="Saldo após" class="px-4 py-3 text-right text-neutral-700 dark:text-neutral-300 whitespace-nowrap">
                                        @if ($mov->quantity_after !== null)
                                            {{ \App\Support\StockUnit::format((float) $mov->quantity_after, $movUnit) }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                @endif
                                <td data-label="Ref." class="px-4 py-3 text-neutral-600 dark:text-neutral-400 text-xs">
                                    @if ($mov->order_id)
                                        @if ($canViewOrders)
                                            <a href="{{ route('admin.orders.show', $mov->order_id) }}" wire:navigate class="text-brand-600 hover:underline dark:text-brand-400 font-medium">
                                                Pedido #{{ $mov->order_id }}
                                            </a>
                                        @else
                                            Pedido #{{ $mov->order_id }}
                                        @endif
                                    @elseif ($mov->stock_entry_id)
                                        @if ($canViewEntries)
                                            <a href="{{ route('admin.stock.entries', ['entry' => $mov->stock_entry_id]) }}" wire:navigate class="text-brand-600 hover:underline dark:text-brand-400 font-medium">
                                                Entrada #{{ $mov->stock_entry_id }}
                                            </a>
                                        @else
                                            Entrada #{{ $mov->stock_entry_id }}
                                        @endif
                                    @elseif ($mov->stock_count_id)
                                        @if ($canViewCounts)
                                            <a href="{{ route('admin.stock.counts', ['open' => $mov->stock_count_id]) }}" wire:navigate class="text-brand-600 hover:underline dark:text-brand-400 font-medium">
                                                Contagem #{{ $mov->stock_count_id }}
                                            </a>
                                        @else
                                            Contagem #{{ $mov->stock_count_id }}
                                        @endif
                                    @elseif ($mov->reason)
                                        <span>{{ Str::limit($mov->reason, 40) }}</span>
                                        @if ($mov->notes)
                                            <span class="block text-[11px] text-neutral-500 dark:text-neutral-400">{{ Str::limit($mov->notes, 50) }}</span>
                                        @endif
                                    @elseif ($mov->notes)
                                        <span>{{ Str::limit($mov->notes, 50) }}</span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td data-label="Usuário" class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs">
                                    {{ $mov->user?->name ?? '—' }}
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

{{-- Atualiza o estado da pausa entre as telas abertas pela administração e pela equipe. --}}
<div class="space-y-4" wire:poll.15s>
    <x-admin.page-header title="Pausar produtos" description="Escolha a filial e o canal. O sistema inclui chat, PDV, totem e API de pedidos. O Veddi sincroniza em segundo plano os cardápios que publicou nos marketplaces.">
        @if ($pausedCount > 0)
            <x-slot:badge>
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300" data-test="paused-count">
                    {{ $pausedCount }} {{ $pausedCount === 1 ? 'produto pausado' : 'produtos pausados' }}
                </span>
            </x-slot:badge>
        @endif
    </x-admin.page-header>

    @if ($notice !== '')
        <div class="{{ $noticeIsError
                ? 'bg-red-50 border-red-200 text-red-700 dark:bg-red-900/20 dark:border-red-800 dark:text-red-400'
                : 'bg-green-50 border-green-200 text-green-700 dark:bg-green-900/30 dark:border-green-700 dark:text-green-400' }} border px-4 py-3 rounded-lg text-sm"
            role="status">
            {{ $notice }}
        </div>
    @endif

    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap gap-3 items-end">
            @if ($lockedBranchId)
                <div class="flex-1 min-w-40">
                    <p class="text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial</p>
                    <p class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">{{ $branch?->name }}</p>
                </div>
            @else
                <div class="flex-1 min-w-40">
                    <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial</label>
                    <flux:select wire:model.live="branchId" aria-label="Filial">
                        @foreach ($branches as $option)
                            <flux:select.option value="{{ $option->id }}">{{ $option->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif

            <div class="flex-1 min-w-40">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Canal da pausa</label>
                <flux:select wire:model.live="channel" aria-label="Canal da pausa">
                    @foreach (\App\Enums\ProductPauseChannel::cases() as $option)
                        <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="flex-1 min-w-48">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Buscar produto</label>
                <flux:input aria-label="Buscar produto" wire:model.live.debounce.300ms="search" placeholder="Nome do produto..." icon="magnifying-glass" />
            </div>

            <flux:radio.group wire:model.live="filter" variant="segmented" size="sm">
                <flux:radio value="all" label="Todos" />
                <flux:radio value="paused" label="Pausados" />
            </flux:radio.group>
        </div>
    </div>

    <div class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
        <ul class="divide-y dark:divide-zinc-700">
            @forelse ($items as $item)
                @php
                    $outOfStock = $item->track_stock && (int) $item->quantity <= 0;
                    $supplyBlocked = $item->supply_blocked_at !== null;
                    $pausedForChannel = $item->{$selectedChannel->pauseColumn()} !== null;
                    $pausedForAll = $item->paused_at !== null;
                    $keetaPausedInProduct = $item->available_in_keeta && $item->keeta_paused;
                    $pausedChannels = array_filter($individualChannels, fn ($option) => $item->{$option->pauseColumn()} !== null);
                @endphp
                <li class="flex items-center justify-between gap-3 px-4 py-3 {{ $pausedForChannel || $pausedForAll ? 'bg-red-50/60 dark:bg-red-900/10' : ($supplyBlocked ? 'bg-yellow-50/70 dark:bg-yellow-950/20' : '') }}"
                    wire:key="pause-{{ $selectedChannel->value }}-{{ $item->product_id }}" data-test="pause-row-{{ $item->product_id }}">
                    <div class="min-w-0">
                        <p class="font-semibold text-sm text-neutral-800 dark:text-neutral-100 truncate">{{ $item->product_name }}</p>
                        <p class="text-xs text-neutral-600 dark:text-neutral-400">{{ $item->category_name }}</p>
                        @if ($pausedForAll)
                            <p class="text-xs text-red-600 dark:text-red-400 mt-0.5">
                                Pausado{{ $item->paused_by_name ? ' por '.$item->paused_by_name : '' }} em todos os canais
                                {{ $item->paused_at->isToday() ? 'às '.$item->paused_at->format('H:i') : 'em '.$item->paused_at->format('d/m H:i') }}
                            </p>
                        @elseif ($supplyBlocked)
                            <p class="text-xs text-yellow-800 dark:text-yellow-300 mt-0.5">
                                Pausado por falta de insumo{{ ! empty($item->depleted_supplies) ? ': '.implode(', ', $item->depleted_supplies) : '' }}. Volta sozinho ao repor o estoque.
                            </p>
                        @elseif ($outOfStock)
                            <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-0.5">Sem estoque: volta sozinho quando repuser.</p>
                        @endif
                        @if ($pausedChannels !== [])
                            <p class="text-xs text-red-600 dark:text-red-400 mt-0.5">
                                Pausas por canal · {{ implode(', ', array_map(fn ($option) => $option->label(), $pausedChannels)) }}
                            </p>
                        @endif
                        @if ($keetaPausedInProduct)
                            <p class="text-xs text-red-600 dark:text-red-400 mt-0.5">Keeta pausada no cadastro do produto.</p>
                        @endif
                    </div>

                    <div class="flex items-center gap-3 shrink-0">
                        @if ($pausedForChannel)
                            <span class="hidden sm:inline-flex text-xs px-2 py-0.5 rounded-full bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300">Pausado</span>
                            <flux:button wire:click="resume({{ $item->product_id }})" wire:loading.attr="disabled" variant="primary" size="sm" icon="play">
                                Retomar
                            </flux:button>
                        @elseif ($supplyBlocked)
                            <span class="inline-flex text-xs px-2 py-0.5 rounded-full bg-yellow-100 text-yellow-900 dark:bg-yellow-900/40 dark:text-yellow-200">Sem insumo</span>
                            <flux:button wire:click="pause({{ $item->product_id }})" wire:loading.attr="disabled" variant="ghost" size="sm" icon="pause">
                                Pausar manual
                            </flux:button>
                        @else
                            @if ($pausedForAll || ($selectedChannel === \App\Enums\ProductPauseChannel::Keeta && $keetaPausedInProduct))
                                <span class="hidden sm:inline-flex text-xs px-2 py-0.5 rounded-full bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300">Pausado</span>
                            @elseif ($outOfStock || ! $item->available)
                                <span class="hidden sm:inline-flex text-xs px-2 py-0.5 rounded-full bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">Sem estoque</span>
                            @elseif ($selectedChannel !== \App\Enums\ProductPauseChannel::All || ($pausedChannels === [] && ! $keetaPausedInProduct))
                                <span class="hidden sm:inline-flex text-xs px-2 py-0.5 rounded-full bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300">À venda</span>
                            @endif
                            <flux:button wire:click="pause({{ $item->product_id }})" wire:loading.attr="disabled" variant="danger" size="sm" icon="pause">
                                Pausar
                            </flux:button>
                        @endif
                    </div>
                </li>
            @empty
                <li class="px-4 py-10 text-center text-sm text-neutral-500 dark:text-neutral-400">
                    {{ $filter === 'paused' ? 'Nenhum produto pausado para este canal na filial.' : 'Nenhum produto encontrado para este canal na filial.' }}
                </li>
            @endforelse
        </ul>
    </div>

    {{ $items->links() }}
</div>

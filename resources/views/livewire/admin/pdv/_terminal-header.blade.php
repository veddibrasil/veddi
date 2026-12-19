@php
    $multipleBranches = $this->branches->count() > 1;
    $lockBranch = ! $tabsMode && ! empty($cart);
@endphp
<div class="@container shrink-0 border-b border-neutral-200 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
    <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 px-3 py-2 @lg:px-4 @min-[64rem]:grid-cols-[minmax(0,1fr)_auto_auto] @min-[64rem]:py-3">
        <div class="flex min-w-0 items-center gap-2.5">
            <div class="hidden size-9 shrink-0 items-center justify-center rounded-lg bg-brand-500 text-white shadow-sm @lg:flex dark:bg-brand-400">
                @if ($tabsMode)
                    <flux:icon.table-cells class="size-5" />
                @else
                    <flux:icon.computer-desktop class="size-5" />
                @endif
            </div>
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                    <h1 class="text-base font-bold">{{ $tabsMode ? 'Mesas / Comandas' : 'PDV' }}</h1>
                    @if ($cashSessionId)
                        <span class="inline-flex items-center gap-1 rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800 dark:bg-green-900/30 dark:text-green-400">
                            <span class="size-1.5 rounded-full bg-green-600"></span>
                            Caixa aberto
                        </span>
                    @endif
                </div>
                @if ($multipleBranches)
                    <div class="flex items-center gap-2">
                        <select wire:model.live="selectedBranchId" aria-label="Filial" @disabled($lockBranch)
                                title="{{ $lockBranch ? 'Finalize ou limpe o carrinho para trocar de filial' : 'Trocar de filial' }}"
                                class="max-w-full cursor-pointer truncate rounded border-0 bg-transparent py-0 pl-0 pr-6 text-xs max-sm:min-h-11 max-sm:text-sm font-medium text-neutral-600 disabled:cursor-not-allowed dark:text-neutral-300 dark:[color-scheme:dark]">
                            @foreach ($this->branches as $branch)
                                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                            @endforeach
                        </select>
                        @if ($cashSessionId && $this->shiftStats['terminal'])
                            <span class="truncate text-xs text-neutral-500 dark:text-neutral-400">{{ $this->shiftStats['terminal'] }}</span>
                        @endif
                    </div>
                @else
                    <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">
                        {{ $this->branches->first()?->name ?? 'Filial' }}
                        @if ($cashSessionId && $this->shiftStats['terminal'])
                            · {{ $this->shiftStats['terminal'] }}
                        @endif
                    </p>
                @endif
            </div>
        </div>

        <div role="group" aria-label="Operação" class="col-span-2 row-start-2 flex flex-wrap items-center gap-2 @min-[64rem]:col-span-1 @min-[64rem]:col-start-2 @min-[64rem]:row-start-1">
            @if (! $tabsMode && $canOpenTabs)
                <flux:button href="{{ route('admin.pdv.tabs') }}" wire:navigate data-pdv-go-tabs-terminal
                             variant="outline" size="sm" icon="table-cells" title="Mesas/Comandas (Alt+M)">
                    Mesas<span class="max-sm:sr-only">/Comandas</span>
                    <x-pdv.kbd class="hidden! @min-[75rem]:inline-block!">Alt+M</x-pdv.kbd>
                </flux:button>
            @elseif ($tabsMode && ! $isWaiter)
                <flux:button href="{{ route('admin.pdv.checkout') }}" wire:navigate data-pdv-go-checkout-terminal
                             variant="outline" size="sm" icon="computer-desktop" title="Venda Direta (Alt+D)">
                    Venda<span class="max-sm:sr-only"> Direta</span>
                    <x-pdv.kbd class="hidden! @min-[75rem]:inline-block!">Alt+D</x-pdv.kbd>
                </flux:button>
            @endif

            <x-admin.printer-panel :branch="$selectedBranchId" />
            @include('livewire.admin.pdv._pause-products-link')

            @if ($tabsMode && $canManageUsers && $waiterModuleEnabled)
                <flux:button wire:click="$set('showQuickWaiterForm', true)" variant="outline" size="sm" icon="user-plus" title="Adicionar garçom">
                    <span class="sr-only @min-[80rem]:not-sr-only">Adicionar garçom</span>
                </flux:button>
            @endif
        </div>

        <div role="group" aria-label="Ferramentas" class="col-start-2 row-start-1 flex items-center gap-1 @min-[64rem]:col-start-3 @min-[64rem]:border-l @min-[64rem]:border-neutral-200 @min-[64rem]:pl-3 dark:border-zinc-700">
            @if ($tabsMode && $step !== 'payment')
                @include('livewire.admin.pdv._shortcuts-help', ['context' => $pdvView, 'isWaiter' => $isWaiter])
            @elseif (! $tabsMode && $pdvView === 'direct-catalog')
                @include('livewire.admin.pdv._shortcuts-help', ['context' => 'direct-catalog', 'canOpenTabs' => $canOpenTabs])
            @endif
            @if (! $tabsMode && ! $isWaiter && ! $isCaixa)
                <flux:button wire:click="openClosingReports" variant="ghost" size="sm" icon="document-text" class="max-sm:hidden" title="Relatórios de fechamento" aria-label="Relatórios de fechamento" />
            @endif
            <flux:button x-on:click="toggleSidebar()" variant="ghost" size="sm" icon="arrows-pointing-out"
                         x-bind:title="sidebarHidden ? 'Mostrar menu lateral' : 'Ocultar menu lateral'"
                         x-bind:aria-label="sidebarHidden ? 'Mostrar menu lateral' : 'Ocultar menu lateral'" />
            @if (! $tabsMode && $cashSessionId && ! in_array($step, ['open_cash', 'close_cash']))
                <flux:button wire:click="proceedToCloseCash" data-pdv-press="close-cash" variant="outline" size="sm" icon="lock-closed" class="ml-1 hover:text-red-600" title="Fechar caixa" aria-label="Fechar caixa">
                    <span class="max-sm:sr-only">Fechar caixa</span>
                    @if ($pdvView === 'direct-catalog')
                        <x-pdv.kbd class="hidden! @min-[75rem]:inline-block!">Alt+F</x-pdv.kbd>
                    @endif
                </flux:button>
            @endif
        </div>
    </div>
</div>

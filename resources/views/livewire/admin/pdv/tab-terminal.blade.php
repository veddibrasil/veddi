@php
    $mesaNotCommitted = ! $openTabOrderId && ! $selectedTableId;
    $selectedTableOpenTabs = $selectedTableId
        ? $this->openTabs->where('restaurant_table_id', $selectedTableId)->values()
        : collect();
    $tableNeedsChoice = $selectedTableId && ! $openTabOrderId && ! $openingNewTabForTable && $selectedTableOpenTabs->isNotEmpty();
    $pdvView = match (true) {
        $step === 'payment' => 'payment',
        $mesaNotCommitted => 'tables',
        $tableNeedsChoice => 'table-choice',
        default => 'tab-catalog',
    };
    $activeTabOrder = $openTabOrderId ? $this->openTabs->firstWhere('id', $openTabOrderId) : null;
    $activeTable = $selectedTableId ? $this->availableTables->firstWhere('id', $selectedTableId) : null;
    $tabsByTable = $this->openTabs->groupBy('restaurant_table_id');
    $settlementId = $closingTableId ? $this->closingTableOrders->first()?->pdv_table_settlement_id : null;
    $checkoutPaid = (float) ($closingTableId
            ? ($settlementId
                ? \App\Models\Order::withoutGlobalScopes()->where('company_id', app('current.company')->id)
                    ->where('branch_id', $selectedBranchId)->where('pdv_table_settlement_id', $settlementId)
                    ->get()->sum(fn ($order) => $order->tabPaidAmount())
                : $this->closingTableOrders->sum(fn ($order) => $order->tabPaidAmount()))
            : ($this->closingTabOrder?->is_open_tab ? $this->closingTabOrder->tabPaidAmount() : 0));
    $sequentialTablePayment = $closingTableId && $this->closingTableOrders->isNotEmpty()
        && $this->closingTableOrders->every(fn ($order) => app(\App\Services\Pdv\TabPaymentService::class)->enabledFor($order));
    $sequentialTabSplit = ! $closingTableId && $closingTabOrderId && $isSplitPayment
        && $this->closingTabOrder?->is_open_tab
        && app(\App\Services\Pdv\TabPaymentService::class)->enabledFor($this->closingTabOrder);
    $unifiedTabCheckout = ! $closingTableId && $closingTabOrderId && $this->closingTabOrder?->is_open_tab
        && app(\App\Services\Pdv\TabPaymentService::class)->enabledFor($this->closingTabOrder);
    $itemTabCheckout = $unifiedTabCheckout && in_array($tabPaymentMode, ['items', 'value'], true);
@endphp

<div
    class="flex flex-col flex-1 min-h-0 bg-zinc-50 text-neutral-900 dark:bg-[#0f1926] dark:text-neutral-100"
    data-pdv-view="{{ $pdvView }}"
    x-data="pdvApp()"
    @if ($this->printAgentConfig) data-print-agent='@json($this->printAgentConfig)' @endif
    x-effect="watchPdvStep($wire.step)"
    @pdv-tab-deselected.window="mobileCartOpen = false"
    x-init="$watch(() => $wire.showQuickWaiterForm, val => val ? $flux.modal('quick-waiter-form').show() : $flux.modal('quick-waiter-form').close())"
>

    {{-- ══ Toast: feedback imediato (acessível com role=status) ══ --}}
    <div
        x-show="toastMessage"
        x-transition
        x-text="toastMessage"
        role="status"
        aria-live="polite"
        class="fixed top-4 right-4 z-50 max-w-[calc(100vw-2rem)] sm:max-w-sm rounded-lg bg-neutral-900 text-white text-sm font-semibold px-4 py-2.5 shadow-lg dark:bg-brand-500 dark:text-white"
        style="display: none;"
    ></div>

    @if ($waiterCreatedMessage)
        <div role="status" aria-live="polite" class="fixed top-4 right-4 z-50 rounded-lg bg-green-700 text-white text-sm font-semibold px-4 py-2.5 shadow-lg">
            {{ $waiterCreatedMessage }}
        </div>
    @endif

    {{-- ══ Card flutuante: resultado da comanda fechada — não bloqueia a tela ══ --}}
    @if ($lastOrderId)
        <div
            wire:key="tab-order-success-{{ $lastOrderId }}"
            x-data
            x-init="@if ($changeAmount <= 0) setTimeout(() => $wire.dismissClosedTabResult({{ $lastOrderId }}), 6000) @endif"
            role="status"
            aria-live="polite"
            class="fixed inset-x-0 top-4 z-40 mx-auto w-full max-w-sm px-4"
        >
            <div class="rounded-xl border border-neutral-200 bg-white shadow-lg dark:border-zinc-700 dark:bg-zinc-900 overflow-hidden">
                <div class="px-4 py-3 flex items-center gap-2 border-b border-neutral-100 dark:border-zinc-800">
                    <div class="size-7 rounded-full bg-green-100 flex items-center justify-center dark:bg-green-900/40 shrink-0">
                        <flux:icon.check class="size-4 text-green-700 dark:text-green-400" />
                    </div>
                    <div class="min-w-0 flex-1">
                        <h2 class="font-bold text-neutral-800 dark:text-neutral-100 text-sm">{{ $lastOrderWasKiosk ? 'Pedido do totem '.$lastOrderNumber.' recebido' : 'Comanda '.$lastOrderNumber.' fechada' }}</h2>
                        @if ($lastOrderTotal)
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">Total: R$ {{ number_format($lastOrderTotal, 2, ',', '.') }}</p>
                        @endif
                    </div>
                    <button aria-label="Fechar" wire:click="dismissClosedTabResult" type="button" class="shrink-0 p-1.5 rounded-lg text-neutral-500 hover:bg-neutral-100 dark:hover:bg-zinc-800" title="Fechar">
                        <flux:icon.x-mark class="size-4" />
                    </button>
                </div>
                @if ($changeAmount > 0)
                    <div class="p-4">
                        <div class="w-full bg-amber-50 border border-amber-200 rounded-xl p-3 dark:bg-amber-900/20 dark:border-amber-700 text-center">
                            <p class="text-xs text-amber-800 dark:text-amber-300 mb-1">Troco para o cliente</p>
                            <p class="text-3xl font-bold text-amber-800 dark:text-amber-300">
                                R$ {{ number_format($changeAmount, 2, ',', '.') }}
                            </p>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- ══ Header ══ --}}
    @include('livewire.admin.pdv._terminal-header', ['tabsMode' => true])

    {{-- ══ Voltar pras mesas/comandas: flutuante e sempre alcançável no celular do garçom ══ --}}
    @php $hasActiveTableContext = $openTabOrderId || $selectedTableId; @endphp
    @if ($isWaiter && $hasActiveTableContext && $step !== 'payment')
        <button aria-label="Voltar para as mesas/comandas"
            type="button"
            wire:click="deselectOpenTab"
            title="Voltar para as mesas/comandas"
            class="lg:hidden fixed bottom-20 left-3 z-20 flex items-center justify-center size-11 rounded-full bg-white text-brand-700 shadow-lg border border-brand-300 hover:bg-brand-50 dark:bg-[#131f30] dark:text-brand-300 dark:border-brand-400/70 dark:hover:bg-zinc-800 transition-colors"
        >
            <flux:icon.arrow-left class="size-5" />
        </button>
    @endif

    {{-- Lançamento na comanda, 1024–1279px (menu lateral aberto): categorias viram faixa acima dos
         produtos, senão a grade fica espremida; 3 colunas só a partir de 1280px. --}}
    <div class="flex flex-col flex-1 overflow-hidden relative p-3 gap-3 {{ ! $mesaNotCommitted && ! $tableNeedsChoice ? 'lg:grid lg:grid-cols-[minmax(0,1fr)_21rem] lg:grid-rows-[auto_minmax(0,1fr)] xl:grid-cols-[12rem_minmax(0,1fr)_25rem] xl:grid-rows-[minmax(0,1fr)]' : 'lg:flex-row' }}">

        @if ($mesaNotCommitted)
            {{-- ══ Mapa de Mesas e Salão (com polling ativo para caixa E garçom) ══ --}}
            @php $summary = $this->salonSummary; @endphp
            <div class="flex-1 overflow-y-auto p-1 sm:p-2" @if ($step !== 'payment') wire:poll.10s.visible @endif>
                <div class="w-full space-y-4">

                    {{-- Pedidos do QR da mesa aguardando o garçom (componente próprio, com polling) --}}
                    <livewire:admin.pdv.table-qr-requests :branch-id="$selectedBranchId" :wire:key="'tqr-'.$selectedBranchId" />

                    {{-- Barra de comando compacta do salão: salto rápido por teclado + filtros + KPIs --}}
                    <div class="rounded-xl border border-neutral-200 bg-white p-3 shadow-sm dark:border-zinc-800 dark:bg-zinc-900 space-y-3">
                        <div class="flex flex-col md:flex-row md:items-center gap-3">
                            <div class="flex-1 min-w-0">
                                <label for="pdv-table-search" class="sr-only">Ir para mesa, buscar comanda ou senha do totem</label>
                                <flux:input
                                    id="pdv-table-search"
                                    wire:model.live.debounce.150ms="tableSearch"
                                    x-on:keydown.enter.prevent="if ($event.shiftKey) { $wire.jumpToTable($event.target.value, true) } else { $wire.jumpToTable($event.target.value, false) }"
                                    placeholder="{{ $isWaiter ? 'Ir para mesa (ex: 12 + Enter) ou buscar comanda...' : 'Ir para mesa (12 + Enter; Shift+Enter fecha), comanda ou senha...' }}"
                                    icon="magnifying-glass"
                                    kbd="/"
                                    autocomplete="off"
                                />
                            </div>

                            {{-- KPIs compactos do salão --}}
                            <div class="flex flex-wrap items-center gap-2 text-xs shrink-0">
                                <span class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-100 px-2.5 py-1.5 font-semibold text-neutral-700 dark:bg-zinc-800 dark:text-neutral-200">
                                    <span class="size-2 rounded-full bg-brand-500"></span>
                                    {{ $summary['occupied_tables'] }}/{{ $summary['total_tables'] }} ocupadas
                                </span>
                                @if ($summary['bill_requested_tables'] > 0)
                                    <span class="inline-flex items-center gap-1.5 rounded-lg bg-violet-100 px-2.5 py-1.5 font-semibold text-violet-800 dark:bg-violet-900/40 dark:text-violet-300">
                                        <flux:icon.receipt-percent class="size-3.5" />
                                        {{ $summary['bill_requested_tables'] }} {{ $summary['bill_requested_tables'] === 1 ? 'conta pedida' : 'contas pedidas' }}
                                    </span>
                                @endif
                            </div>
                        </div>

                        {{-- Filtros rápidos de status --}}
                        <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Filtrar mesas">
                            @php
                                $filters = [
                                    ['key' => 'all', 'label' => 'Todas', 'count' => $summary['total_tables'], 'kbd' => 'Alt+1'],
                                    ['key' => 'occupied', 'label' => 'Ocupadas', 'count' => $summary['occupied_tables'], 'kbd' => 'Alt+2'],
                                    ['key' => 'free', 'label' => 'Livres', 'count' => $summary['free_tables'], 'kbd' => 'Alt+3'],
                                ];
                                if ($summary['bill_requested_tables'] > 0) {
                                    $filters[] = ['key' => 'bill_requested', 'label' => 'Conta pedida', 'count' => $summary['bill_requested_tables'], 'kbd' => 'Alt+4'];
                                }
                            @endphp
                            @foreach ($filters as $filter)
                                @php $activeFilter = $tableStatusFilter === $filter['key']; @endphp
                                <button
                                    type="button"
                                    wire:click="$set('tableStatusFilter', '{{ $filter['key'] }}')"
                                    data-pdv-table-filter="{{ $filter['key'] }}"
                                    aria-pressed="{{ $activeFilter ? 'true' : 'false' }}"
                                    class="inline-flex items-center gap-1.5 min-h-9 rounded-lg px-3 py-1.5 text-xs font-semibold transition-colors {{ $activeFilter
                                        ? 'bg-brand-500 text-white shadow-sm dark:bg-brand-400 dark:text-white'
                                        : 'bg-neutral-100 text-neutral-700 hover:bg-neutral-200 dark:bg-zinc-800 dark:text-neutral-300 dark:hover:bg-zinc-700' }}"
                                >
                                    <span>{{ $filter['label'] }}</span>
                                    <span class="rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ $activeFilter ? 'bg-black/15 text-current' : 'bg-white/80 text-neutral-600 dark:bg-zinc-900 dark:text-neutral-300' }}">
                                        {{ $filter['count'] }}
                                    </span>
                                    <x-pdv.kbd>{{ $filter['kbd'] }}</x-pdv.kbd>
                                </button>
                            @endforeach

                            @if (filled($tableSearch) || $tableStatusFilter !== 'all')
                                <button
                                    type="button"
                                    wire:click="$set('tableSearch', ''); $set('tableStatusFilter', 'all')"
                                    class="ml-auto text-xs font-semibold text-neutral-500 hover:text-neutral-800 dark:text-neutral-400 dark:hover:text-neutral-200 px-2 py-1"
                                >
                                    Limpar filtros
                                </button>
                            @endif
                        </div>
                    </div>

                    @error('order')
                        <p role="alert" class="text-xs font-semibold text-red-600 dark:text-red-400 text-center">{{ $message }}</p>
                    @enderror
                    @error('selectedTableId')
                        <p role="alert" class="text-xs font-semibold text-red-600 dark:text-red-400 text-center">{{ $message }}</p>
                    @enderror

                    @if (! $this->branchUsesRegisteredTables)
                        <div class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 dark:border-amber-800 dark:bg-amber-900/20 space-y-2">
                            <p class="text-sm font-semibold text-amber-900 dark:text-amber-200">
                                Esta filial ainda não tem mesas cadastradas.
                            </p>
                            <p class="text-xs text-amber-800 dark:text-amber-300">
                                @if ($isWaiter)
                                    Peça para o responsável pelo caixa cadastrar as mesas antes de abrir uma comanda.
                                @else
                                    Cadastre rapidamente abaixo ou configure todas em
                                    <a href="{{ route('admin.branches.tables', $selectedBranchId) }}" class="underline font-semibold">Filiais &rsaquo; Mesas</a>.
                                @endif
                            </p>
                            @unless ($isWaiter)
                                <form wire:submit="registerTable" class="flex items-center gap-2 pt-1 max-w-xs">
                                    <flux:input wire:model="newTableNumber" type="number" min="1" placeholder="Nº da mesa (ex: 1)" aria-label="Número da nova mesa" size="sm" />
                                    <flux:button type="submit" variant="primary" size="sm">Criar mesa</flux:button>
                                </form>
                                @error('newTableNumber')
                                    <p class="text-xs font-semibold text-red-600 dark:text-red-400">{{ $message }}</p>
                                @enderror
                            @endunless
                        </div>
                    @endif

                    {{-- Fila do Totem aguardando pagamento no caixa --}}
                    @unless ($isWaiter)
                        @if ($this->kioskCounterOrders->isNotEmpty())
                            <section id="pdv-kiosk-section" aria-label="Pedidos do totem aguardando pagamento">
                                <p class="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-emerald-800 dark:text-emerald-300 mb-2">
                                    <flux:icon.device-tablet class="size-3.5" />
                                    Totem — aguardando pagamento no caixa ({{ $this->kioskCounterOrders->count() }})
                                    <x-pdv.kbd>Alt+K</x-pdv.kbd>
                                </p>
                                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6 gap-2.5">
                                    @foreach ($this->kioskCounterOrders as $kioskOrder)
                                        <button
                                            type="button"
                                            wire:key="kiosk-order-{{ $kioskOrder->id }}"
                                            wire:click="proceedToCloseTab({{ $kioskOrder->id }})"
                                            data-pdv-kiosk-card
                                            title="Receber o pedido do totem"
                                            class="rounded-xl border-2 border-emerald-300 bg-emerald-50 p-3 text-left transition-all hover:border-emerald-500 hover:shadow-md active:scale-[0.98] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 dark:border-emerald-800/60 dark:bg-emerald-900/15 flex flex-col gap-0.5"
                                        >
                                            <span class="text-[11px] font-semibold uppercase tracking-wider text-emerald-800 dark:text-emerald-400">Senha</span>
                                            <span class="text-3xl font-black text-neutral-900 dark:text-neutral-100">{{ str_pad((string) $kioskOrder->pickup_code, 3, '0', STR_PAD_LEFT) }}</span>
                                            <span class="text-sm font-bold text-emerald-800 dark:text-emerald-400">R$ {{ number_format($kioskOrder->total, 2, ',', '.') }}</span>
                                            <span class="text-[11px] text-neutral-600 dark:text-neutral-400">
                                                {{ $kioskOrder->consumption === 'to_go' ? 'Para levar' : ($kioskOrder->consumption === 'here' ? 'Comer aqui' : 'Totem') }}
                                                · {{ $kioskOrder->created_at->diffForHumans(short: true) }}
                                            </span>
                                        </button>
                                    @endforeach
                                </div>
                            </section>
                        @endif
                    @endunless

                    {{-- Grid de Mesas com status rico (sem elementos interativos aninhados) --}}
                    @if ($this->filteredTables->isNotEmpty())
                        <section aria-label="Mapa de mesas">
                            <div class="flex items-center justify-between mb-2 gap-2 flex-wrap">
                                <p class="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-neutral-600 dark:text-neutral-300">
                                    <flux:icon.table-cells class="size-3.5 text-brand-600 dark:text-brand-400" />
                                    Mesas ({{ $this->filteredTables->count() }})
                                </p>
                                <div class="flex items-center gap-3">
                                    @if (config('pdv.floor_map_enabled', true))
                                        <div class="inline-flex rounded-lg border border-neutral-200 p-0.5 text-xs dark:border-zinc-700">
                                            <button type="button" wire:click="$set('tableViewMode', 'list')" class="rounded px-2 py-0.5 {{ $tableViewMode === 'list' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}">Grade</button>
                                            <button type="button" wire:click="$set('tableViewMode', 'map')" class="rounded px-2 py-0.5 {{ $tableViewMode === 'map' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}">Mapa</button>
                                        </div>
                                    @endif
                                    <div class="hidden sm:flex items-center gap-3 text-[11px] text-neutral-500 dark:text-neutral-400">
                                        <span class="inline-flex items-center gap-1"><span class="size-2 rounded-full bg-neutral-300 dark:bg-zinc-600"></span> Livre</span>
                                        <span class="inline-flex items-center gap-1"><span class="size-2 rounded-full bg-amber-500"></span> Ocupada</span>
                                        <span class="inline-flex items-center gap-1"><span class="size-2 rounded-full bg-emerald-500"></span> Na produção</span>
                                        <span class="inline-flex items-center gap-1"><span class="size-2 rounded-full bg-violet-500"></span> Conta pedida</span>
                                    </div>
                                </div>
                            </div>

                            @if ($tableViewMode === 'map' && config('pdv.floor_map_enabled', true))
                                <div class="space-y-4">
                                    @foreach ($this->filteredTables->groupBy(fn ($t) => $t->zone ?: 'Salão') as $zoneName => $zoneTables)
                                        <div class="rounded-xl border border-neutral-200 bg-neutral-50/70 p-3 dark:border-zinc-700 dark:bg-zinc-900/40">
                                            <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-500">{{ $zoneName }}</p>
                                            <div class="flex flex-wrap gap-3">
                                                @foreach ($zoneTables as $table)
                                                    @php
                                                        $tableTabs = $tabsByTable->get($table->id, collect());
                                                        $tableOpenCount = $tableTabs->count();
                                                        $tableBalance = (float) $tableTabs->sum(fn ($tab) => $tab->tabBalance());
                                                        $hasBillRequested = $tableTabs->contains(fn ($t) => $t->bill_requested_at !== null);
                                                        $oldestTab = $tableTabs->sortBy('created_at')->first();
                                                        $idleOver30 = $tableOpenCount > 0 && $oldestTab && $oldestTab->updated_at->lt(now()->subMinutes(30));
                                                        $mapTone = match (true) {
                                                            $hasBillRequested => 'border-violet-500 bg-violet-50 dark:bg-violet-950/30',
                                                            $idleOver30 => 'border-amber-500 bg-amber-50 dark:bg-amber-950/30',
                                                            $tableOpenCount > 0 => 'border-brand-500 bg-brand-50 dark:bg-brand-900/25',
                                                            default => 'border-neutral-300 bg-white dark:border-zinc-700 dark:bg-zinc-800',
                                                        };
                                                    @endphp
                                                    <button
                                                        type="button"
                                                        wire:click="openTableCard({{ $table->id }})"
                                                        class="flex min-w-28 flex-col items-center justify-center border-2 p-3 text-center transition hover:shadow {{ $table->shape === 'round' ? 'rounded-full' : 'rounded-xl' }} {{ $mapTone }}"
                                                    >
                                                        <span class="text-sm font-bold">Mesa {{ $table->number }}</span>
                                                        <span class="text-[11px] text-neutral-500">{{ $table->capacity ?: 4 }} lug.</span>
                                                        @if ($tableOpenCount > 0)
                                                            <span class="num mt-1 text-xs font-semibold">R$ {{ number_format($tableBalance, 2, ',', '.') }}</span>
                                                            @if ($oldestTab)
                                                                <span class="text-[10px] text-neutral-500">{{ $oldestTab->created_at->diffForHumans(short: true) }}</span>
                                                            @endif
                                                        @else
                                                            <span class="mt-1 text-[11px] text-neutral-400">Livre</span>
                                                        @endif
                                                    </button>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                            <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-7 gap-3">
                                @foreach ($this->filteredTables as $table)
                                    @php
                                        $tableTabs = $tabsByTable->get($table->id, collect());
                                        $tableOpenCount = $tableTabs->count();
                                        $tableTotal = (float) $tableTabs->sum('total');
                                        $tablePaid = (float) $tableTabs->sum(fn ($tab) => $tab->tabPaidAmount());
                                        $tableSettlementId = $tableTabs->first()?->pdv_table_settlement_id;
                                        if ($tableSettlementId) {
                                            $tablePaid = (float) \App\Models\Order::withoutGlobalScopes()
                                                ->where('company_id', app('current.company')->id)
                                                ->where('branch_id', $selectedBranchId)
                                                ->where('pdv_table_settlement_id', $tableSettlementId)
                                                ->get()->sum(fn ($order) => $order->tabPaidAmount());
                                        }
                                        $tableBalance = (float) $tableTabs->sum(fn ($tab) => $tab->tabBalance());
                                        $hasBillRequested = $tableTabs->contains(fn ($t) => $t->bill_requested_at !== null);
                                        $allSentToProduction = $tableOpenCount > 0 && $tableTabs->every(fn ($t) => $t->production_sent_at !== null);
                                        $oldestTab = $tableTabs->sortBy('created_at')->first();
                                        $singleTab = $tableOpenCount === 1 ? $tableTabs->first() : null;
                                        $singleTabCustomer = $singleTab && str_contains((string) $singleTab->table_label, ' · ')
                                            ? trim(\Illuminate\Support\Str::after((string) $singleTab->table_label, ' · '))
                                            : null;

                                        $cardStateClass = match (true) {
                                            $hasBillRequested => 'border-violet-400 bg-violet-50/80 dark:border-violet-600 dark:bg-violet-950/30',
                                            $tableOpenCount > 0 && $allSentToProduction => 'border-emerald-400 bg-emerald-50/60 dark:border-emerald-500/70 dark:bg-emerald-950/30',
                                            $tableOpenCount > 0 => 'border-brand-400 bg-brand-50/70 dark:border-brand-400/80 dark:bg-brand-900/25',
                                            default => 'border-neutral-200 bg-white hover:border-brand-400 dark:border-[#1e2f4f] dark:bg-[#131f30] dark:hover:border-brand-400',
                                        };
                                    @endphp
                                    <div
                                        wire:key="table-card-{{ $table->id }}"
                                        class="flex flex-col rounded-xl border-2 overflow-hidden transition-all hover:shadow-md {{ $cardStateClass }}"
                                    >
                                        <button
                                            type="button"
                                            wire:click="openTableCard({{ $table->id }})"
                                            data-pdv-table-card
                                            data-table-number="{{ $table->number }}"
                                            class="flex-1 flex flex-col justify-between p-3 text-left active:scale-[0.99] transition-transform focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500"
                                        >
                                            <div class="flex items-start justify-between gap-2 w-full">
                                                <div>
                                                    <span class="block text-[10px] font-bold uppercase tracking-wider text-neutral-500 dark:text-neutral-400">Mesa</span>
                                                    <span class="block text-2xl font-black leading-none text-neutral-900 dark:text-neutral-100">{{ $table->number }}</span>
                                                </div>

                                                @if ($hasBillRequested)
                                                    <span class="inline-flex items-center gap-0.5 rounded-full bg-violet-600 px-2 py-0.5 text-[10px] font-bold text-white shadow-sm">
                                                        <flux:icon.receipt-percent class="size-3" />
                                                        Conta
                                                    </span>
                                                @elseif ($tableOpenCount > 1)
                                                    <span class="rounded-full bg-brand-500 px-2 py-0.5 text-[10px] font-bold text-white dark:bg-brand-400 dark:text-white">
                                                        {{ $tableOpenCount }} comandas
                                                    </span>
                                                @elseif ($tableOpenCount === 1 && $allSentToProduction)
                                                    <span class="inline-flex items-center gap-0.5 rounded-full bg-emerald-600 px-2 py-0.5 text-[10px] font-bold text-white">
                                                        <flux:icon.check class="size-3" />
                                                        Enviada
                                                    </span>
                                                @elseif ($tableOpenCount === 1)
                                                    <span class="rounded-full bg-brand-500 px-2 py-0.5 text-[10px] font-bold text-white dark:bg-brand-400 dark:text-white">
                                                        Aberta
                                                    </span>
                                                @else
                                                    <span class="rounded-full bg-neutral-100 px-2 py-0.5 text-[10px] font-semibold text-neutral-500 dark:bg-zinc-800 dark:text-neutral-400">
                                                        Livre
                                                    </span>
                                                @endif
                                            </div>

                                            @if ($tableOpenCount > 0)
                                                <div class="mt-2.5 pt-2 border-t border-black/5 dark:border-white/10 w-full space-y-0.5">
                                                    <p class="text-sm font-black text-neutral-900 dark:text-neutral-100">
                                                        R$ {{ number_format($tableTotal, 2, ',', '.') }}
                                                    </p>
                                                    @if ($tablePaid > 0)
                                                        <p class="text-[11px] font-bold text-emerald-700 dark:text-emerald-300">
                                                            Pago R$ {{ number_format($tablePaid, 2, ',', '.') }} · Saldo R$ {{ number_format($tableBalance, 2, ',', '.') }}
                                                        </p>
                                                    @endif
                                                    <div class="flex items-center justify-between gap-1 text-[11px] text-neutral-600 dark:text-neutral-400">
                                                        <span class="truncate">
                                                            @if ($singleTabCustomer)
                                                                {{ $singleTabCustomer }}
                                                            @elseif ($tableOpenCount > 1)
                                                                {{ $tableOpenCount }} abertas
                                                            @else
                                                                @php $singleTabUnits = (int) ($singleTab?->items_quantity ?? 0); @endphp
                                                                {{ $singleTabUnits }} {{ $singleTabUnits === 1 ? 'item' : 'itens' }}
                                                            @endif
                                                        </span>
                                                        @if ($oldestTab?->created_at)
                                                            <span class="shrink-0 inline-flex items-center gap-0.5 font-medium" title="Aberta há {{ $oldestTab->created_at->diffForHumans(short: true) }}">
                                                                <flux:icon.clock class="size-3" />
                                                                {{ $oldestTab->created_at->diffForHumans(short: true, parts: 1) }}
                                                            </span>
                                                        @endif
                                                    </div>
                                                </div>
                                            @else
                                                <p class="mt-3 text-[11px] text-neutral-500 dark:text-neutral-400">Toque para abrir</p>
                                            @endif
                                        </button>

                                        {{-- Ação rápida de fechamento no rodapé do card (irmão do botão principal — WCAG válido) --}}
                                        @if (! $isWaiter && $tableOpenCount > 0)
                                            <div class="flex border-t border-black/10 dark:border-white/10 bg-white/70 dark:bg-zinc-900/70">
                                                <button
                                                    type="button"
                                                    wire:click="{{ $tableOpenCount === 1 ? 'proceedToCloseTab('.$singleTab->id.')' : 'proceedToCloseTableTabs('.$table->id.')' }}"
                                                    class="flex-1 min-h-9 px-2 py-1.5 text-xs font-bold text-brand-800 hover:bg-brand-100 dark:text-brand-300 dark:hover:bg-brand-900/30 transition-colors text-center"
                                                    aria-label="Fechar conta da Mesa {{ $table->number }}"
                                                >
                                                    {{ $tableOpenCount === 1 ? 'Fechar conta' : 'Fechar mesa' }}
                                                </button>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                            @endif
                        </section>
                    @elseif ($this->branchUsesRegisteredTables)
                        <div class="rounded-xl border border-dashed border-neutral-300 dark:border-zinc-700 py-12 text-center space-y-2">
                            <flux:icon.table-cells class="size-9 mx-auto text-neutral-400" />
                            <p class="text-sm font-medium text-neutral-600 dark:text-neutral-300">
                                @if (filled($tableSearch) || $tableStatusFilter !== 'all')
                                    Nenhuma mesa corresponde ao filtro atual.
                                @else
                                    Nenhuma mesa livre no momento.
                                @endif
                            </p>
                            @if (filled($tableSearch) || $tableStatusFilter !== 'all')
                                <flux:button size="sm" variant="ghost" wire:click="$set('tableSearch', ''); $set('tableStatusFilter', 'all')">Mostrar todas as mesas</flux:button>
                            @endif
                        </div>
                    @endif
                </div>
            </div>

        @elseif ($tableNeedsChoice)
            {{-- ══ Mesa com 2+ comandas: seletor acessível (sem botões aninhados) + atalhos 1..9, N, F2, Esc ══ --}}
            @php $pickerTable = $this->availableTables->firstWhere('id', $selectedTableId); @endphp
            <div class="flex-1 overflow-y-auto p-3 sm:p-4">
                <div class="w-full max-w-4xl mx-auto space-y-5">
                    <div class="flex items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <button
                                aria-label="Voltar para as mesas"
                                type="button"
                                wire:click="deselectOpenTab"
                                data-pdv-press="back-to-tables"
                                class="shrink-0 size-10 flex items-center justify-center rounded-xl border border-neutral-200 bg-white text-neutral-600 hover:bg-neutral-100 dark:border-zinc-700 dark:bg-zinc-900 dark:hover:bg-zinc-800 dark:text-neutral-300"
                                title="Voltar para as mesas (Esc)"
                            >
                                <flux:icon.arrow-left class="size-5" />
                            </button>
                            <div>
                                <h2 class="text-lg font-bold text-neutral-900 dark:text-neutral-100">Mesa {{ $pickerTable?->number }}</h2>
                                <p class="text-sm text-neutral-500 dark:text-neutral-400">Escolha uma comanda ou abra uma nova.</p>
                            </div>
                        </div>
                        <span class="hidden sm:inline-flex items-center text-xs text-neutral-500 dark:text-neutral-400">
                            Voltar <x-pdv.kbd>Esc</x-pdv.kbd>
                        </span>
                    </div>

                    @if (! $isWaiter && $selectedTableOpenTabs->count() > 1)
                        <button
                            type="button"
                            wire:click="proceedToCloseTableTabs({{ $selectedTableId }})"
                            data-pdv-press="close-table-tabs"
                            class="w-full rounded-xl border-2 border-brand-500 bg-brand-50 dark:border-brand-600 dark:bg-brand-900/20 px-4 py-3 text-sm font-bold text-brand-900 dark:text-brand-200 hover:bg-brand-100 dark:hover:bg-brand-900/40 transition-colors flex items-center justify-center gap-2"
                        >
                            <span>Pagar todas as comandas da mesa ({{ $selectedTableOpenTabs->count() }} · R$ {{ number_format((float) $selectedTableOpenTabs->sum('total'), 2, ',', '.') }})</span>
                            <x-pdv.kbd>F2</x-pdv.kbd>
                        </button>
                    @endif

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                        @foreach ($selectedTableOpenTabs as $tab)
                            <div
                                wire:key="table-choice-tab-{{ $tab->id }}"
                                class="flex flex-col rounded-xl border-2 {{ $tab->bill_requested_at ? 'border-violet-400 bg-violet-50/50 dark:border-violet-600 dark:bg-violet-950/20' : 'border-brand-300 bg-white dark:border-brand-400/60 dark:bg-[#131f30]' }} overflow-hidden shadow-sm transition-all hover:shadow-md"
                            >
                                <button
                                    type="button"
                                    wire:click="selectOpenTab({{ $tab->id }})"
                                    data-pdv-choice-index="{{ $loop->iteration }}"
                                    class="flex-1 p-3.5 text-left hover:bg-brand-50/60 dark:hover:bg-zinc-800/60 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500"
                                >
                                    <div class="flex items-start justify-between gap-2">
                                        <span class="font-bold text-sm text-neutral-900 dark:text-neutral-100 truncate">
                                            {{ $tab->table_label }}
                                        </span>
                                        @if ($loop->iteration <= 9)
                                            <x-pdv.kbd>{{ $loop->iteration }}</x-pdv.kbd>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-lg font-black text-amber-700 dark:text-amber-400">
                                        R$ {{ number_format($tab->total, 2, ',', '.') }}
                                    </p>
                                    @if ($tab->tabPaidAmount() > 0)
                                        <p class="text-xs font-bold text-emerald-700 dark:text-emerald-300">
                                            Pago R$ {{ number_format($tab->tabPaidAmount(), 2, ',', '.') }} · Saldo R$ {{ number_format($tab->tabBalance(), 2, ',', '.') }}
                                        </p>
                                    @endif
                                    <div class="mt-1.5 flex items-center gap-2 text-xs text-neutral-500 dark:text-neutral-400">
                                        @php $tabUnits = (int) ($tab->items_quantity ?? 0); @endphp
                                        <span>{{ $tabUnits }} {{ $tabUnits === 1 ? 'item' : 'itens' }}</span>
                                        @if ($tab->created_at)
                                            <span>· {{ $tab->created_at->diffForHumans(short: true) }}</span>
                                        @endif
                                        @if ($tab->bill_requested_at)
                                            <span class="ml-auto rounded-full bg-violet-600 px-2 py-0.5 text-[10px] font-bold text-white">Conta pedida</span>
                                        @endif
                                    </div>
                                </button>

                                <div class="flex border-t border-neutral-200 dark:border-zinc-800 divide-x divide-neutral-200 dark:divide-zinc-800 bg-neutral-50/70 dark:bg-zinc-900/80">
                                    <button
                                        type="button"
                                        wire:click="requestBill({{ $tab->id }})"
                                        class="flex-1 min-h-10 px-3 py-2 text-xs font-semibold text-violet-700 hover:bg-violet-50 dark:text-violet-300 dark:hover:bg-violet-900/30 transition-colors"
                                    >
                                        Pré-conta
                                    </button>
                                    @unless ($isWaiter)
                                        <button
                                            type="button"
                                            wire:click="proceedToCloseTab({{ $tab->id }})"
                                            class="flex-1 min-h-10 px-3 py-2 text-xs font-bold text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/30 transition-colors"
                                            aria-label="Fechar {{ $tab->table_label }}"
                                        >
                                            Fechar
                                        </button>
                                    @endunless
                                </div>
                            </div>
                        @endforeach

                        <button
                            type="button"
                            wire:click="$set('openingNewTabForTable', true)"
                            data-pdv-press="new-tab-for-table"
                            class="rounded-xl border-2 border-dashed border-brand-400 dark:border-brand-400/70 bg-brand-50/60 dark:bg-brand-900/10 p-4 flex flex-col items-center justify-center gap-1.5 text-brand-800 dark:text-brand-300 hover:border-brand-500 hover:bg-brand-50 transition-all min-h-[7rem]"
                        >
                            <flux:icon.plus-circle class="size-6" />
                            <span class="text-xs font-bold text-center">Nova comanda nesta mesa <x-pdv.kbd>N</x-pdv.kbd></span>
                        </button>
                    </div>
                </div>
            </div>

        @else
            {{-- ══ Categorias: chips horizontais no mobile, coluna fixa no desktop com Alt+0..9 ══ --}}
            <div class="flex w-full shrink-0 flex-col rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900 overflow-hidden">
                <div class="hidden xl:block px-3 py-2.5 border-b border-neutral-100 dark:border-zinc-800 shrink-0">
                    <p class="text-[11px] font-bold text-neutral-500 dark:text-neutral-400 uppercase tracking-wider">Categorias</p>
                </div>
                <div class="flex flex-row xl:flex-col gap-1.5 xl:gap-1 overflow-x-auto xl:overflow-x-visible xl:overflow-y-auto p-2 xl:flex-1">
                    <button
                        type="button"
                        wire:click="selectCategory(null)"
                        data-pdv-cat-index="0"
                        class="shrink-0 xl:w-full xl:shrink flex items-center justify-between gap-2 text-left px-3 py-2 xl:py-2.5 rounded-lg text-sm whitespace-nowrap transition-colors {{ $activeCategoryId === null ? 'bg-brand-500 text-white font-bold shadow-sm dark:bg-brand-400 dark:text-white' : 'bg-neutral-50 xl:bg-transparent text-neutral-700 hover:bg-brand-50 hover:text-brand-800 dark:bg-zinc-800 dark:xl:bg-transparent dark:text-neutral-300 dark:hover:bg-brand-900/20 dark:hover:text-brand-300' }}"
                    >
                        <span>Todos</span>
                        <x-pdv.kbd>Alt+0</x-pdv.kbd>
                    </button>
                    @foreach ($this->categories as $category)
                        <button
                            type="button"
                            wire:click="selectCategory({{ $category->id }})"
                            @if ($loop->iteration <= 9) data-pdv-cat-index="{{ $loop->iteration }}" @endif
                            class="shrink-0 xl:w-full xl:shrink flex items-center justify-between gap-2 text-left px-3 py-2 xl:py-2.5 rounded-lg text-sm whitespace-nowrap transition-colors {{ $activeCategoryId === $category->id ? 'bg-brand-500 text-white font-bold shadow-sm dark:bg-brand-400 dark:text-white' : 'bg-neutral-50 xl:bg-transparent text-neutral-700 hover:bg-brand-50 hover:text-brand-800 dark:bg-zinc-800 dark:xl:bg-transparent dark:text-neutral-300 dark:hover:bg-brand-900/20 dark:hover:text-brand-300' }}"
                        >
                            <span class="truncate">{{ $category->name }}</span>
                            @if ($loop->iteration <= 9)
                                <x-pdv.kbd>Alt+{{ $loop->iteration }}</x-pdv.kbd>
                            @endif
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- ══ Coluna central: Catálogo de Produtos ══ --}}
            <div class="flex flex-col flex-1 min-h-0 min-w-0 overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900 relative lg:col-start-1 lg:row-start-2 xl:col-start-2 xl:row-start-1">

                {{-- Barra de contexto da mesa/comanda ativa (substitui rótulo estático) --}}
                <div class="px-3 sm:px-4 py-2.5 shrink-0 border-b border-neutral-100 bg-white dark:bg-zinc-900 dark:border-zinc-800 flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2 min-w-0">
                        <button
                            type="button"
                            wire:click="deselectOpenTab"
                            data-pdv-press="back-to-tables"
                            aria-label="Voltar para as mesas"
                            class="inline-flex items-center gap-1 min-h-9 px-2.5 rounded-lg border border-neutral-200 text-xs font-semibold text-neutral-700 hover:bg-neutral-100 dark:border-zinc-700 dark:text-neutral-200 dark:hover:bg-zinc-800 transition-colors shrink-0"
                        >
                            <flux:icon.arrow-left class="size-3.5" />
                            <span>Mesas</span>
                            <x-pdv.kbd>Esc</x-pdv.kbd>
                        </button>
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5">
                                <span class="text-sm font-bold text-neutral-900 dark:text-neutral-100 truncate">
                                    @if ($activeTabOrder)
                                        {{ $activeTabOrder->table_label }}
                                    @elseif ($activeTable)
                                        Mesa {{ $activeTable->number }}
                                    @else
                                        Mesa/Comanda
                                    @endif
                                </span>
                                @if ($activeTabOrder?->bill_requested_at)
                                    <span class="shrink-0 rounded-full bg-violet-600 px-2 py-0.5 text-[10px] font-bold text-white">Conta pedida</span>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        @if ($openTabOrderId && $selectedTableId)
                            <button
                                type="button"
                                wire:click="startNewTabOnCurrentTable"
                                data-pdv-press="new-tab-same-table"
                                class="inline-flex items-center gap-1 min-h-9 px-2.5 rounded-lg border border-brand-300 bg-brand-50 text-xs font-semibold text-brand-900 hover:bg-brand-100 dark:border-brand-400/70 dark:bg-brand-900/20 dark:text-brand-300 transition-colors"
                                title="Abrir outra comanda nesta mesma mesa"
                            >
                                <flux:icon.plus class="size-3.5" />
                                <span class="max-sm:sr-only">Nova comanda</span>
                                <x-pdv.kbd>Alt+N</x-pdv.kbd>
                            </button>
                        @endif

                        {{-- Alternar visualização Cards vs Lista Compacta --}}
                        <button
                            type="button"
                            @click="toggleCompactCatalog()"
                            :aria-pressed="compactCatalog ? 'true' : 'false'"
                            :title="compactCatalog ? 'Mostrar cards com foto' : 'Modo lista compacta'"
                            aria-label="Alternar modo compacto do catálogo"
                            class="hidden md:inline-flex items-center gap-1 min-h-9 px-2.5 rounded-lg border border-neutral-200 text-xs font-semibold text-neutral-600 hover:bg-neutral-100 dark:border-zinc-700 dark:text-neutral-300 dark:hover:bg-zinc-800 transition-colors"
                        >
                            <flux:icon.squares-2x2 x-show="compactCatalog" class="size-3.5" />
                            <flux:icon.list-bullet x-show="!compactCatalog" class="size-3.5" />
                            <span x-text="compactCatalog ? 'Cards' : 'Compacto'"></span>
                        </button>
                    </div>
                </div>

                {{-- Busca de produto com suporte a ↑/↓ + Enter e multiplicador qtd*produto --}}
                <div class="px-3 sm:px-4 py-2.5 shrink-0 border-b border-neutral-100 bg-white dark:bg-zinc-900 dark:border-zinc-800">
                    <div class="flex items-center gap-2">
                        <flux:input
                            id="pdv-product-search"
                            wire:model.live.debounce.200ms="search"
                            x-on:input="onProductSearchInput($event)"
                            x-on:keydown.arrow-down.prevent="moveProductHighlight(1)"
                            x-on:keydown.arrow-up.prevent="moveProductHighlight(-1)"
                            x-on:keydown.enter.prevent="launchHighlightedProduct($wire)"
                            placeholder="Buscar produto ou digite 3*nome + Enter..."
                            icon="magnifying-glass"
                            kbd="/"
                            class="flex-1"
                            autocomplete="off"
                        />
                        <span
                            x-show="pendingQtyPrefix > 1"
                            x-cloak
                            class="shrink-0 inline-flex items-center rounded-lg bg-brand-500 px-2.5 py-1.5 text-xs font-black text-white dark:bg-brand-400 dark:text-white"
                            x-text="pendingQtyPrefix + 'x'"
                        ></span>
                    </div>
                    @error('barcode')
                        <p role="alert" class="mt-1.5 text-xs font-semibold text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Grid/Lista de produtos com container queries --}}
                <div class="@container flex-1 overflow-y-auto p-3 sm:p-4 pb-24 lg:pb-4 bg-zinc-50 dark:bg-[#0f1926]/50">
                    @if ($this->products->isEmpty())
                        <div class="text-center py-12 text-neutral-500 dark:text-neutral-400">
                            <flux:icon.shopping-bag class="size-10 mx-auto mb-2 opacity-40" />
                            <p class="text-sm">Nenhum produto disponível</p>
                        </div>
                    @else
                        {{-- Mobile: lista com touch targets de 44px --}}
                        <div class="md:hidden overflow-hidden rounded-xl border border-neutral-200 bg-white dark:border-zinc-800 dark:bg-zinc-900 divide-y divide-neutral-100 dark:divide-zinc-800">
                            @foreach ($this->products as $product)
                                @php
                                    $productData = $this->buildProductDataForSidebar($product);
                                    $hasOptions = $productData !== null;
                                    $stockQty = $this->productStocks[$product->id] ?? null;
                                    $stockOut = $stockQty !== null && $stockQty <= 0;
                                    $inComandaQty = $this->activeTabProductQuantities[$product->id] ?? 0;
                                @endphp
                                <div class="flex items-center gap-3 p-3 {{ $inComandaQty > 0 ? 'bg-amber-50/60 dark:bg-amber-900/10' : '' }}">
                                    <button
                                        type="button"
                                        @if (! $stockOut)
                                            @if ($hasOptions)
                                                @click="addOrOpenOptionSelector(@js($productData), $wire)"
                                            @else
                                                wire:click="addProduct({{ $product->id }})"
                                            @endif
                                        @endif
                                        wire:loading.class="opacity-60"
                                        wire:target="addProduct({{ $product->id }})"
                                        {{ $stockOut ? 'disabled' : '' }}
                                        class="flex flex-1 items-center gap-3 min-w-0 text-left disabled:cursor-not-allowed active:scale-[0.99] transition-transform"
                                    >
                                        <span class="relative block shrink-0">
                                            @if ($product->image_path)
                                                <img
                                                    src="{{ $product->image_url }}"
                                                    alt="{{ $product->name }}"
                                                    class="size-14 rounded-lg object-cover bg-neutral-100 dark:bg-zinc-800 {{ $inComandaQty > 0 ? 'ring-2 ring-amber-600 dark:ring-amber-400' : '' }}"
                                                />
                                            @else
                                                <span class="size-14 rounded-lg bg-neutral-100 flex items-center justify-center dark:bg-zinc-800 {{ $inComandaQty > 0 ? 'ring-2 ring-amber-600 dark:ring-amber-400' : '' }}">
                                                    <flux:icon.shopping-bag class="size-6 text-neutral-400 dark:text-zinc-500" />
                                                </span>
                                            @endif
                                            @if ($inComandaQty > 0)
                                                <span class="absolute -top-1.5 -right-1.5 flex items-center justify-center min-w-5 h-5 px-1 rounded-full bg-brand-500 text-white text-[11px] font-bold shadow dark:bg-brand-400 dark:text-white">
                                                    {{ $inComandaQty }}
                                                </span>
                                            @endif
                                        </span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-sm font-semibold leading-snug text-neutral-900 dark:text-neutral-100 truncate">{{ $product->name }}</span>
                                            <span class="block text-sm font-bold text-amber-700 dark:text-amber-400">R$ {{ number_format($product->effective_price, 2, ',', '.') }}</span>
                                            @if ($stockOut)
                                                <span class="block text-[11px] font-semibold text-red-600 dark:text-red-400">Sem estoque</span>
                                            @elseif ($stockQty !== null && $stockQty <= 5)
                                                <span class="block text-[11px] font-semibold text-amber-700 dark:text-amber-400">Restam {{ $stockQty }}</span>
                                            @endif
                                        </span>
                                    </button>
                                    <button
                                        type="button"
                                        aria-label="Adicionar {{ $product->name }}"
                                        @if (! $stockOut)
                                            @if ($hasOptions)
                                                @click="addOrOpenOptionSelector(@js($productData), $wire)"
                                            @else
                                                wire:click="addProduct({{ $product->id }})"
                                            @endif
                                        @endif
                                        wire:loading.attr="disabled"
                                        wire:target="addProduct({{ $product->id }})"
                                        {{ $stockOut ? 'disabled' : '' }}
                                        class="size-11 shrink-0 rounded-full flex items-center justify-center transition-all {{ $stockOut ? 'bg-neutral-300 text-neutral-500 cursor-not-allowed dark:bg-zinc-700' : 'bg-brand-500 text-white hover:bg-brand-600 active:scale-90 dark:bg-brand-400 dark:text-white' }}"
                                    >
                                        <span class="text-lg font-bold leading-none">+</span>
                                    </button>
                                </div>
                            @endforeach
                        </div>

                        {{-- Desktop/Tablet: Cards responsivos (@container) ou Lista Compacta --}}
                        <div
                            class="hidden md:grid gap-2.5"
                            :class="compactCatalog ? 'grid-cols-1 @lg:grid-cols-2 @2xl:grid-cols-3' : 'grid-cols-2 @md:grid-cols-3 @xl:grid-cols-4 @2xl:grid-cols-5'"
                        >
                            @foreach ($this->products as $product)
                                @php
                                    $productData = $this->buildProductDataForSidebar($product);
                                    $hasOptions = $productData !== null;
                                    $stockQty = $this->productStocks[$product->id] ?? null;
                                    $stockOut = $stockQty !== null && $stockQty <= 0;
                                    $inComandaQty = $this->activeTabProductQuantities[$product->id] ?? 0;
                                @endphp
                                <button
                                    type="button"
                                    wire:key="pdv-prod-{{ $product->id }}"
                                    data-pdv-product-item
                                    data-product-index="{{ $loop->index }}"
                                    data-product-id="{{ $product->id }}"
                                    data-has-options="{{ $hasOptions ? '1' : '0' }}"
                                    @if (! $stockOut)
                                        @if ($hasOptions)
                                            @click="addOrOpenOptionSelector(@js($productData), $wire)"
                                        @else
                                            wire:click="addProduct({{ $product->id }})"
                                        @endif
                                    @endif
                                    wire:loading.class="opacity-60 scale-[0.98]"
                                    wire:target="addProduct({{ $product->id }})"
                                    {{ $stockOut ? 'disabled' : '' }}
                                    :class="{
                                        'flex-row items-center gap-3 p-2.5': compactCatalog,
                                        'flex-col': ! compactCatalog,
                                        'outline-2 outline-brand-600 dark:outline-brand-400': highlightedProductIndex === {{ $loop->index }} && $wire.search !== '',
                                    }"
                                    class="group relative flex overflow-hidden rounded-xl border bg-white text-left transition-all hover:border-brand-500 hover:shadow-sm active:scale-[0.98] disabled:opacity-50 disabled:cursor-not-allowed dark:bg-zinc-900 {{ $inComandaQty > 0 ? 'border-brand-500 ring-1 ring-brand-500 dark:border-brand-400 dark:ring-brand-400' : 'border-neutral-200 dark:border-zinc-800' }}"
                                >
                                    {{-- Imagem (visível no modo Cards) --}}
                                    <span x-show="!compactCatalog" class="relative block w-full shrink-0">
                                        @if ($product->image_path)
                                            <img
                                                src="{{ $product->image_url }}"
                                                alt="{{ $product->name }}"
                                                class="aspect-[4/3] w-full object-cover bg-neutral-100 dark:bg-zinc-800"
                                            />
                                        @else
                                            <span class="aspect-[4/3] w-full bg-neutral-100 flex items-center justify-center dark:bg-zinc-800">
                                                <flux:icon.shopping-bag class="size-6 text-neutral-300 dark:text-zinc-500" />
                                            </span>
                                        @endif
                                        @if ($inComandaQty > 0)
                                            <span class="absolute top-1.5 right-1.5 flex items-center gap-0.5 rounded-full bg-brand-500 text-white text-[11px] font-bold px-2 py-0.5 shadow dark:bg-brand-400 dark:text-white">
                                                <flux:icon.check class="size-3" />
                                                {{ $inComandaQty }}
                                            </span>
                                        @endif
                                        @if ($hasOptions)
                                            <span class="absolute bottom-1.5 left-1.5 rounded-md bg-black/65 px-1.5 py-0.5 text-[10px] font-semibold text-white">Opções</span>
                                        @endif
                                    </span>

                                    <span class="flex flex-1 flex-col min-w-0" :class="compactCatalog ? '' : 'p-2.5 w-full'">
                                        <span class="block text-xs font-semibold leading-snug text-neutral-900 dark:text-neutral-100 line-clamp-2">
                                            {{ $product->name }}
                                        </span>
                                        <span class="mt-1 flex items-center justify-between gap-2">
                                            <span class="text-xs font-bold text-amber-700 dark:text-amber-400">
                                                R$ {{ number_format($product->effective_price, 2, ',', '.') }}
                                            </span>
                                            <span
                                                x-show="compactCatalog && {{ $inComandaQty }} > 0"
                                                class="rounded-full bg-brand-500 text-white text-[10px] font-bold px-1.5 py-0.5 dark:bg-brand-400 dark:text-white"
                                            >{{ $inComandaQty }}x</span>
                                        </span>
                                        @if ($stockOut)
                                            <span class="block text-[11px] font-semibold text-red-600 dark:text-red-400">Sem estoque</span>
                                        @elseif ($stockQty !== null && $stockQty <= 5)
                                            <span class="block text-[11px] font-semibold text-amber-700 dark:text-amber-400">Restam {{ $stockQty }}</span>
                                        @endif
                                    </span>

                                    <span
                                        x-show="compactCatalog"
                                        class="size-8 shrink-0 rounded-full flex items-center justify-center {{ $stockOut ? 'bg-neutral-200 text-neutral-400' : 'bg-brand-500 text-white group-hover:bg-brand-600 dark:bg-brand-400 dark:text-white' }}"
                                    >
                                        <span class="text-sm font-bold leading-none">+</span>
                                    </span>
                                </button>
                            @endforeach
                        </div>
                    @endif

                    @error('stock')
                        <div role="alert" class="mt-3 flex items-center gap-2 bg-red-50 border border-red-200 text-red-700 rounded-xl px-3 py-2 text-sm dark:bg-red-900/20 dark:border-red-700 dark:text-red-300">
                            <flux:icon.exclamation-triangle class="size-4 shrink-0" />
                            {{ $message }}
                        </div>
                    @enderror
                </div>

                {{-- ══ Painel de seleção de opções (overlay com observação do item e atalhos 1..9 + Enter) ══ --}}
                <div
                    x-show="selectingProduct !== null"
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="translate-x-full opacity-0"
                    x-transition:enter-end="translate-x-0 opacity-100"
                    x-transition:leave="transition ease-in duration-150"
                    x-transition:leave-start="translate-x-0 opacity-100"
                    x-transition:leave-end="translate-x-full opacity-0"
                    class="absolute inset-0 z-10 bg-white dark:bg-zinc-900 flex flex-col overflow-hidden"
                    style="display:none"
                >
                    <div class="shrink-0 px-4 py-3 flex items-center gap-3 border-b bg-brand-500 text-white dark:bg-brand-400 dark:text-white dark:border-zinc-700">
                        <button aria-label="Fechar seleção de opções"
                            type="button"
                            @click="selectingProduct = null; pendingSelections = {}; pendingItemNotes = ''"
                            class="p-1.5 rounded-lg hover:bg-black/10 transition-colors"
                        >
                            <flux:icon.chevron-left class="size-5" />
                        </button>
                        <div class="flex-1 min-w-0">
                            <p class="font-bold text-sm truncate" x-text="selectingProduct?.name"></p>
                            <p class="opacity-85 text-xs font-semibold">
                                R$ <span x-text="getTotalWithOptions().toFixed(2).replace('.', ',')"></span>
                                <span x-show="pendingOptionQty > 1" x-text="' · ' + pendingOptionQty + 'x'"></span>
                            </p>
                        </div>
                        <x-pdv.kbd>Esc</x-pdv.kbd>
                    </div>

                    <div class="flex-1 overflow-y-auto px-4 py-4 space-y-5">
                        <template x-if="selectingProduct">
                            <div class="space-y-5">
                                <template x-for="group in selectingProduct.groups" :key="group.id">
                                    <div>
                                        <div class="flex items-center justify-between mb-3">
                                            <div class="flex items-center gap-2.5 min-w-0">
                                                <template x-if="group.image_url">
                                                    <img :src="group.image_url" alt="" class="w-10 h-10 rounded-lg object-cover shrink-0" />
                                                </template>
                                                <div>
                                                    <p class="font-bold text-sm text-neutral-800 dark:text-neutral-100" x-text="group.name"></p>
                                                    <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                                                        <template x-if="group.min_qty > 0">
                                                            <span>Mín. <span class="font-semibold" x-text="group.min_qty"></span> ·</span>
                                                        </template>
                                                        Máximo <span class="font-semibold" x-text="group.total_qty"></span> unidades
                                                    </p>
                                                </div>
                                            </div>
                                            <span class="text-xs font-bold px-2 py-1 rounded-full"
                                                :class="getGroupTotal(group.id) > group.total_qty
                                                    ? 'bg-red-100 text-red-700'
                                                    : groupSatisfied(group)
                                                        ? 'bg-green-100 text-green-700'
                                                        : 'bg-neutral-100 text-neutral-600'">
                                                <span x-text="getGroupTotal(group.id)"></span>/<span x-text="group.total_qty"></span>
                                            </span>
                                        </div>

                                        @include('livewire.admin.pdv._skip-option-group')

                                        <div class="space-y-1.5">
                                            <template x-for="(option, optIndex) in group.options" :key="option.id">
                                                <div class="flex items-center gap-3 p-2.5 rounded-xl border transition-colors"
                                                    :class="option.paused
                                                        ? 'border-amber-100 bg-amber-50 dark:border-amber-900/30 dark:bg-amber-900/10'
                                                        : 'border-neutral-200 bg-neutral-50 dark:border-zinc-700 dark:bg-zinc-800'">
                                                    <template x-if="option.image_url">
                                                        <img :src="option.image_url" alt=""
                                                             class="w-12 h-12 rounded-xl object-cover shrink-0"
                                                             :class="option.paused ? 'grayscale opacity-50' : ''" />
                                                    </template>
                                                    <div class="flex-1 min-w-0">
                                                        <div class="flex items-center gap-1.5 flex-wrap">
                                                            <p class="text-sm font-medium"
                                                                :class="option.paused ? 'text-neutral-400' : 'text-neutral-800 dark:text-neutral-100'"
                                                                x-text="option.name"></p>
                                                            <span x-show="option.paused"
                                                                class="inline-flex items-center gap-0.5 text-[11px] font-semibold px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700">
                                                                Em pausa
                                                            </span>
                                                        </div>
                                                        <p class="text-xs text-neutral-500 mt-0.5 leading-snug"
                                                            x-show="option.description && !option.paused"
                                                            x-html="option.description"></p>
                                                        <p class="text-xs font-semibold text-amber-700 dark:text-amber-400 mt-0.5"
                                                            x-show="option.additional_price > 0 && !option.paused"
                                                            x-text="'+R$ ' + option.additional_price.toFixed(2).replace('.', ',')"></p>
                                                    </div>
                                                    <div class="flex items-center gap-1.5 shrink-0">
                                                        <template x-if="!option.paused && group.fixed">
                                                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300 text-xs font-semibold">
                                                                <span x-text="option.prefilledQty"></span> un.
                                                            </span>
                                                        </template>
                                                        <template x-if="!option.paused && !group.fixed">
                                                            <div class="flex items-center gap-1.5">
                                                                <button
                                                                    type="button"
                                                                    :aria-label="'Diminuir ' + option.name"
                                                                    @click="if ((pendingSelections[group.id]?.[option.id] || 0) > 0) pendingSelections[group.id][option.id]--"
                                                                    class="size-10 sm:size-8 rounded-full bg-brand-100 text-brand-800 dark:bg-brand-900/40 dark:text-brand-300 font-bold text-base flex items-center justify-center">−</button>
                                                                <span class="w-6 text-center text-sm font-bold text-neutral-800 dark:text-neutral-100"
                                                                    x-text="pendingSelections[group.id]?.[option.id] || 0"></span>
                                                                <button
                                                                    type="button"
                                                                    data-pdv-option-plus
                                                                    :aria-label="'Adicionar ' + option.name"
                                                                    @click="if (getGroupTotal(group.id) < group.total_qty && (!option.max_qty || (pendingSelections[group.id]?.[option.id] || 0) < option.max_qty)) { if (!pendingSelections[group.id]) pendingSelections[group.id] = {}; pendingSelections[group.id][option.id] = (pendingSelections[group.id]?.[option.id] || 0) + 1 }"
                                                                    :disabled="getGroupTotal(group.id) >= group.total_qty || (option.max_qty && (pendingSelections[group.id]?.[option.id] || 0) >= option.max_qty)"
                                                                    :class="(getGroupTotal(group.id) >= group.total_qty || (option.max_qty && (pendingSelections[group.id]?.[option.id] || 0) >= option.max_qty)) ? 'bg-neutral-200 text-neutral-400 cursor-not-allowed dark:bg-zinc-700' : 'bg-brand-500 text-white dark:bg-brand-400 dark:text-white'"
                                                                    class="size-10 sm:size-8 rounded-full font-bold text-base flex items-center justify-center">+</button>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </template>

                                {{-- Observação de preparo específica deste item --}}
                                <div class="space-y-1.5 pt-2 border-t border-neutral-100 dark:border-zinc-800">
                                    <label for="pdv-option-item-notes" class="block text-xs font-semibold text-neutral-700 dark:text-neutral-300">
                                        Observação de preparo (opcional)
                                    </label>
                                    <input
                                        id="pdv-option-item-notes"
                                        type="text"
                                        x-model="pendingItemNotes"
                                        maxlength="200"
                                        placeholder="Ex: sem cebola, ponto mal passado, gelo e limão..."
                                        class="w-full rounded-lg border border-neutral-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 px-3 py-2 text-sm text-neutral-800 dark:text-neutral-100 placeholder:text-neutral-400 focus:border-brand-500 focus:ring-1 focus:ring-brand-500 outline-none"
                                    />
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="shrink-0 border-t border-neutral-100 dark:border-zinc-700 px-4 py-3">
                        <button
                            type="button"
                            data-pdv-option-confirm
                            @click="confirmOptions($wire)"
                            :disabled="!canConfirm()"
                            :class="!canConfirm() ? 'opacity-50 cursor-not-allowed' : ''"
                            class="w-full bg-brand-500 hover:bg-brand-500 text-white dark:bg-brand-400 dark:text-white dark:hover:bg-brand-500 font-bold rounded-xl px-4 py-3 transition-colors text-sm"
                        >
                            Adicionar à comanda <x-pdv.kbd>Enter</x-pdv.kbd>
                        </button>
                    </div>
                </div>
            </div>
            {{-- fim coluna central --}}
        @endif

        @unless ($mesaNotCommitted || $tableNeedsChoice)
            {{-- ══ Coluna direita: Comanda Ativa ══ --}}
            <div
                class="shrink-0 flex-col rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900 overflow-hidden lg:flex lg:col-start-2 lg:row-start-1 lg:row-span-2 xl:col-start-3 xl:row-span-1"
                :class="mobileCartOpen ? 'fixed inset-0 z-30 flex rounded-none' : 'hidden'"
            >
                <div class="flex flex-col h-full overflow-hidden">
                    {{-- Cabeçalho da comanda --}}
                    <div class="px-4 py-3 border-b border-neutral-100 dark:border-zinc-800 shrink-0 bg-white dark:bg-zinc-900">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-2 min-w-0">
                                <button aria-label="Voltar ao catálogo"
                                    type="button"
                                    @click="mobileCartOpen = false"
                                    class="lg:hidden shrink-0 size-9 flex items-center justify-center -ml-1.5 rounded-lg text-neutral-500 hover:bg-neutral-100 dark:hover:bg-zinc-800 dark:text-neutral-400"
                                    title="Voltar ao catálogo"
                                >
                                    <flux:icon.chevron-left class="size-5" />
                                </button>
                                <div class="min-w-0">
                                    <p class="text-[11px] font-bold text-neutral-500 dark:text-neutral-400 uppercase tracking-wider">Comanda atual</p>
                                    <h2 class="font-bold text-neutral-900 dark:text-neutral-100 truncate">
                                        @if ($activeTabOrder)
                                            {{ $activeTabOrder->table_label }}
                                        @elseif ($activeTable)
                                            Mesa {{ $activeTable->number }} · aguardando itens
                                        @else
                                            Comanda
                                        @endif
                                    </h2>
                                </div>
                            </div>
                            <button
                                type="button"
                                wire:click="deselectOpenTab"
                                class="shrink-0 min-h-9 px-2.5 rounded-lg text-xs font-semibold text-brand-700 hover:bg-brand-50 dark:text-brand-400 dark:hover:bg-brand-900/20 transition-colors"
                            >
                                Trocar mesa
                            </button>
                        </div>

                        {{-- Barra de ações rápidas da comanda aberta: Pré-conta + Transferir/Unir --}}
                        @if ($openTabOrderId)
                            <div class="mt-2.5 grid grid-cols-2 gap-1.5">
                                <button
                                    type="button"
                                    wire:click="requestBill"
                                    data-pdv-press="request-bill"
                                    class="inline-flex items-center justify-center gap-1 min-h-9 px-2.5 rounded-lg border text-xs font-semibold transition-colors {{ $activeTabOrder?->bill_requested_at
                                        ? 'border-violet-400 bg-violet-50 text-violet-800 dark:border-violet-600 dark:bg-violet-900/30 dark:text-violet-300'
                                        : 'border-neutral-200 bg-neutral-50 text-neutral-700 hover:bg-neutral-100 dark:border-zinc-700 dark:bg-zinc-800 dark:text-neutral-200 dark:hover:bg-zinc-700' }}"
                                    title="Imprimir pré-conta e marcar conta pedida (Alt+B)"
                                >
                                    <flux:icon.receipt-percent class="size-3.5 shrink-0" />
                                    <span>{{ $activeTabOrder?->bill_requested_at ? 'Pré-conta ✓' : 'Pré-conta' }}</span>
                                    <x-pdv.kbd>Alt+B</x-pdv.kbd>
                                </button>
                                <button
                                    type="button"
                                    wire:click="openTransferMergeModal"
                                    data-pdv-press="transfer-merge"
                                    class="inline-flex items-center justify-center gap-1 min-h-9 px-2.5 rounded-lg border border-neutral-200 bg-neutral-50 text-xs font-semibold text-neutral-700 hover:bg-neutral-100 dark:border-zinc-700 dark:bg-zinc-800 dark:text-neutral-200 dark:hover:bg-zinc-700 transition-colors"
                                    title="Transferir para outra mesa ou unir com outra comanda (Alt+U)"
                                >
                                    <flux:icon.arrows-right-left class="size-3.5 shrink-0" />
                                    <span>Transferir/Unir</span>
                                    <x-pdv.kbd>Alt+U</x-pdv.kbd>
                                </button>
                            </div>
                        @endif
                    </div>

                    {{-- Região rolável do meio (o footer fica FORA dela) --}}
                    <div class="flex-1 min-h-0 overflow-y-auto flex flex-col">

                        {{-- Nome opcional do cliente antes do 1º item --}}
                        @if ($selectedTableId && ! $openTabOrderId)
                            <div class="px-4 pt-3 pb-2 shrink-0 bg-white dark:bg-zinc-900 border-b border-neutral-100 dark:border-zinc-800">
                                <label for="pdv-tab-customer-name-input" class="block text-[11px] font-semibold text-neutral-500 dark:text-neutral-400 mb-1">
                                    Identificar cliente (opcional) <x-pdv.kbd>Alt+C</x-pdv.kbd>
                                </label>
                                <input
                                    id="pdv-tab-customer-name-input"
                                    type="text"
                                    wire:model="tabCustomerName"
                                    placeholder="Nome do cliente (opcional)"
                                    maxlength="40"
                                    class="w-full rounded-lg border border-neutral-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-3 py-2 text-sm text-neutral-800 dark:text-neutral-100 placeholder:text-neutral-400 focus:border-brand-500 focus:ring-1 focus:ring-brand-500 outline-none"
                                />
                            </div>
                        @endif

                        {{-- Observação de preparo da comanda (acessível ANTES de enviar à cozinha/bar!) --}}
                        <div class="px-4 py-2 shrink-0 bg-neutral-50/70 dark:bg-zinc-900/60 border-b border-neutral-100 dark:border-zinc-800">
                            <form wire:submit="saveTabNotes" class="flex items-center gap-1.5">
                                <label for="pdv-tab-notes-input" class="sr-only">Observação de preparo da comanda</label>
                                <input
                                    id="pdv-tab-notes-input"
                                    type="text"
                                    wire:model="notes"
                                    maxlength="300"
                                    placeholder="Obs. para cozinha/bar (Alt+O)..."
                                    class="flex-1 min-w-0 rounded-lg border border-neutral-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-2.5 py-1.5 text-xs text-neutral-800 dark:text-neutral-100 placeholder:text-neutral-400 focus:border-brand-500 focus:ring-1 focus:ring-brand-500 outline-none"
                                />
                                @if ($openTabOrderId)
                                    <button
                                        type="submit"
                                        class="shrink-0 min-h-8 px-2.5 rounded-lg bg-neutral-200 hover:bg-neutral-300 text-neutral-800 dark:bg-zinc-700 dark:hover:bg-zinc-600 dark:text-neutral-100 text-xs font-semibold transition-colors"
                                    >
                                        Salvar
                                    </button>
                                @endif
                            </form>
                        </div>

                        @error('order')
                            <p role="alert" class="mx-4 mt-3 text-xs font-semibold text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                        @error('stock')
                            <p role="alert" class="mx-4 mt-3 text-xs font-semibold text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror

                        <div x-ref="itemsSection" class="flex-1 overflow-y-auto divide-y divide-neutral-100 bg-white dark:divide-zinc-800 dark:bg-zinc-900">
                            @forelse ($this->activeTabItems as $tabItem)
                                @php
                                    $sentQty = max((int) $tabItem->kitchen_sent_quantity, (int) $tabItem->bar_sent_quantity);
                                    $pendingQty = max(0, $tabItem->quantity - $sentQty);
                                @endphp
                                <div wire:key="tab-item-{{ $tabItem->id }}" class="px-3 py-2.5 text-sm hover:bg-neutral-50 dark:hover:bg-zinc-800/60 transition-colors">
                                    <div class="flex items-start justify-between gap-2 mb-1">
                                        <div class="min-w-0">
                                            <p class="text-neutral-900 dark:text-neutral-100 font-semibold leading-snug">{{ $tabItem->product_name }}</p>
                                            @if (! empty($tabItem->options))
                                                <div class="mt-0.5 space-y-0.5">
                                                    @foreach ($tabItem->options as $optGroup)
                                                        @foreach ($optGroup['selections'] ?? [] as $optSel)
                                                            <p class="text-[11px] text-neutral-500 dark:text-neutral-400">
                                                                · {{ $optSel['qty'] ?? 1 }}x {{ $optSel['name'] ?? '' }}
                                                            </p>
                                                        @endforeach
                                                    @endforeach
                                                </div>
                                            @endif
                                        </div>

                                        {{-- Status incremental de produção do item --}}
                                        @if ($pendingQty > 0 && $sentQty > 0)
                                            <span class="shrink-0 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300 px-2 py-0.5 text-[10px] font-bold">
                                                +{{ $pendingQty }} novo
                                            </span>
                                        @elseif ($pendingQty > 0)
                                            <span class="shrink-0 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300 px-2 py-0.5 text-[10px] font-bold">
                                                Novo
                                            </span>
                                        @else
                                            <span class="shrink-0 rounded-full bg-emerald-100 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-300 px-2 py-0.5 text-[10px] font-bold">
                                                Enviado
                                            </span>
                                        @endif
                                    </div>

                                    {{-- Observação inline por item --}}
                                    @if ($editingItemNotesId === $tabItem->id)
                                        <form wire:submit="saveItemNotes" class="flex items-center gap-1.5 my-1.5">
                                            <input
                                                type="text"
                                                wire:model="editingItemNotesInput"
                                                placeholder="Ex: sem cebola, ponto..."
                                                maxlength="250"
                                                aria-label="Observação de {{ $tabItem->product_name }}"
                                                class="flex-1 min-w-0 rounded-lg border border-amber-400 bg-white dark:bg-zinc-900 px-2 py-1 text-xs text-neutral-800 dark:text-neutral-100 outline-none"
                                            />
                                            <button type="submit" class="px-2 py-1 rounded-lg bg-brand-500 text-white text-xs font-semibold dark:bg-brand-400 dark:text-white">OK</button>
                                            <button type="button" wire:click="cancelEditItemNotes" aria-label="Cancelar edição da observação" class="px-1.5 py-1 text-xs text-neutral-500">✕</button>
                                        </form>
                                    @elseif (filled($tabItem->notes))
                                        <button
                                            type="button"
                                            wire:click="startEditItemNotes({{ $tabItem->id }})"
                                            class="mb-1.5 inline-flex items-center gap-1 rounded-md bg-brand-50 px-2 py-0.5 text-[11px] font-medium text-brand-900 hover:bg-brand-100 dark:bg-brand-900/20 dark:text-brand-300"
                                        >
                                            <flux:icon.pencil-square class="size-3 shrink-0" />
                                            <span>Obs: {{ $tabItem->notes }}</span>
                                        </button>
                                    @endif

                                    <div class="flex items-center justify-between gap-2">
                                        <div class="flex items-center gap-1 shrink-0">
                                            <button
                                                type="button"
                                                aria-label="Diminuir quantidade de {{ $tabItem->product_name }}"
                                                wire:click="updateTabItemQuantity({{ $tabItem->id }}, {{ $tabItem->quantity - 1 }})"
                                                class="size-10 rounded-full border flex items-center justify-center text-neutral-600 hover:bg-red-50 hover:text-red-600 hover:border-red-300 active:scale-90 transition-colors dark:border-zinc-600 dark:text-neutral-300"
                                            >
                                                <span class="text-lg font-bold leading-none">−</span>
                                            </button>
                                            <span class="w-6 text-center font-bold text-neutral-900 dark:text-neutral-100">{{ $tabItem->quantity }}</span>
                                            <button
                                                type="button"
                                                aria-label="Aumentar quantidade de {{ $tabItem->product_name }}"
                                                wire:click="updateTabItemQuantity({{ $tabItem->id }}, {{ $tabItem->quantity + 1 }})"
                                                class="size-10 rounded-full border flex items-center justify-center text-neutral-600 hover:bg-green-50 hover:text-green-600 hover:border-green-300 active:scale-90 transition-colors dark:border-zinc-600 dark:text-neutral-300"
                                            >
                                                <span class="text-lg font-bold leading-none">+</span>
                                            </button>
                                        </div>
                                        <div class="flex items-center gap-1 shrink-0">
                                            <span class="text-right font-bold text-neutral-900 dark:text-neutral-100 mr-1">R$ {{ number_format($tabItem->subtotal, 2, ',', '.') }}</span>
                                            <button
                                                type="button"
                                                wire:click="startEditItemNotes({{ $tabItem->id }})"
                                                class="size-9 rounded-full flex items-center justify-center text-neutral-400 hover:bg-brand-50 hover:text-brand-700 dark:hover:bg-brand-900/20 dark:hover:text-brand-300 transition-colors"
                                                title="Adicionar/editar observação deste item"
                                                aria-label="Observação de {{ $tabItem->product_name }}"
                                            >
                                                <flux:icon.pencil-square class="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                wire:click="removeTabItem({{ $tabItem->id }})"
                                                wire:confirm="{{ $tabItem->product_name }} sai da comanda agora."
                                                data-confirm-title="Remover item da comanda?"
                                                data-confirm-action="Remover"
                                                data-confirm-variant="danger"
                                                class="size-9 rounded-full flex items-center justify-center text-neutral-400 hover:bg-red-50 hover:text-red-600 dark:text-neutral-500 dark:hover:bg-red-900/20 dark:hover:text-red-400 transition-colors"
                                                title="Remover item"
                                                aria-label="Remover {{ $tabItem->product_name }}"
                                            >
                                                <flux:icon.x-mark class="size-5" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            @empty
                                <div class="flex-1 flex items-center justify-center py-14 px-4 text-neutral-500 dark:text-neutral-400 bg-zinc-50 dark:bg-[#0f1926]/40">
                                    <div class="text-center">
                                        <flux:icon.shopping-cart class="size-10 mx-auto mb-2 opacity-40" />
                                        <p class="text-sm font-medium">Nenhum item lançado ainda</p>
                                        <p class="text-xs mt-1 text-neutral-500 dark:text-neutral-400">Toque num produto ou use <x-pdv.kbd>/</x-pdv.kbd> para buscar e lançar</p>
                                    </div>
                                </div>
                            @endforelse
                        </div>
                    </div>
                    {{-- fim da região rolável do meio --}}

                    @if ($openTabOrderId)
                        @php $pendingUnits = $this->activeTabPendingUnits; @endphp
                        <div class="border-t border-neutral-100 px-4 py-3.5 space-y-2.5 bg-zinc-50 dark:border-zinc-800 dark:bg-[#0f1926]/70 shrink-0">
                            @if ($activeTabOrder)
                                <div class="space-y-1 text-xs">
                                    <div class="flex justify-between items-center text-neutral-600 dark:text-neutral-400">
                                        <span>Subtotal</span>
                                        <span>R$ {{ number_format($activeTabOrder->subtotal, 2, ',', '.') }}</span>
                                    </div>
                                    @if ($activeTabOrder->service_fee > 0)
                                        <div class="flex justify-between items-center text-neutral-600 dark:text-neutral-400">
                                            <span>Taxa de serviço</span>
                                            <span>+ R$ {{ number_format($activeTabOrder->service_fee, 2, ',', '.') }}</span>
                                        </div>
                                    @endif
                                    @if ($activeTabOrder->couvert_fee > 0)
                                        <div class="flex justify-between items-center text-neutral-600 dark:text-neutral-400">
                                            <span>Couvert artístico</span>
                                            <span>+ R$ {{ number_format($activeTabOrder->couvert_fee, 2, ',', '.') }}</span>
                                        </div>
                                    @endif
                                    @if ($activeTabOrder->manual_discount > 0)
                                        <div class="flex justify-between items-center text-green-700 dark:text-green-400">
                                            <span>Desc. manual</span>
                                            <span>− R$ {{ number_format($activeTabOrder->manual_discount, 2, ',', '.') }}</span>
                                        </div>
                                    @endif
                                </div>
                            @endif
                            <div class="flex justify-between items-end rounded-xl bg-white border border-neutral-200 px-3 py-2.5 dark:bg-zinc-900 dark:border-zinc-800">
                                <span class="text-xs font-semibold text-neutral-500 dark:text-neutral-400">Total da comanda</span>
                                <span class="text-2xl font-black text-neutral-900 dark:text-neutral-100">
                                    R$ {{ number_format($activeTabOrder?->total ?? 0, 2, ',', '.') }}
                                </span>
                            </div>

                            @if ($pendingUnits > 0)
                                <flux:button id="pdv-finalize-tab-btn" wire:click="finalizeOrder" variant="filled" size="base" class="w-full h-11 text-sm font-bold" icon="printer">
                                    Enviar à produção ({{ $pendingUnits }} {{ $pendingUnits === 1 ? 'novo' : 'novos' }}) <x-pdv.kbd>F10</x-pdv.kbd>
                                </flux:button>
                            @else
                                <flux:button id="pdv-finalize-tab-btn" wire:click="finalizeOrder(true)" variant="outline" size="base" class="w-full h-11 text-sm font-semibold" icon="printer">
                                    Reenviar à produção <x-pdv.kbd>F10</x-pdv.kbd>
                                </flux:button>
                            @endif

                            @if ($activeTabOrder && $activeTabOrder->tabPaidAmount() > 0)
                                <div class="grid grid-cols-2 gap-2 text-xs">
                                    <div class="rounded-lg bg-emerald-50 px-3 py-2 dark:bg-emerald-900/20"><span class="block text-emerald-700 dark:text-emerald-300">Já pago</span><strong>R$ {{ number_format($activeTabOrder->tabPaidAmount(), 2, ',', '.') }}</strong></div>
                                    <div class="rounded-lg bg-brand-50 px-3 py-2 dark:bg-brand-900/20"><span class="block text-brand-700 dark:text-brand-300">Saldo</span><strong>R$ {{ number_format($activeTabOrder->tabBalance(), 2, ',', '.') }}</strong></div>
                                </div>
                            @endif

                            @unless ($isWaiter)
                                <flux:button id="pdv-proceed-payment-btn" data-pdv-press="receive-tab-part" wire:click="proceedToCloseTab({{ $openTabOrderId }})" variant="primary" size="base" class="w-full h-12 text-base font-bold">
                                    Receber e fechar <x-pdv.kbd>F2</x-pdv.kbd><span class="sr-only">Alt+E</span>
                                </flux:button>
                            @endunless
                        </div>
                    @endif
                </div>
            </div>
        @endunless

        {{-- ══ Barra flutuante da comanda (mobile) com contraste WCAG AA ══ --}}
        @if ($step !== 'payment' && ! $tableNeedsChoice && ($openTabOrderId || $selectedTableId))
            <div
                x-show="!mobileCartOpen && selectingProduct === null"
                class="lg:hidden fixed inset-x-3 bottom-3 z-20 flex items-center justify-between gap-3 rounded-xl bg-brand-500 px-4 py-3 text-white shadow-lg shadow-brand-500/30 dark:bg-brand-400 dark:text-white"
            >
                <div class="min-w-0">
                    <p class="text-xs font-semibold opacity-90 truncate">
                        {{ $activeTabOrder ? $activeTabOrder->table_label : 'Mesa '.$activeTable?->number }}
                    </p>
                    <p class="text-lg font-black leading-none">
                        R$ {{ number_format($activeTabOrder?->total ?? 0, 2, ',', '.') }}
                    </p>
                </div>
                <button
                    type="button"
                    @click="mobileCartOpen = true"
                    class="relative shrink-0 inline-flex items-center gap-2 rounded-lg bg-black/15 px-4 py-2.5 text-sm font-bold hover:bg-black/25 transition-colors"
                >
                    <span class="relative">
                        <flux:icon.shopping-cart class="size-4" />
                        @php $activeTabItemCount = $this->activeTabItems->sum('quantity'); @endphp
                        @if ($activeTabItemCount > 0)
                            <span class="absolute -top-2 -right-2 flex items-center justify-center min-w-[1.1rem] h-[1.1rem] rounded-full bg-white text-amber-700 text-[11px] font-black leading-none px-0.5 dark:bg-zinc-900 dark:text-amber-400">
                                {{ $activeTabItemCount }}
                            </span>
                        @endif
                    </span>
                    Ver comanda
                </button>
            </div>
        @endif

        {{-- ══ Modal: Transferir Mesa / Unir Comandas ══ --}}
        @if ($showTransferMergeModal && $openTabOrderId)
            <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" data-pdv-blocking role="dialog" aria-modal="true" aria-labelledby="pdv-transfer-merge-title">
                <div class="w-full max-w-lg rounded-2xl border border-neutral-200 bg-white p-5 shadow-2xl dark:border-zinc-700 dark:bg-zinc-900 space-y-5">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 id="pdv-transfer-merge-title" class="text-base font-bold text-neutral-900 dark:text-neutral-100">
                                Transferir ou unir {{ $activeTabOrder?->table_label }}
                            </h2>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                                Mova esta comanda para outra mesa ou junte os itens em outra comanda aberta.
                            </p>
                        </div>
                        <button type="button" wire:click="closeTransferMergeModal" aria-label="Fechar" class="p-1.5 rounded-lg text-neutral-400 hover:bg-neutral-100 dark:hover:bg-zinc-800">
                            <flux:icon.x-mark class="size-5" />
                        </button>
                    </div>

                    {{-- Transferir para outra mesa --}}
                    <div class="space-y-2.5 rounded-xl border border-neutral-200 p-3.5 dark:border-zinc-800">
                        <p class="text-xs font-bold uppercase tracking-wider text-neutral-600 dark:text-neutral-300">Transferir para outra mesa</p>
                        <div class="flex gap-2">
                            <flux:select wire:model="transferTargetTableId" class="flex-1" aria-label="Mesa de destino">
                                <flux:select.option value="">Escolha a mesa de destino...</flux:select.option>
                                @foreach ($this->availableTables as $t)
                                    @if ($t->id !== $activeTabOrder?->restaurant_table_id)
                                        @php $tCount = $tabsByTable->get($t->id, collect())->count(); @endphp
                                        <flux:select.option value="{{ $t->id }}">
                                            Mesa {{ $t->number }}{{ $tCount > 0 ? " ({$tCount} aberta".($tCount > 1 ? 's' : '').')' : ' (Livre)' }}
                                        </flux:select.option>
                                    @endif
                                @endforeach
                            </flux:select>
                            <flux:button wire:click="transferActiveTab" variant="primary" size="sm">Transferir</flux:button>
                        </div>
                        @error('transferTargetTableId')
                            <p class="text-xs font-semibold text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    {{-- Unir com outra comanda aberta --}}
                    <div class="space-y-2.5 rounded-xl border border-neutral-200 p-3.5 dark:border-zinc-800">
                        <p class="text-xs font-bold uppercase tracking-wider text-neutral-600 dark:text-neutral-300">Unir itens em outra comanda aberta</p>
                        @if ($this->mergeableTabs->isEmpty())
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">Não há outra comanda aberta nesta filial para unir.</p>
                        @else
                            <div class="flex gap-2">
                                <flux:select wire:model="mergeTargetOrderId" class="flex-1" aria-label="Comanda de destino">
                                    <flux:select.option value="">Escolha a comanda de destino...</flux:select.option>
                                    @foreach ($this->mergeableTabs as $otherTab)
                                        <flux:select.option value="{{ $otherTab->id }}">
                                            {{ $otherTab->table_label }} — R$ {{ number_format($otherTab->total, 2, ',', '.') }}
                                        </flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:button wire:click="mergeActiveTabIntoTarget" variant="filled" size="sm">Unir</flux:button>
                            </div>
                            <p class="text-[11px] text-neutral-500 dark:text-neutral-400">
                                Todos os itens desta comanda serão movidos para a comanda escolhida (sem duplicar baixa de estoque).
                            </p>
                        @endif
                        @error('mergeTargetOrderId')
                            <p class="text-xs font-semibold text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="flex justify-end">
                        <flux:button wire:click="closeTransferMergeModal" variant="ghost" size="sm">Fechar <x-pdv.kbd>Esc</x-pdv.kbd></flux:button>
                    </div>
                </div>
            </div>
        @endif

        {{-- ══ Modal de Pagamento / Fechamento ══ --}}
        @if ($step === 'payment')
            @php $isKioskClosing = ! $closingTableId && $this->closingTabOrder?->channel === \App\Enums\OrderChannel::Totem->value; @endphp
            <div class="pdv-checkout fixed inset-0 z-30 flex items-center justify-center overscroll-contain bg-amber-950/70 p-3 outline-none lg:p-6"
                 x-trap.noautofocus="true" x-init="focusCheckout($el)" data-pdv-modal tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="pdv-checkout-title"
                 @if ($tabPendingPaymentId) wire:poll.2s="pollTabPayment" @endif>
                <div class="flex max-h-full w-full max-w-6xl flex-col overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-2xl dark:border-zinc-800 dark:bg-zinc-900">
                    @include('livewire.admin.pdv._checkout-header', [
                        'checkoutTitle' => $closingTableId
                            ? 'Pagar mesa: '.$this->closingTableOrders->count().' comanda(s)'
                            : ($isKioskClosing
                                ? 'Receber pedido do totem: senha '.str_pad((string) $this->closingTabOrder?->pickup_code, 3, '0', STR_PAD_LEFT)
                                : 'Receber e fechar: '.$this->openTabs->firstWhere('id', $closingTabOrderId)?->table_label),
                        'checkoutContext' => $unifiedTabCheckout ? 'checkout-tab-unified' : ($sequentialTablePayment ? 'checkout-table' : ($sequentialTabSplit ? 'checkout-tab-split' : 'checkout')),
                        'checkoutHideStaff' => $isKioskClosing,
                        'checkoutCompact' => $unifiedTabCheckout || $closingTableId,
                    ])

                    <div class="flex min-h-0 flex-1 flex-col overflow-hidden xl:flex-row">
                        <div data-pdv-checkout-fields class="flex-1 min-h-0 min-w-0 overflow-y-auto space-y-5 p-4 lg:p-5">
                            @if ($unifiedTabCheckout)
                                @include('livewire.admin.pdv._tab-item-payment')
                                @if ($pending = $this->pendingTabPayment)
                                    <div role="status" class="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-3 dark:border-amber-800 dark:bg-amber-900/20">
                                        <p class="font-semibold">{{ $pending->status === 'pending' ? 'Aguardando maquininha' : 'Confira a cobrança' }} · R$ {{ number_format($pending->amount, 2, ',', '.') }}</p>
                                        <p class="text-sm">{{ $pending->terminal_message }}</p>
                                        @if ($pending->status === 'pending')
                                            <div class="flex flex-wrap gap-2"><flux:button data-pdv-press="terminal-cancel" aria-keyshortcuts="Alt+K" wire:click="cancelPendingTabPayment" variant="outline" class="min-h-11">Cancelar na máquina <x-pdv.kbd>Alt+K</x-pdv.kbd></flux:button><flux:button data-pdv-press="terminal-not-paid" aria-keyshortcuts="Alt+B" wire:click="confirmTabPaymentNotPaid" variant="ghost" class="min-h-11">Conferi: não pagou <x-pdv.kbd>Alt+B</x-pdv.kbd></flux:button></div>
                                        @endif
                                    </div>
                                @endif
                            @endif
                            @if ($isKioskClosing)
                                <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 dark:border-emerald-800 dark:bg-emerald-900/20">
                                    <p class="text-xs text-emerald-800 dark:text-emerald-300">
                                        Pedido do totem: o cliente pediu para pagar no caixa. Ao confirmar, o pedido vai para a cozinha e a senha é liberada. Valor fixado pelo totem, sem desconto manual.
                                    </p>
                                    @if ($kioskCoupon = $this->closingTabOrder?->coupon)
                                        <p class="mt-1 text-xs font-semibold text-emerald-800 dark:text-emerald-300">
                                            Cupom {{ $kioskCoupon->code }}{{ (float) $this->closingTabOrder->discount > 0 ? ': − R$ '.number_format((float) $this->closingTabOrder->discount, 2, ',', '.').' já descontado do total' : '' }}.
                                            @if ($kioskCoupon->payment_method) Vale só no {{ $kioskCoupon->paymentMethodLabel() }}. @endif
                                        </p>
                                    @endif
                                </div>
                            @endif

                            @if ($sequentialTablePayment)
                                <nav aria-label="Comandas desta mesa" class="space-y-2">
                                    <p class="text-sm font-bold">Recebendo a mesa inteira</p>
                                    <div class="flex flex-wrap gap-2">
                                        <span aria-current="true" class="rounded-lg border border-purple-700 bg-purple-50 px-3 py-2 text-sm font-bold text-purple-900 dark:bg-purple-950 dark:text-purple-100">Mesa inteira</span>
                                        @foreach ($this->closingTableOrders as $scopeTab)
                                            <button type="button" data-pdv-scope-tab wire:click="switchTableCheckoutToTab({{ $scopeTab->id }})" wire:loading.attr="disabled" @disabled((bool) $pendingTableChargeId)
                                                class="min-h-11 rounded-lg border border-neutral-300 px-3 py-2 text-left text-sm focus-visible:outline focus-visible:outline-2 dark:border-neutral-600"><span class="block font-bold">{{ $scopeTab->table_label }}</span><span>Escolher produtos desta comanda</span></button>
                                        @endforeach
                                    </div>
                                </nav>
                                <div class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-800 dark:bg-amber-900/20">
                                    <p class="text-sm font-semibold text-amber-900 dark:text-amber-200">Receber uma pessoa por vez</p>
                                    <p class="mt-1 text-xs text-amber-800 dark:text-amber-300">Escolha os produtos ou informe o valor de quem paga agora. O restante fica aberto para a próxima pessoa.</p>
                                    <p class="mt-2 text-sm font-semibold">Já recebido: R$ {{ number_format($checkoutPaid, 2, ',', '.') }} · Saldo: R$ {{ number_format($this->cartTotalAfterDiscount, 2, ',', '.') }}</p>
                                    <div class="mt-3 space-y-3" @if ($pendingTableChargeId) wire:poll.2s="pollCombinedTableCharge" @endif>
                                        @if ($pendingTableChargeId)
                                            <p role="status" class="text-sm font-semibold">Aguardando confirmação da maquininha. Não receba outra pessoa ainda. Se houver divergência, abra Conciliar maquininha.</p>
                                        @else
                                            @include('livewire.admin.pdv._table-item-payment')
                                            <flux:input wire:model="tablePaymentAmount" data-pdv-table-amount data-pdv-current-amount data-pdv-field="current-amount" type="number" min="0.01" step="0.01" :readonly="$tablePaymentMode === 'items'" :label="$tablePaymentMode === 'items' ? 'Total dos produtos selecionados' : 'Valor que esta pessoa paga agora'" />
                                            <flux:radio.group wire:model.live="tablePaymentMethod" variant="segmented" class="w-full flex-wrap" aria-label="Forma deste pagamento">
                                                @if (in_array('cash', $this->availablePaymentMethods, true)) <flux:radio value="cash" data-pdv-method="cash">Dinheiro <x-pdv.kbd>F7</x-pdv.kbd></flux:radio> @endif
                                                @if (in_array('pix', $this->availablePaymentMethods, true)) <flux:radio value="pix" data-pdv-method="pix">Pix <x-pdv.kbd>F8</x-pdv.kbd></flux:radio> @endif
                                                @if (in_array('credit_card', $this->availablePaymentMethods, true))
                                                    <flux:radio value="credit" data-pdv-method="credit_card" data-pdv-card-method="credit">Crédito <x-pdv.kbd>F9</x-pdv.kbd></flux:radio>
                                                    <flux:radio value="debit" data-pdv-card-method="debit">Débito <x-pdv.kbd>F4</x-pdv.kbd></flux:radio>
                                                @endif
                                            </flux:radio.group>
                                            @if ($tablePaymentMethod !== 'cash')
                                                @if ($this->integratedTerminals->isNotEmpty())
                                                    <flux:radio.group wire:model.live="tablePaymentChannel" variant="segmented" class="w-full" aria-label="Como cobrar">
                                                        <flux:radio value="integrated" data-pdv-cycle="channel">Maquininha integrada <x-pdv.kbd>Alt+M</x-pdv.kbd></flux:radio>
                                                        <flux:radio value="manual" data-pdv-cycle="channel">Registrar manualmente <x-pdv.kbd>Alt+M</x-pdv.kbd></flux:radio>
                                                    </flux:radio.group>
                                                @endif
                                                <p class="text-xs text-neutral-600 dark:text-neutral-300">{{ $tablePaymentChannel === 'integrated' ? 'O valor será enviado à maquininha. Aguarde a aprovação antes de receber a próxima pessoa.' : 'Confirme somente após receber. Este registro não envia cobrança à maquininha.' }}</p>
                                                @if ($tablePaymentChannel === 'manual' && in_array($tablePaymentMethod, ['credit', 'debit'], true))
                                                    @include('livewire.admin.pdv._card-details-fields', ['model' => 'cardDetails', 'card' => $cardDetails, 'hideType' => true])
                                                @endif
                                            @endif
                                            @if ($tablePaymentMethod !== 'cash' && $tablePaymentChannel === 'integrated' && $this->integratedTerminals->count() > 1)
                                                <flux:select wire:model.live="cardTerminalId" label="Maquininha">
                                                    @foreach ($this->integratedTerminals as $terminal)
                                                        <flux:select.option :value="$terminal->id">{{ $terminal->name }}</flux:select.option>
                                                    @endforeach
                                                </flux:select>
                                            @endif
                                        @endif
                                    </div>
                                </div>
                            @endif

                            <div class="grid gap-4 md:grid-cols-2">
                                @if ($manualDiscountAllowed && ! $closingTableId && ! $isKioskClosing && ! $this->closingTabOrder?->hasTabPayments())
                                    <div class="space-y-1.5">
                                        <flux:label class="text-xs font-semibold">Desconto manual (opcional) <x-pdv.kbd>Alt+X</x-pdv.kbd></flux:label>
                                        @if ($manualDiscountAmount > 0)
                                            <div class="flex items-center justify-between px-3 py-2 bg-green-50 border border-green-200 rounded-xl dark:bg-green-900/20 dark:border-green-700">
                                                <span class="text-sm font-semibold text-green-700 dark:text-green-300">
                                                    - R$ {{ number_format($manualDiscountAmount, 2, ',', '.') }}
                                                </span>
                                                <button type="button" wire:click="removeManualDiscount" class="text-xs font-semibold text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300 ml-2">Remover</button>
                                            </div>
                                        @else
                                            <div class="flex gap-2">
                                                <flux:select wire:model.live="manualDiscountType" class="w-20 shrink-0" aria-label="Tipo de desconto">
                                                    <flux:select.option value="fixed">R$</flux:select.option>
                                                    <flux:select.option value="percent">%</flux:select.option>
                                                </flux:select>
                                                <flux:input
                                                    data-pdv-field="discount"
                                                    aria-label="Desconto manual"
                                                    wire:model.live.debounce.500ms="manualDiscountInput"
                                                    placeholder="{{ $manualDiscountType === 'percent' ? '0' : '0,00' }}"
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    class="flex-1 min-w-0"
                                                />
                                            </div>
                                            @error('manual_discount')
                                                <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                                            @enderror
                                        @endif
                                    </div>
                                @endif
                            </div>

                            @if (($this->rawServiceFeeAmount > 0 || $this->rawCouvertFeeAmount > 0) && ! $this->closingTabOrder?->hasTabPayments())
                                <div class="grid gap-2 md:grid-cols-2">
                                    @if ($this->rawServiceFeeAmount > 0)
                                        <label class="flex items-center justify-between gap-3 px-3 py-2 border rounded-xl dark:border-zinc-700 cursor-pointer">
                                            <span class="flex items-center gap-2">
                                                <flux:checkbox data-pdv-toggle="service-fee" wire:model.live="serviceFeeWaived" aria-label="Isentar taxa de serviço" />
                                                <span class="text-sm">Remover taxa de serviço <x-pdv.kbd>Alt+S</x-pdv.kbd></span>
                                            </span>
                                            <span class="text-xs font-semibold {{ $serviceFeeWaived ? 'text-neutral-500 line-through' : 'text-neutral-600 dark:text-neutral-300' }}">
                                                R$ {{ number_format($this->rawServiceFeeAmount, 2, ',', '.') }}
                                            </span>
                                        </label>
                                    @endif
                                    @if ($this->rawCouvertFeeAmount > 0)
                                        <label class="flex items-center justify-between gap-3 px-3 py-2 border rounded-xl dark:border-zinc-700 cursor-pointer">
                                            <span class="flex items-center gap-2">
                                                <flux:checkbox data-pdv-toggle="couvert" wire:model.live="couvertFeeWaived" aria-label="Isentar couvert" />
                                                <span class="text-sm">Remover couvert artístico <x-pdv.kbd>Alt+T</x-pdv.kbd></span>
                                            </span>
                                            <span class="text-xs font-semibold {{ $couvertFeeWaived ? 'text-neutral-500 line-through' : 'text-neutral-600 dark:text-neutral-300' }}">
                                                R$ {{ number_format($this->rawCouvertFeeAmount, 2, ',', '.') }}
                                            </span>
                                        </label>
                                    @endif
                                </div>
                            @endif

                            <div @class(['grid grid-cols-1 gap-4', 'md:grid-cols-[1fr_2fr]' => ! $isSplitPayment])>
                                <div class="space-y-1.5">
                                    @include('livewire.admin.pdv._customer-search')
                                </div>

                                @if ($itemTabCheckout)
                                    @include('livewire.admin.pdv._tab-checkout-payment')
                                @elseif (! $sequentialTablePayment && ! ($unifiedTabCheckout && $this->pendingTabPayment))
                                    @include('livewire.admin.pdv._split-payment', ['hideStaff' => $isKioskClosing, 'hideSplitToggle' => $unifiedTabCheckout])
                                @endif
                            </div>

                            @if ($unifiedTabCheckout)
                                @include('livewire.admin.pdv._tab-payment-history')
                            @endif

                            <div class="text-xs text-neutral-500 dark:text-neutral-400">
                                Atendente: <span class="font-medium text-neutral-700 dark:text-neutral-200">{{ auth()->user()->name }}</span>
                            </div>

                            <div class="space-y-1.5" @if ($isKioskClosing) hidden @endif>
                                <flux:label class="text-xs font-semibold">Observação (opcional) <x-pdv.kbd>Alt+O</x-pdv.kbd></flux:label>
                                <flux:textarea
                                    data-pdv-field="notes"
                                    wire:model="notes"
                                    placeholder="Ex: sem cebola, embrulhar separado..."
                                    rows="3"
                                    class="resize-none"
                                />
                            </div>

                        </div>

                        <div class="flex max-h-[50vh] flex-col overflow-hidden max-xl:shrink-0 border-t border-neutral-100 bg-zinc-50 dark:border-zinc-800 dark:bg-[#0f1926]/70 xl:max-h-none xl:w-[22rem] xl:shrink-0 xl:border-l xl:border-t-0">
                            <div @class(['flex-1 min-h-[7.5rem] overflow-y-auto p-4 space-y-4 xl:min-h-0', 'max-xl:hidden' => $isSplitPayment || $itemTabCheckout])>
                                <div>
                                    <p class="text-[11px] font-bold uppercase tracking-wider text-neutral-500 dark:text-neutral-400">Resumo do pedido</p>
                                    <div class="mt-3 rounded-xl border border-neutral-200 bg-white divide-y divide-neutral-100 dark:border-zinc-800 dark:bg-zinc-900 dark:divide-zinc-800">
                                        @if ($closingTableId)
                                            @foreach ($this->closingTableOrders as $tableOrder)
                                                <div class="px-3 py-2">
                                                    <div class="flex items-start justify-between gap-3 text-sm">
                                                        <span class="font-bold text-neutral-800 dark:text-neutral-100">{{ $tableOrder->table_label }}</span>
                                                        @php
                                                            $tableOrderDisplayAmount = (float) $tableOrder->subtotal + ($loop->first ? $this->serviceFeeAmount + $this->couvertFeeAmount : 0.0);
                                                        @endphp
                                                        <span class="shrink-0 font-semibold text-neutral-900 dark:text-neutral-100">R$ {{ number_format($tableOrderDisplayAmount, 2, ',', '.') }}</span>
                                                    </div>
                                                    <div class="mt-1 space-y-0.5 pl-2">
                                                        @foreach ($tableOrder->items as $tableOrderItem)
                                                            <div class="flex items-start justify-between gap-3 text-xs text-neutral-500 dark:text-neutral-400">
                                                                <span>{{ $tableOrderItem->quantity }}x {{ $tableOrderItem->product_name }}</span>
                                                                <span class="shrink-0">R$ {{ number_format($tableOrderItem->subtotal, 2, ',', '.') }}</span>
                                                            </div>
                                                        @endforeach
                                                    </div>
                                                </div>
                                            @endforeach
                                        @else
                                            @foreach ($this->closingTabItems as $tabItem)
                                                <div class="px-3 py-2">
                                                    <div class="flex items-start justify-between gap-3 text-sm">
                                                        <span class="font-medium text-neutral-800 dark:text-neutral-100">{{ $tabItem->quantity }}x {{ $tabItem->product_name }}</span>
                                                        <span class="shrink-0 font-semibold text-neutral-900 dark:text-neutral-100">R$ {{ number_format($tabItem->subtotal, 2, ',', '.') }}</span>
                                                    </div>
                                                </div>
                                            @endforeach
                                        @endif
                                    </div>
                                </div>

                                @php $groupManualDiscount = $closingTableId ? (float) $this->closingTableOrders->sum('manual_discount') : 0.0; @endphp
                                @if ($closingTableId ? ($groupManualDiscount > 0 || $this->serviceFeeAmount > 0 || $this->couvertFeeAmount > 0) : ($manualDiscountAmount > 0 || $this->serviceFeeAmount > 0 || $this->couvertFeeAmount > 0))
                                    <div class="space-y-1 text-sm">
                                        <div class="flex justify-between text-neutral-500 dark:text-neutral-400">
                                            <span>Subtotal</span>
                                            <span>R$ {{ number_format($this->cartTotal, 2, ',', '.') }}</span>
                                        </div>
                                        @if ($this->serviceFeeAmount > 0)
                                            <div class="flex justify-between text-neutral-500 dark:text-neutral-400">
                                                <span>Taxa de serviço</span>
                                                <span>+ R$ {{ number_format($this->serviceFeeAmount, 2, ',', '.') }}</span>
                                            </div>
                                        @endif
                                        @if ($this->couvertFeeAmount > 0)
                                            <div class="flex justify-between text-neutral-500 dark:text-neutral-400">
                                                <span>Couvert artístico</span>
                                                <span>+ R$ {{ number_format($this->couvertFeeAmount, 2, ',', '.') }}</span>
                                            </div>
                                        @endif
                                        @if ($closingTableId)
                                            @if ($groupManualDiscount > 0)
                                                <div class="flex justify-between text-green-700 dark:text-green-400">
                                                    <span>Desconto manual</span>
                                                    <span>- R$ {{ number_format($groupManualDiscount, 2, ',', '.') }}</span>
                                                </div>
                                            @endif
                                        @elseif ($manualDiscountAmount > 0)
                                            <div class="flex justify-between text-green-700 dark:text-green-400">
                                                <span>Desconto manual</span>
                                                <span>- R$ {{ number_format($manualDiscountAmount, 2, ',', '.') }}</span>
                                            </div>
                                        @endif
                                    </div>
                                @endif
                            </div>

                            <div class="shrink-0 space-y-3 border-t border-neutral-100 bg-zinc-50 p-4 dark:border-zinc-800 dark:bg-[#0f1926]/70">
                                <div @class(['rounded-xl border border-neutral-200 bg-white p-3 dark:border-zinc-800 dark:bg-zinc-900', 'max-xl:hidden' => $isSplitPayment])>
                                    <div class="flex items-end justify-between gap-3">
                                        <span class="text-sm font-semibold text-neutral-500 dark:text-neutral-400">{{ $itemTabCheckout && $tabPaymentMode === 'items' ? 'Esta pessoa paga' : ($checkoutPaid > 0 ? 'Saldo' : 'Total') }}</span>
                                        <span class="text-2xl font-black text-neutral-900 dark:text-neutral-100">
                                            R$ {{ number_format($itemTabCheckout && $tabPaymentMode === 'items' ? (float) $tabPaymentAmount : $this->cartTotalAfterDiscount, 2, ',', '.') }}
                                        </span>
                                    </div>
                                    @if ($itemTabCheckout && $tabPaymentMode === 'items')
                                        <p class="mt-1 text-xs text-neutral-500">Saldo da comanda: R$ {{ number_format($this->cartTotalAfterDiscount, 2, ',', '.') }}</p>
                                    @endif
                                </div>

                                @if ($canUseFiscalNotes)
                                    @if (! $isSplitPayment && $paymentMethod === 'staff')
                                        <p class="px-3 py-2 border border-dashed rounded-xl text-xs text-neutral-500 dark:border-zinc-700 dark:text-neutral-400">
                                            Consumo de funcionário não é venda: não emite nota fiscal.
                                        </p>
                                    @else
                                        @include('livewire.admin.pdv._fiscal-checkout')
                                    @endif
                                @endif

                                {{-- Erro junto do botão: no fim da coluna da esquerda ficava fora da tela e o clique parecia não fazer nada. --}}
                                @if ($unifiedTabCheckout)
                                    @error('tab_payment') <p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $message }}</p> @enderror
                                @endif
                                @error('order')
                                    <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                @enderror

                                <div class="grid grid-cols-2 gap-2">
                                    <flux:button wire:click="backToCatalog" variant="ghost" size="base">
                                        Voltar <x-pdv.kbd>Esc</x-pdv.kbd>
                                    </flux:button>
                                    @if ($unifiedTabCheckout && $this->pendingTabPayment)
                                        <flux:button disabled size="base">Aguardando maquininha</flux:button>
                                    @elseif ($itemTabCheckout && $this->cartTotalAfterDiscount > 0)
                                        <div class="col-span-2 grid gap-2">
                                            <flux:button id="pdv-confirm-order-btn" wire:click="confirmTabCheckout" wire:loading.attr="disabled" variant="primary" class="min-h-11">Receber e manter aberta <x-pdv.kbd>F10</x-pdv.kbd></flux:button>
                                            <flux:button data-pdv-press="checkout-close" aria-keyshortcuts="Alt+E" wire:click="confirmTabCheckout(true)" wire:loading.attr="disabled" variant="outline" class="min-h-11">Receber e fechar comanda <x-pdv.kbd>Alt+E</x-pdv.kbd></flux:button>
                                        </div>
                                    @elseif ($unifiedTabCheckout && $this->cartTotalAfterDiscount <= 0)
                                        <flux:button id="pdv-confirm-order-btn" wire:click="reviewTabPaymentClose" wire:loading.attr="disabled" variant="primary" class="min-h-11">Concluir comanda <x-pdv.kbd>F10</x-pdv.kbd></flux:button>
                                    @elseif ($sequentialTablePayment)
                                        <flux:button id="pdv-confirm-order-btn" wire:click="receiveCombinedTablePayment" wire:loading.attr="disabled"
                                            :disabled="(bool) $pendingTableChargeId" variant="primary" size="base">
                                            {{ $pendingTableChargeId ? 'Aguarde' : ($tablePaymentMode === 'items' ? 'Receber R$ '.number_format(\App\Support\MoneyInput::toFloat($tablePaymentAmount), 2, ',', '.') : 'Receber') }} <x-pdv.kbd>F10</x-pdv.kbd>
                                        </flux:button>
                                    @elseif ($sequentialTabSplit)
                                        <flux:button id="pdv-confirm-order-btn" wire:click="confirmCloseTab" wire:loading.attr="disabled"
                                            :disabled="(bool) $tabPendingPaymentId" variant="primary" size="base">
                                            {{ $this->cartTotalAfterDiscount > 0 ? 'Receber agora' : 'Concluir comanda' }} <x-pdv.kbd>F10</x-pdv.kbd>
                                        </flux:button>
                                    @elseif ($closingTableId && $pendingTableChargeId)
                                        <flux:button disabled size="base">Aguardando maquininha</flux:button>
                                    @else
                                        @include('livewire.admin.pdv._checkout-action', ['action' => $closingTableId ? 'confirmCloseTableTabs' : 'confirmCloseTab', 'actionLabel' => $unifiedTabCheckout ? 'Receber e fechar comanda' : 'Confirmar'])
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

    </div>
    {{-- fim área principal --}}

    {{-- Modal: Adicionar Garçom (só quando o módulo Garçom está ativo) --}}
    @if ($canManageUsers && $waiterModuleEnabled)
        <flux:modal name="quick-waiter-form" class="max-w-2xl">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">Adicionar Garçom</flux:heading>
                    <flux:subheading class="mt-1">Cria o acesso e envia o e-mail de boas-vindas com a senha temporária.</flux:subheading>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <flux:input wire:model="quickWaiterName" label="Nome" placeholder="Nome completo" />
                    </div>
                    <div>
                        <flux:input wire:model="quickWaiterEmail" label="E-mail" type="email" placeholder="garcom@empresa.com" />
                    </div>
                    <div>
                        <flux:select wire:model="quickWaiterBranchId" label="Filial">
                            <flux:select.option value="0">Todas as filiais</flux:select.option>
                            @foreach ($this->branches as $branch)
                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                </div>

                <div class="flex justify-end gap-3 pt-1">
                    <flux:modal.close>
                        <flux:button variant="ghost" wire:click="$set('showQuickWaiterForm', false)">Cancelar</flux:button>
                    </flux:modal.close>
                    <flux:button
                        wire:click="quickCreateWaiter"
                        wire:loading.attr="disabled"
                        variant="primary">
                        <span wire:loading.remove wire:target="quickCreateWaiter">Adicionar Garçom</span>
                        <span wire:loading wire:target="quickCreateWaiter">Criando...</span>
                    </flux:button>
                </div>

                <div class="border-t border-neutral-200 dark:border-zinc-700 pt-4">
                    <p class="text-xs font-semibold text-neutral-500 dark:text-neutral-400 uppercase tracking-wide mb-2">
                        Garçons cadastrados ({{ $this->waiters->count() }})
                    </p>

                    @if ($this->waiters->isEmpty())
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum garçom cadastrado ainda.</p>
                    @else
                        <div class="max-h-56 overflow-y-auto divide-y divide-neutral-100 dark:divide-zinc-700 rounded-lg border border-neutral-200 dark:border-zinc-700">
                            @foreach ($this->waiters as $waiter)
                                <div class="flex items-center justify-between gap-3 px-3 py-2">
                                    <div class="min-w-0">
                                        <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100 truncate">{{ $waiter['name'] }}</p>
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400 truncate">{{ $waiter['email'] }}</p>
                                    </div>
                                    <span class="shrink-0 text-xs px-2 py-0.5 rounded-full bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">
                                        {{ $this->branches->firstWhere('id', $waiter['branch_id'])?->name ?? 'Todas as filiais' }}
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </flux:modal>
    @endif

</div>

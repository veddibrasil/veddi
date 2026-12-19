<div class="space-y-5">

    {{-- Page Header --}}
    <x-admin.page-header title="Relatório de pedidos" description="Faturamento e pedidos feitos no período (pela data do pedido), com exportação em CSV e PDF.">
        <x-slot:actions>
            @if (\App\Support\Stock\StockNavigation::canViewCostReports(auth()->user(), app()->bound('current.company') ? app('current.company') : null))
                <a href="{{ route('admin.stock.cost-reports') }}" wire:navigate
                   class="inline-flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg border border-neutral-300 text-neutral-700 hover:bg-neutral-50 transition-colors dark:border-zinc-600 dark:text-neutral-300 dark:hover:bg-zinc-700">
                    Relatórios de custo (CMV)
                </a>
            @endif
            {{-- Export CSV --}}
            <button wire:click="exportCsv"
                    wire:loading.attr="disabled"
                    wire:target="exportCsv"
                    class="inline-flex items-center gap-1.5 text-sm font-medium px-4 py-2 rounded-lg border border-neutral-300 text-neutral-700 hover:bg-neutral-50 transition-colors dark:border-zinc-600 dark:text-neutral-300 dark:hover:bg-zinc-700">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
                </svg>
                <span wire:loading.remove wire:target="exportCsv">Exportar CSV</span>
                <span wire:loading wire:target="exportCsv">Gerando...</span>
            </button>

            {{-- Export PDF --}}
            <a href="{{ route('admin.orders.report.pdf', array_filter([
                'date_start'     => $dateStart,
                'date_end'       => $dateEnd,
                'status'         => $statusFilter,
                'branch_id'      => $branchFilter,
                'payment_method' => $paymentMethod,
                'order_type'     => $orderType,
            ])) }}"
               target="_blank"
               class="inline-flex items-center gap-1.5 text-sm font-medium px-4 py-2 rounded-lg bg-brand-500 text-white hover:bg-brand-600 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/>
                </svg>
                Exportar PDF
            </a>
        </x-slot:actions>
    </x-admin.page-header>
    <details class="rounded-xl border p-4">
        <summary class="cursor-pointer font-semibold">Tempos médios dos pedidos</summary>
        <p class="my-2 text-sm">Aceite do chat e tempos registrados. Cada estação e produto considera o preparo total dos pedidos em que aparece.</p>
        @foreach($durations as $label=>$minutes)
            <div class="flex justify-between gap-3 py-1 text-sm"><span>{{ $label }}</span><strong class="tabular-nums">{{ is_null($minutes) ? '—' : number_format($minutes,1,',','.').' min' }}</strong></div>
        @endforeach
    </details>

    <x-admin.filter-card :count="$totalCount">
        <flux:input label="Data inicial" wire:model.live="dateStart" type="date" />
        <flux:input label="Data final" wire:model.live="dateEnd" type="date" />
        <flux:select wire:model.live="statusFilter" label="Status">
            <flux:select.option value="">Todos</flux:select.option>
            <flux:select.option value="pending">Pendente</flux:select.option>
            <flux:select.option value="awaiting_payment">Aguardando pagamento</flux:select.option>
            <flux:select.option value="paid">Pago</flux:select.option>
            <flux:select.option value="preparing">Preparando</flux:select.option>
            <flux:select.option value="ready">Pronto</flux:select.option>
            <flux:select.option value="delivered">Entregue</flux:select.option>
            <flux:select.option value="cancelled">Cancelado</flux:select.option>
            <flux:select.option value="refunded">Reembolsado</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="branchFilter" label="Filial">
            <flux:select.option value="">Todas</flux:select.option>
            @foreach ($branches as $branch)
                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="paymentMethod" label="Pagamento">
            <flux:select.option value="">Todos</flux:select.option>
            <flux:select.option value="pix">PIX</flux:select.option>
            <flux:select.option value="card">Cartão</flux:select.option>
            <flux:select.option value="cash">Dinheiro</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="orderType" label="Tipo">
            <flux:select.option value="">Todos</flux:select.option>
            <flux:select.option value="delivery">Entrega</flux:select.option>
            <flux:select.option value="pickup">Retirada</flux:select.option>
            <flux:select.option value="on_premises">Balcão / Mesa</flux:select.option>
        </flux:select>
    </x-admin.filter-card>

    {{-- Summary Cards --}}
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Total de pedidos</p>
            <p class="text-3xl font-bold text-brand-600 mt-1 dark:text-brand-400">{{ $totalCount }}</p>
        </div>
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Receita total</p>
            <p class="text-2xl font-bold text-green-600 mt-1 dark:text-green-400">R$ {{ number_format($totalRevenue, 2, ',', '.') }}</p>
        </div>
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Ticket médio</p>
            <p class="text-2xl font-bold text-blue-600 mt-1 dark:text-blue-400">R$ {{ number_format($averageTicket, 2, ',', '.') }}</p>
        </div>
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Principal pagamento</p>
            <p class="text-2xl font-bold text-neutral-800 mt-1 dark:text-neutral-100">{{ $topPaymentLabel }}</p>
        </div>
    </div>

    @if ($staffCount > 0)
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Consumo de funcionários</p>
            <p class="text-2xl font-bold text-red-600 mt-1 dark:text-red-400">R$ {{ number_format($staffTotal, 2, ',', '.') }}</p>
            <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $staffCount }} pedido(s), fora da receita e do ticket médio. Detalhe por funcionário no Relatório PDV.</p>
        </div>
    @endif

    {{-- Orders Table --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">

        <div class="hidden lg:grid grid-cols-[1.5fr_1.5fr_1fr_1fr_0.8fr_0.8fr_1fr_0.8fr]
                    items-center px-4 py-2 border-b bg-neutral-50 gap-4
                    dark:bg-zinc-700/50 dark:border-zinc-700">
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Número</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Cliente</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Filial</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Data</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Pagamento</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Tipo</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Status</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide text-right">Total</span>
        </div>

        @php
            $reportCompany = app()->bound('current.company') ? app('current.company') : null;
            $canViewOrderDetail = auth()->user()?->isSuperAdmin() || ($reportCompany && auth()->user()?->hasPermission('orders.view', $reportCompany));
        @endphp
        <div class="divide-y dark:divide-zinc-700">
            @forelse ($orders as $order)
                <{{ $canViewOrderDetail ? 'a' : 'div' }} @if($canViewOrderDetail) href="{{ route('admin.orders.show', $order) }}" @endif
                    class="flex flex-col lg:grid lg:grid-cols-[1.5fr_1.5fr_1fr_1fr_0.8fr_0.8fr_1fr_0.8fr]
                           items-start lg:items-center px-4 py-3 gap-2 lg:gap-4
                           hover:bg-neutral-50 transition-colors dark:hover:bg-zinc-700/50">

                    <p class="font-mono font-semibold text-sm text-neutral-800 dark:text-neutral-100">{{ $order->order_number }}</p>
                    <p class="text-sm text-neutral-700 dark:text-neutral-300">{{ $order->customer->name ?? '—' }}</p>
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ $order->branch->name ?? '—' }}</p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $order->created_at->format('d/m/Y H:i') }}</p>
                    <p class="text-xs text-neutral-600 dark:text-neutral-300">
                        {{ \App\Support\Orders\OrderFulfillment::methodName($order->payment_method) }}
                    </p>
                    <p class="text-xs text-neutral-600 dark:text-neutral-300">
                        {{ \App\Support\Orders\OrderFulfillment::for($order)->label() }}
                    </p>
                    <x-admin.order-status :order="$order" />
                    <p class="font-bold text-sm text-neutral-800 dark:text-neutral-100 lg:text-right">
                        R$ {{ number_format($order->total, 2, ',', '.') }}
                    </p>
                </{{ $canViewOrderDetail ? 'a' : 'div' }}>
            @empty
                <div class="px-4 py-12 text-center">
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum pedido encontrado para o período selecionado.</p>
                </div>
            @endforelse
        </div>
    </div>

    @if ($orders->hasPages())
        <div>{{ $orders->links() }}</div>
    @endif

</div>

<div class="space-y-4" x-data="stationPrintListener()" @if ($this->printAgentConfig) data-print-agent='@json($this->printAgentConfig)' @endif>
@php
    $ordersCompany = app()->bound('current.company') ? app('current.company') : null;
    $kdsLinks = [];
    if ($ordersCompany && \App\Support\CompanyFeature::enabled('kds', $companyId) && $canUpdate && $userStation !== 'entrega') {
        foreach ($userStation ? [$userStation] : ['cozinha', 'bar'] as $station) {
            $kdsLinks[] = ['label' => 'TV · '.ucfirst($station), 'href' => route('admin.orders.kds', $station), 'icon' => 'tv'];
        }
    }
@endphp
@error('orderAcceptance')
    <p role="alert" class="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-700 dark:bg-red-900/30 dark:text-red-300">{{ $message }}</p>
@enderror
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

@if ($ifoodNotImported->isNotEmpty())
    {{-- Pedidos que existem só no iFood: o restaurante resolve pelo Gestor de Pedidos do iFood. --}}
    <div role="alert" data-testid="ifood-not-imported-alert" class="rounded-xl border border-red-300 bg-red-50 p-3 space-y-2 dark:border-red-800 dark:bg-red-900/20">
        <p class="text-sm font-bold text-red-700 dark:text-red-300">Resolva pelo Gestor de Pedidos do iFood</p>
        @foreach ($ifoodNotImported as $item)
            <div wire:key="ifood-not-imported-{{ $item['key'] }}" class="flex flex-wrap items-start gap-x-3 gap-y-1 rounded-lg bg-white px-3 py-2 dark:bg-zinc-800">
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">{{ $item['title'] }}</p>
                    <p class="text-sm text-neutral-600 dark:text-neutral-300">{{ $item['detail'] }}</p>
                </div>
                @if ($canUpdate && $item['event_id'])
                    <flux:button size="sm" variant="ghost" wire:click="dismissIfoodNotImported({{ $item['event_id'] }})" wire:target="dismissIfoodNotImported({{ $item['event_id'] }})">
                        Já resolvi
                    </flux:button>
                @endif
            </div>
        @endforeach
    </div>
@endif

@if ($userStation === 'entrega')
    {{-- ── ENTREGA: fila mobile em cards, sem kanban ──────────────────────── --}}
    <x-admin.page-header title="Minhas entregas" description="Pedidos para levar. Marque cada um ao sair e ao entregar.">
        <x-slot:badge>
            <span class="text-xs font-medium px-2 py-1 rounded-full bg-neutral-100 text-neutral-500 dark:bg-zinc-700 dark:text-neutral-400">{{ $orders->total() }}</span>
        </x-slot:badge>
        <x-slot:actions><x-admin.printer-panel /></x-slot:actions>
    </x-admin.page-header>

    <flux:input aria-label="Buscar pedido" wire:model.live.debounce.400ms="search" placeholder="Buscar por número ou cliente..." />

    <div class="flex gap-2">
        <button wire:click="$set('statusFilter', '')"
                class="flex-1 py-2.5 rounded-lg text-sm font-medium transition-colors {{ $statusFilter === '' ? 'bg-brand-500 text-white' : 'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300' }}">
            Todos
        </button>
        <button wire:click="$set('statusFilter', 'out_for_delivery')"
                class="flex-1 py-2.5 rounded-lg text-sm font-medium transition-colors {{ $statusFilter === 'out_for_delivery' ? 'bg-purple-600 text-white' : 'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300' }}">
            A caminho
        </button>
        <button wire:click="$set('statusFilter', 'delivered')"
                class="flex-1 py-2.5 rounded-lg text-sm font-medium transition-colors {{ $statusFilter === 'delivered' ? 'bg-emerald-700 text-white' : 'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300' }}">
            Entregues
        </button>
    </div>

    <div class="space-y-3">
        @forelse ($orders as $order)
            @php
                $addrFull = $order->deliveryFullAddress();
                // Marketplace: o contato é o 0800/número virtual do pedido (o cadastro guarda um marcador interno).
                $rawPhone = preg_replace('/\D/', '', $order->isMarketplaceOrder() ? ($order->marketplaceDetails()->customerPhone() ?? '') : ($order->customer?->phone ?? ''));
                $whatsappPhone = strlen($rawPhone) <= 11 ? '55'.$rawPhone : $rawPhone;
            @endphp
            <div wire:key="entrega-card-{{ $order->id }}" class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                <a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="block px-4 pt-4 pb-3">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-mono font-semibold text-xs text-neutral-500 dark:text-neutral-400">{{ $order->displayNumber() }}</p>
                            <p class="text-base font-semibold text-neutral-800 dark:text-neutral-100 truncate">{{ $order->customer->name ?? '—' }}</p>
                            @if ($order->marketplaceDetails()?->phoneLocalizer())
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">Localizador {{ $order->marketplaceDetails()->phoneLocalizer() }}</p>
                            @endif
                            @if ($addrFull)
                                <p class="text-sm text-neutral-500 dark:text-neutral-400 truncate">{{ $addrFull }}</p>
                            @endif
                        </div>
                        <x-admin.order-status :order="$order" class="shrink-0" />
                    </div>
                    <div class="flex items-baseline justify-between mt-2">
                        <p class="text-lg font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($order->total, 2, ',', '.') }}</p>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                            Frete:
                            @if ($order->delivery_fee > 0)
                                R$ {{ number_format($order->delivery_fee, 2, ',', '.') }}
                            @else
                                <span class="text-green-600 dark:text-green-400">Grátis</span>
                            @endif
                        </p>
                    </div>
                </a>

                @if ($addrFull || $rawPhone)
                    <div class="grid {{ $order->isMarketplaceOrder() ? 'grid-cols-2' : 'grid-cols-3' }} border-t dark:border-zinc-700 divide-x dark:divide-zinc-700">
                        <a href="tel:{{ $rawPhone }}"
                           class="flex items-center justify-center gap-1.5 py-3 text-xs font-medium text-neutral-600 dark:text-neutral-300 hover:bg-neutral-50 dark:hover:bg-zinc-700/50 transition-colors">
                            📞 Ligar
                        </a>
                        @if (! $order->isMarketplaceOrder())
                        <a href="https://wa.me/{{ $whatsappPhone }}" target="_blank"
                           class="flex items-center justify-center gap-1.5 py-3 text-xs font-medium text-green-700 dark:text-green-400 hover:bg-neutral-50 dark:hover:bg-zinc-700/50 transition-colors">
                            💬 WhatsApp
                        </a>
                        @endif
                        <a href="https://maps.google.com/?q={{ urlencode($addrFull) }}" target="_blank"
                           class="flex items-center justify-center gap-1.5 py-3 text-xs font-medium text-blue-700 dark:text-blue-400 hover:bg-neutral-50 dark:hover:bg-zinc-700/50 transition-colors">
                            📍 Mapa
                        </a>
                    </div>
                @endif

                @if ($order->isMarketplaceOrder())
                    {{-- Marketplace: despacho só depois do "pronto" e só na entrega própria; conclusão é da plataforma. --}}
                    @if ($canUpdate && $order->marketplaceDetails()->canDispatch())
                        <button wire:click="updateOrderStatus({{ $order->id }}, 'out_for_delivery')"
                                wire:loading.attr="disabled"
                                class="w-full py-3.5 text-sm font-bold text-white bg-purple-600 hover:bg-purple-700 active:bg-purple-800 disabled:opacity-50 transition-colors border-t dark:border-zinc-700">
                            Saiu para entrega
                        </button>
                    @elseif ($order->marketplaceDetails()->waitingMessage())
                        <p class="px-4 py-3 text-xs text-neutral-500 border-t dark:border-zinc-700 dark:text-neutral-400">{{ $order->marketplaceDetails()->waitingMessage() }}</p>
                    @endif
                @elseif ($canUpdate && $order->status === 'ready')
                    <button wire:click="updateOrderStatus({{ $order->id }}, 'out_for_delivery')"
                            wire:loading.attr="disabled"
                            class="w-full py-3.5 text-sm font-bold text-white bg-purple-600 hover:bg-purple-700 active:bg-purple-800 disabled:opacity-50 transition-colors border-t dark:border-zinc-700">
                        Saiu para entrega
                    </button>
                @elseif ($canUpdate && in_array($order->status, ['paid', 'preparing'], true))
                    <button wire:click="updateOrderStatus({{ $order->id }}, 'out_for_delivery')"
                            wire:confirm="O pedido {{ $order->displayNumber() }} ainda não foi marcado como pronto. Confirmar saída antecipada?"
                            wire:loading.attr="disabled"
                            class="w-full border-t py-3.5 text-sm font-semibold text-amber-800 disabled:opacity-50 dark:border-zinc-700 dark:text-amber-300">
                        Registrar saída antecipada
                    </button>
                @elseif ($canUpdate && $order->status === 'out_for_delivery')
                    <button wire:click="updateOrderStatus({{ $order->id }}, 'delivered')"
                            wire:loading.attr="disabled"
                            class="w-full py-3.5 text-sm font-bold text-white bg-emerald-700 hover:bg-emerald-800 active:bg-emerald-900 disabled:opacity-50 transition-colors border-t dark:border-zinc-700">
                        Marcar como entregue
                    </button>
                @endif
            </div>
        @empty
            <div class="px-4 py-16 text-center">
                <div class="text-4xl mb-2">🛵</div>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhuma entrega no momento.</p>
            </div>
        @endforelse
    </div>

    <div>{{ $orders->links() }}</div>
@elseif (in_array($userStation, ['cozinha', 'bar']))
    @include('livewire.admin.orders.partials.station-queue')
@else
    <x-admin.page-header title="Pedidos" description="Acompanhe, aceite e avance os pedidos de todos os canais.">
        <x-slot:actions>
            @foreach ($kdsLinks as $link)
                <flux:button variant="outline" :icon="$link['icon']" :href="$link['href']" class="max-sm:min-h-11">{{ $link['label'] }}</flux:button>
            @endforeach
            @unless ($isSuperAdmin)
                <x-admin.printer-panel />
            @endunless
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.filter-card cols="">
    <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-0 flex-1 basis-36">
            <flux:input label="Buscar pedido" wire:model.live="search" placeholder="Número ou cliente" />
        </div>
        {{-- View mode toggle --}}
        <div class="flex rounded-lg border border-neutral-200 dark:border-zinc-700 overflow-hidden shrink-0" role="group" aria-label="Modo de visualização">
            <button type="button" wire:click="setViewMode('list')" title="Visualização em lista" aria-label="Visualização em lista" aria-pressed="{{ $viewMode === 'list' ? 'true' : 'false' }}"
                class="inline-flex size-10 items-center justify-center max-sm:size-11 transition-colors {{ $viewMode === 'list' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300 hover:bg-neutral-100 dark:hover:bg-zinc-700' }}">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16" />
                </svg>
            </button>
            <button type="button" wire:click="setViewMode('kanban')" title="Visualização em Kanban" aria-label="Visualização em Kanban" aria-pressed="{{ $viewMode === 'kanban' ? 'true' : 'false' }}"
                class="inline-flex size-10 items-center justify-center max-sm:size-11 transition-colors {{ $viewMode === 'kanban' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300 hover:bg-neutral-100 dark:hover:bg-zinc-700' }}">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17V7m0 10a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2h2a2 2 0 012 2m0 10a2 2 0 002 2h2a2 2 0 002-2M9 7a2 2 0 012-2h2a2 2 0 012 2m0 10V7m0 10a2 2 0 002 2h2a2 2 0 002-2V7a2 2 0 00-2-2h-2a2 2 0 00-2 2" />
                </svg>
            </button>
        </div>
        @if(auth()->user()->isSuperAdmin())
        <flux:select label="Empresa" wire:model.live="companyFilter" placeholder="Todas as empresas" class="w-full sm:w-48 shrink-0">
            <flux:select.option value="">Todas as empresas</flux:select.option>
            @foreach ($companies as $company)
                <flux:select.option value="{{ $company->id }}">{{ $company->name }}</flux:select.option>
            @endforeach
        </flux:select>
        @endif
        @if($viewMode === 'list')
        <flux:select label="Status" wire:model.live="statusFilter" placeholder="Todos os status" class="w-full sm:w-44 shrink-0">
            <flux:select.option value="">Todos os status</flux:select.option>
            <flux:select.option value="awaiting_acceptance">Aguardando aceite</flux:select.option>
            <flux:select.option value="pending">Pendente</flux:select.option>
            <flux:select.option value="awaiting_payment">Aguardando Pagamento</flux:select.option>
            <flux:select.option value="scheduled">Agendado</flux:select.option>
            <flux:select.option value="paid">Pago</flux:select.option>
            <flux:select.option value="preparing">Preparando</flux:select.option>
            <flux:select.option value="ready">Pronto</flux:select.option>
            <flux:select.option value="out_for_delivery">Saiu para entrega</flux:select.option>
            <flux:select.option value="delivered">Entregue</flux:select.option>
            <flux:select.option value="cancelled">Cancelado</flux:select.option>
        </flux:select>
        @endif

        <details wire:ignore.self class="w-full sm:w-auto">
            <summary class="cursor-pointer py-3 text-sm font-medium">Filtros
                @if ($channelFilter !== '')
                    (1) · {{ ['chat' => 'Chat VEDDI', 'pdv' => 'PDV', 'totem' => 'Totem', 'whatsapp' => 'WhatsApp (API)', 'ifood' => 'iFood', '99food' => '99Food', 'keeta' => 'Keeta', 'delivery' => 'Entregas'][$channelFilter] ?? $channelFilter }}
                @endif
            </summary>
            {{-- Chat do VEDDI e PDV separados das integrações; opções dentro de optgroup precisam do tema escuro explícito (o Flux só pinta option filho direto). --}}
            <flux:select label="Canal" wire:model.live="channelFilter" placeholder="Todos os canais" class="w-full sm:w-44 shrink-0 dark:[&_optgroup]:bg-zinc-700 dark:[&_optgroup]:text-white dark:[&_option]:bg-zinc-700 dark:[&_option]:text-white">
                <flux:select.option value="">Todos os canais</flux:select.option>
                <optgroup label="VEDDI">
                    <flux:select.option value="chat">Chat VEDDI</flux:select.option>
                    <flux:select.option value="pdv">PDV</flux:select.option>
                    @if ($ordersCompany?->canUseKiosk() || $channelFilter === 'totem')
                        <flux:select.option value="totem">Totem</flux:select.option>
                    @endif
                    @if ($ordersCompany?->canUseExternalApi() || $channelFilter === 'whatsapp')
                        <flux:select.option value="whatsapp">WhatsApp (API)</flux:select.option>
                    @endif
                </optgroup>
                <optgroup label="Integrações">
                    <flux:select.option value="ifood">iFood</flux:select.option>
                    @if (config('food99.enabled') && (auth()->user()->isSuperAdmin() || $ordersCompany?->canUseFood99Integration()))
                        <flux:select.option value="99food">99Food</flux:select.option>
                    @endif
                    @if (config('keeta.enabled') && (auth()->user()->isSuperAdmin() || $ordersCompany?->canUseKeetaIntegration()))
                        <flux:select.option value="keeta">Keeta</flux:select.option>
                    @endif
                </optgroup>
                <optgroup label="Tipo">
                    <flux:select.option value="delivery">Entregas (todos os canais)</flux:select.option>
                </optgroup>
            </flux:select>
        </details>
    </div>
    </x-admin.filter-card>

    @if ($canManageClosing)
        <details wire:ignore.self x-data x-init="$el.open = window.matchMedia('(min-width: 768px)').matches">
            <summary class="cursor-pointer py-3 text-sm font-semibold">Resumo de hoje</summary>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div class="bg-white border rounded-xl shadow-sm px-4 py-3 dark:bg-zinc-800 dark:border-zinc-700">
                    <p class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Delivery hoje</p>
                    <p class="text-xl font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($closing['delivery']['total'], 2, ',', '.') }}</p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $closing['delivery']['count'] }} pedido(s)</p>
                </div>
                <div class="bg-white border rounded-xl shadow-sm px-4 py-3 dark:bg-zinc-800 dark:border-zinc-700">
                    <p class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">PDV hoje</p>
                    <p class="text-xl font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($closing['pdv']['total'], 2, ',', '.') }}</p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $closing['pdv']['count'] }} pedido(s)</p>
                </div>
                <div class="bg-white border rounded-xl shadow-sm px-4 py-3 dark:bg-zinc-800 dark:border-zinc-700">
                    <p class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Geral hoje</p>
                    <p class="text-xl font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($closing['geral']['total'], 2, ',', '.') }}</p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $closing['geral']['count'] }} pedido(s)</p>
                    @if ($closing['geral']['staff_count'] > 0)
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">+ R$ {{ number_format($closing['geral']['staff_total'], 2, ',', '.') }} em consumo de funcionários ({{ $closing['geral']['staff_count'] }}), fora do total</p>
                    @endif
                </div>
            </div>
            <div class="mt-2 flex justify-end">
                <flux:button icon="document-text" target="_blank"
                    :href="route('admin.orders.closing.pdf', $isSuperAdmin && $companyFilter ? ['company_id' => $companyFilter] : [])"
                    x-on:click.prevent="printClosing('{{ $isSuperAdmin && $companyFilter ? '?company_id='.$companyFilter : '' }}', $el.href)">
                    Fechamento do dia (PDF)
                </flux:button>
            </div>
        </details>
    @endif

    {{-- ── LIST VIEW ──────────────────────────────────────────────────────── --}}
    @if($viewMode === 'list')
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        {{-- Cabeçalho de colunas --}}
        <div class="flex items-center justify-between px-4 py-2 border-b bg-neutral-50 dark:bg-zinc-700/50 dark:border-zinc-700">
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Pedido / Cliente</span>
            <div class="hidden items-center gap-6 sm:flex">
                <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Total</span>
                <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Status</span>
            </div>
        </div>
        <div class="divide-y dark:divide-zinc-700">
            @forelse ($orders as $order)
                <div class="flex items-center px-4 py-4 hover:bg-neutral-50 transition-colors dark:hover:bg-zinc-700/50">
                    {{-- No celular total e status descem pra baixo do pedido; lado a lado espremia o número. --}}
                    <a href="{{ route('admin.orders.show', $order) }}"
                        class="flex-1 flex flex-col items-start gap-2 min-w-0 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                        <div class="min-w-0">
                            <p class="font-mono font-semibold text-sm text-neutral-800 dark:text-neutral-100">
                                @if ($order->isMarketplaceOrder())
                                    {{ $order->displayNumber() }} <span class="font-normal text-xs text-neutral-500 dark:text-neutral-400">{{ $order->order_number }}</span>
                                @else
                                    {{ $order->order_number }}
                                @endif
                            </p>
                            @if(auth()->user()->isSuperAdmin() && $order->company)
                                <p class="text-xs font-medium text-brand-600 dark:text-brand-400">{{ $order->company->name }}</p>
                            @endif
                            <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ $order->customer->name ?? '—' }}</p>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                {{ $order->branch->name ?? '—' }} · {{ $order->created_at->format('d/m H:i') }}
                                <span @class([
                                    'ml-1 px-1.5 py-0.5 rounded',
                                    'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-400' => $order->channel === 'ifood',
                                    'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-400' => $order->channel === '99food',
                                    'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/40 dark:text-yellow-300' => $order->channel === 'keeta',
                                    'bg-neutral-100 text-neutral-500 dark:bg-zinc-700 dark:text-neutral-400' => ! $order->isMarketplaceOrder(),
                                ])>{{ $order->origin_label }}</span>
                            </p>
                            @if ($order->scheduled_at)
                                <p class="text-xs text-brand-600 dark:text-brand-400 font-medium">🕐 Agendado: {{ $order->scheduled_at->setTimezone(config('app.timezone'))->format('d/m H:i') }}</p>
                            @endif
                        </div>
                        <div class="flex items-center gap-3 shrink-0 sm:gap-4">
                            <p class="font-bold text-sm text-neutral-800 dark:text-neutral-100">R$ {{ number_format($order->total, 2, ',', '.') }}</p>
                            @if ($order->awaitingAcceptance())
                                <span class="rounded-lg bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-900">Aguardando aceite</span>
                            @else
                                <x-admin.order-status :order="$order" class="min-w-20" />
                            @endif
                        </div>
                    </a>
                    <a href="{{ route('admin.orders.receipt', $userStation ? ['order' => $order->id, 'station' => $userStation] : $order) }}" target="_blank" rel="noopener noreferrer"
                       title="{{ $userStation ? 'Imprimir cupom '.$userStation : 'Imprimir cupom' }}"
                       aria-label="Imprimir cupom do pedido {{ $order->displayNumber() }}"
                       @click.prevent="printStation({{ $order->id }}, '{{ $userStation ?: 'geral' }}', $el.href)"
                       class="tap-icon ml-3 shrink-0 p-1.5 text-neutral-600 dark:text-neutral-400 hover:text-neutral-800 dark:hover:text-neutral-100 rounded-lg hover:bg-neutral-100 dark:hover:bg-zinc-700 transition-colors">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                        </svg>
                    </a>
                </div>
            @empty
                <div class="px-4 py-12 text-center">
                    <div class="text-3xl mb-2">📋</div>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum pedido encontrado.</p>
                </div>
            @endforelse
        </div>
    </div>

    <div>{{ $orders->links() }}</div>
    @endif

    {{-- ── KANBAN VIEW ─────────────────────────────────────────────────────── --}}
    @if($viewMode === 'kanban')
    @unless($canUpdate)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
            Seu usuário pode visualizar pedidos, mas não tem permissão para alterar status.
        </div>
    @endunless

    @php
        $kanbanMeta = [
            $this::AWAITING_COLUMN => ['label' => 'Aceitar', 'bg' => 'bg-red-50 dark:bg-red-900/20',     'text' => 'text-red-700 dark:text-red-400',           'dot' => 'bg-red-500'],
            'scheduled'       => ['label' => 'Agendado',           'bg' => 'bg-amber-50 dark:bg-amber-900/20', 'text' => 'text-amber-700 dark:text-amber-400',       'dot' => 'bg-amber-500'],
            'pending'         => ['label' => 'Pendente',            'bg' => 'bg-neutral-100 dark:bg-zinc-700',   'text' => 'text-neutral-600 dark:text-neutral-300',  'dot' => 'bg-neutral-400'],
            'awaiting_payment'=> ['label' => 'Ag. Pagamento',       'bg' => 'bg-yellow-50 dark:bg-yellow-900/20','text' => 'text-yellow-700 dark:text-yellow-400',     'dot' => 'bg-yellow-400'],
            'paid'            => ['label' => 'Pago',                'bg' => 'bg-green-50 dark:bg-green-900/20',  'text' => 'text-green-700 dark:text-green-400',       'dot' => 'bg-green-500'],
            'preparing'       => ['label' => 'Em preparo',          'bg' => 'bg-blue-50 dark:bg-blue-900/20',    'text' => 'text-blue-700 dark:text-blue-400',         'dot' => 'bg-blue-500'],
            'ready'           => ['label' => 'Pronto',              'bg' => 'bg-indigo-50 dark:bg-indigo-900/20','text' => 'text-indigo-700 dark:text-indigo-400',     'dot' => 'bg-indigo-500'],
            'out_for_delivery'=> ['label' => 'Em rota',             'bg' => 'bg-purple-50 dark:bg-purple-900/20','text' => 'text-purple-700 dark:text-purple-400',     'dot' => 'bg-purple-500'],
            'delivered'       => ['label' => 'Entregue',            'bg' => 'bg-emerald-50 dark:bg-emerald-900/20','text' => 'text-emerald-700 dark:text-emerald-400',  'dot' => 'bg-emerald-500'],
            'cancelled'       => ['label' => 'Cancelado',           'bg' => 'bg-red-50 dark:bg-red-900/20',      'text' => 'text-red-700 dark:text-red-400',           'dot' => 'bg-red-500'],
        ];
        $firstActiveKanbanCol = collect($kanbanColumns)->search(fn ($col) => ($col['total'] ?? 0) > 0) ?: $kanbanColumns->keys()->first();
    @endphp
    <div x-data="{ mobileCol: @js($firstActiveKanbanCol) }" wire:poll.visible.60s class="space-y-3">
        {{-- Abas por coluna no celular (uma coluna por vez) --}}
        <div class="flex gap-1.5 overflow-x-auto pb-1 md:hidden" role="tablist" aria-label="Etapas dos pedidos">
            @foreach($kanbanColumns as $status => $col)
                @php $meta = $kanbanMeta[$status] ?? ['label' => $status, 'dot' => 'bg-neutral-400']; @endphp
                <button
                    type="button"
                    role="tab"
                    @click="mobileCol = '{{ $status }}'"
                    :aria-selected="(mobileCol === '{{ $status }}').toString()"
                    :class="mobileCol === '{{ $status }}' ? 'bg-brand-500 text-white border-brand-500' : 'bg-white text-neutral-700 border-neutral-200 dark:bg-zinc-800 dark:text-neutral-200 dark:border-zinc-700'"
                    class="inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-semibold transition-colors"
                >
                    <span>{{ $meta['label'] }}</span>
                    <span class="rounded-full bg-black/10 px-1.5 py-0.5 text-[11px] num">{{ $col['total'] }}</span>
                </button>
            @endforeach
        </div>

    <div
        x-data="ordersKanban('{{ $this->getId() }}', @js($canUpdate))"
        class="flex gap-3 overflow-x-auto pb-4"
        style="min-height: 60vh"
    >
        @foreach($kanbanColumns as $status => $col)
        @php
            $meta = $kanbanMeta[$status] ?? [
                'label' => $status,
                'bg' => 'bg-neutral-100 dark:bg-zinc-700',
                'text' => 'text-neutral-600 dark:text-neutral-300',
                'dot' => 'bg-neutral-400',
            ];
            $collapsed = $col['total'] === 0 && count($col['orders']) === 0;
        @endphp
        <div wire:key="kanban-col-{{ $status }}"
             :class="mobileCol === '{{ $status }}' ? 'flex max-md:w-full' : 'hidden md:flex'"
             @class(['flex-none flex-col', 'md:w-72' => ! $collapsed, 'md:w-12' => $collapsed])>
            {{-- Column header --}}
            <div @class(['flex items-center gap-2 mb-3 px-1', 'md:flex-col' => $collapsed])>
                <span class="w-2 h-2 rounded-full {{ $meta['dot'] }} shrink-0"></span>
                <span @class(['text-sm font-semibold text-neutral-700 dark:text-neutral-200', 'md:order-last md:[writing-mode:vertical-rl] md:whitespace-nowrap' => $collapsed])>{{ $meta['label'] }}</span>
                <span @class(['text-xs font-medium px-1.5 py-0.5 rounded-full num', $meta['bg'], $meta['text'], 'ml-auto' => ! $collapsed])>
                    {{ $col['total'] }}
                </span>
            </div>

            {{-- Drop zone --}}
            <div
                data-kanban-col="{{ $status }}"
                @class(['rounded-xl space-y-2 transition-colors', $meta['bg'], 'p-2 min-h-24' => ! $collapsed, 'flex-1 min-h-48' => $collapsed])
            >
                @forelse($col['orders'] as $order)
                @php
                    $showTimer = in_array($order->status, ['preparing', 'ready', 'out_for_delivery'], true) && ! $order->awaitingAcceptance();
                    $progress = $showTimer ? \App\Services\Order\PrepTimeEstimator::progress($order) : null;
                    $nextAction = null;
                    if ($canUpdate && ! $order->awaitingAcceptance() && ! $order->needsPdvPaymentConfirmation() && ! $order->isClosed()) {
                        $marketplace = $order->marketplaceDetails();
                        $nextAction = $marketplace ? match (true) {
                            $order->ifoodDetails()?->canStartPreparation() === true => ['status' => 'preparing', 'label' => 'Iniciar preparo'],
                            $marketplace->canMarkReady() => ['status' => 'ready', 'label' => 'Marcar pronto'],
                            $marketplace->canDispatch() => ['status' => 'out_for_delivery', 'label' => 'Saiu para entrega'],
                            default => null,
                        } : match ($order->status) {
                            'paid' => ['status' => 'preparing', 'label' => 'Iniciar preparo'],
                            'preparing' => ['status' => 'ready', 'label' => 'Marcar pronto'],
                            'ready' => $order->isDeliveryOrder()
                                ? ['status' => 'out_for_delivery', 'label' => 'Saiu para entrega']
                                : ['status' => 'delivered', 'label' => 'Marcar entregue'],
                            'out_for_delivery' => ['status' => 'delivered', 'label' => 'Marcar entregue'],
                            default => null,
                        };
                    }
                @endphp
                <div
                    wire:key="kanban-card-{{ $order->id }}"
                    data-order-id="{{ $order->id }}"
                    data-channel="{{ $order->channel }}"
                    class="bg-white dark:bg-zinc-800 rounded-lg p-3 shadow-sm border border-neutral-200 dark:border-zinc-700 select-none {{ $canUpdate ? 'cursor-grab active:cursor-grabbing' : 'cursor-default opacity-75' }}"
                >
                    <div class="flex items-start justify-between gap-2 mb-1">
                        <a href="{{ route('admin.orders.show', $order) }}"
                           class="tap inline-flex items-center font-mono text-xs font-semibold text-neutral-800 dark:text-neutral-100 hover:underline num">
                            {{ $order->displayNumber() }}
                        </a>
                        <a href="{{ route('admin.orders.receipt', $userStation ? ['order' => $order->id, 'station' => $userStation] : $order) }}" target="_blank" rel="noopener noreferrer"
                           title="{{ $userStation ? 'Imprimir cupom '.$userStation : 'Imprimir cupom' }}"
                           aria-label="Imprimir cupom do pedido {{ $order->displayNumber() }}"
                           @click.prevent="printStation({{ $order->id }}, '{{ $userStation ?: 'geral' }}', $el.href)"
                           class="tap-icon shrink-0 p-0.5 text-neutral-600 dark:text-neutral-400 hover:text-neutral-800 dark:hover:text-neutral-100 rounded transition-colors">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                            </svg>
                        </a>
                    </div>
                    <p class="text-sm text-neutral-700 dark:text-neutral-300 truncate">{{ $order->customer->name ?? '—' }}</p>
                    <span @class([
                        'inline-block text-xs px-1.5 py-0.5 rounded font-medium',
                        'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-400' => $order->channel === 'ifood',
                        'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-400' => $order->channel === '99food',
                        'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/40 dark:text-yellow-300' => $order->channel === 'keeta',
                        'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300' => ! $order->isMarketplaceOrder(),
                    ])>{{ ($marketplace = $order->marketplaceDetails()) ? $marketplace->channelLabel().' · '.$marketplace->orderTypeLabel() : $order->origin_label }}</span>

                    <p class="mt-2 line-clamp-2 text-xs">{{ $order->items->map(fn($i)=>$i->quantity.'× '.$i->product_name)->join(' · ') }}</p>
                    @include('livewire.admin.orders.partials.progress')

                    @if ($order->awaitingAcceptance())
                        <div class="mt-2">
                            @include('livewire.admin.orders.partials.order-acceptance', ['canAccept' => $canUpdate, 'canReject' => $canUpdate])
                        </div>
                    @endif
                    <div class="flex items-center justify-between mt-2">
                        <p class="text-xs text-neutral-500 dark:text-neutral-400 num">{{ $order->created_at->format('d/m H:i') }}</p>
                        <p class="text-sm font-bold text-neutral-800 dark:text-neutral-100 num">R$ {{ number_format($order->total, 2, ',', '.') }}</p>
                    </div>
                    @if(auth()->user()->isSuperAdmin() && $order->company)
                        <p class="text-xs font-medium text-brand-600 dark:text-brand-400 mt-1 truncate">{{ $order->company->name }}</p>
                    @endif
                    @if ($order->scheduled_at)
                        <p class="text-xs text-brand-600 dark:text-brand-400 font-medium mt-1 num">{{ $order->scheduled_at->setTimezone(config('app.timezone'))->format('d/m H:i') }}</p>
                    @endif
                    @if ($canUpdate && $order->needsPdvPaymentConfirmation())
                        <button wire:click.stop="openConfirmPaymentModal({{ $order->id }})"
                                class="w-full mt-2 min-h-9 py-1.5 text-xs font-semibold rounded-lg bg-green-100 text-green-700 hover:bg-green-200 dark:bg-green-900/30 dark:text-green-400 dark:hover:bg-green-900/50 transition-colors">
                            Confirmar pagamento
                        </button>
                    @elseif ($nextAction)
                        <button type="button"
                                wire:click.stop="updateOrderStatus({{ $order->id }}, '{{ $nextAction['status'] }}')"
                                wire:loading.attr="disabled"
                                wire:target="updateOrderStatus({{ $order->id }}, '{{ $nextAction['status'] }}')"
                                class="w-full mt-2 min-h-9 py-1.5 text-xs font-semibold rounded-lg bg-brand-500 text-white hover:bg-brand-600 transition-colors disabled:opacity-50">
                            {{ $nextAction['label'] }}
                        </button>
                    @endif
                </div>
                @empty
                <div @class(['flex items-center justify-center h-16 text-xs text-neutral-600 dark:text-neutral-400', 'md:sr-only' => $collapsed])>
                    Nenhum pedido
                </div>
                @endforelse

                @if($col['hasMore'])
                <button
                    wire:click="loadMoreKanban('{{ $status }}')"
                    wire:loading.attr="disabled"
                    wire:target="loadMoreKanban('{{ $status }}')"
                    class="w-full mt-1 py-1.5 text-xs font-medium rounded-lg border border-dashed border-neutral-300 dark:border-zinc-600 text-neutral-500 dark:text-neutral-400 hover:bg-white/60 dark:hover:bg-zinc-700/60 hover:text-neutral-700 dark:hover:text-neutral-200 transition-colors disabled:opacity-50"
                >
                    <span wire:loading.remove wire:target="loadMoreKanban('{{ $status }}')">Carregar mais</span>
                    <span wire:loading wire:target="loadMoreKanban('{{ $status }}')">Carregando...</span>
                </button>
                @endif
            </div>
        </div>
        @endforeach
    </div>
    </div>
    @endif

    <x-admin.sales-suggestions context="orders" />
@endif

@if ($confirmingPaymentOrderId)
    <div role="dialog" aria-modal="true" aria-labelledby="orders-confirm-payment-title" x-data x-trap.noscroll="true" x-on:keydown.escape.window="$wire.closeConfirmPaymentModal()"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50">
        <div class="bg-white dark:bg-zinc-800 rounded-xl shadow-xl p-6 w-full max-w-md mx-4 space-y-5">
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-green-100 dark:bg-green-900/30 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 text-green-600 dark:text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                </div>
                <div>
                    <h3 id="orders-confirm-payment-title" class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">Confirmar pagamento</h3>
                    <p class="text-sm text-neutral-600 dark:text-neutral-300 mt-1">Confirmar que o pagamento foi recebido?</p>
                </div>
            </div>

            <div class="flex justify-end gap-3 pt-1">
                <button wire:click="closeConfirmPaymentModal"
                        class="px-4 py-2 text-sm text-neutral-600 hover:text-neutral-800 dark:text-neutral-400 dark:hover:text-neutral-200">
                    Cancelar
                </button>
                <button wire:click="confirmPayment({{ $confirmingPaymentOrderId }})"
                        wire:loading.attr="disabled"
                        class="px-4 py-2 text-sm font-medium bg-green-600 hover:bg-green-700 disabled:opacity-50 text-white rounded-lg transition-colors">
                    <span wire:loading.remove wire:target="confirmPayment({{ $confirmingPaymentOrderId }})">Confirmar pagamento</span>
                    <span wire:loading wire:target="confirmPayment({{ $confirmingPaymentOrderId }})">Confirmando...</span>
                </button>
            </div>
        </div>
    </div>
@endif

@if ($ifoodCancelOrderId)
    @include('livewire.admin.orders.partials.ifood-cancel-modal', ['accepted' => $ifoodCancelAccepted])
@endif

@if ($food99CancelOrderId)
    @include('livewire.admin.orders.partials.food99-cancel-modal')
@endif

@if ($keetaCancelOrderId)
    @include('livewire.admin.orders.partials.keeta-cancel-modal')
@endif

@if ($cancelOrderId)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50" role="dialog" aria-modal="true" aria-labelledby="orders-index-cancel-title" x-data x-trap.noscroll="true" x-on:keydown.escape.window="$wire.closeCancelModal()">
        <div class="bg-white dark:bg-zinc-800 rounded-xl shadow-xl p-6 w-full max-w-md mx-4 space-y-5">
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 text-red-600 dark:text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </div>
                <div>
                    <h3 id="orders-index-cancel-title" class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">{{ $rejectingOrder ? 'Recusar pedido' : 'Cancelar pedido' }}</h3>
                    <p class="text-sm text-neutral-600 dark:text-neutral-300 mt-1">Informe o motivo do cancelamento. Essa ação fica registrada no histórico do pedido com seu usuário como operador.</p>
                </div>
            </div>

            <div>
                <label for="orders-index-cancel-reason" class="text-sm font-medium text-neutral-700 dark:text-neutral-300">Motivo <span class="text-red-500">*</span></label>
                <textarea id="orders-index-cancel-reason"
                          wire:model="cancelReason"
                          rows="3"
                          placeholder="Descreva o motivo do cancelamento..."
                          class="mt-1 w-full text-sm border rounded-lg px-3 py-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100 dark:placeholder-neutral-400"></textarea>
                @error('cancelReason')
                    <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p>
                @enderror
            </div>

            @if ($cancelAsksProduction)
                <div class="rounded-lg border border-yellow-300 bg-yellow-50 p-3 dark:border-yellow-700 dark:bg-yellow-950/30">
                    <p class="text-xs font-semibold text-yellow-900 dark:text-yellow-200 mb-2">Estoque de insumos — já foi produzido?</p>
                    <div class="space-y-2 text-xs text-neutral-800 dark:text-neutral-200">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="radio" wire:model.live="cancelProductionKept" value="1">
                            <span>Sim, já produziu (manter consumo de insumos)</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="radio" wire:model.live="cancelProductionKept" value="0">
                            <span>Não, devolver insumos ao estoque</span>
                        </label>
                    </div>
                </div>
            @endif

            <div class="flex justify-end gap-3 pt-1">
                <button wire:click="closeCancelModal"
                        class="px-4 py-2 text-sm text-neutral-600 hover:text-neutral-800 dark:text-neutral-400 dark:hover:text-neutral-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-400 rounded-lg">
                    Voltar
                </button>
                <button wire:click="confirmCancel"
                        wire:loading.attr="disabled"
                        class="px-4 py-2 text-sm font-medium bg-red-600 hover:bg-red-700 disabled:opacity-50 text-white rounded-lg transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-500">
                    <span wire:loading.remove wire:target="confirmCancel">Confirmar cancelamento</span>
                    <span wire:loading wire:target="confirmCancel">Cancelando...</span>
                </button>
            </div>
        </div>
    </div>
@endif
</div>

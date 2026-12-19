<div class="space-y-6">

    <x-admin.page-header title="Dashboard" description="Vendas, pedidos e pendências da loja num só lugar." />

    @if($shift)
        @include('livewire.admin._today')
    @endif

    {{-- ══════════════ CHECKLIST DE CONFIGURAÇÃO INICIAL ══════════════ --}}
    {{-- Passos levam a Configurações, Filiais, Categorias e Produtos: só para quem abre Configurações (administrador). --}}
    @if($canSettings)
        <livewire:admin.setup-checklist />
    @endif

    <x-admin.sales-suggestions />

    {{-- ══════════════ BANNER DO TESTE GRÁTIS ══════════════ --}}
    @if($trialDaysLeft !== null)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 flex flex-col sm:flex-row sm:items-center gap-4 dark:bg-amber-900/20 dark:border-amber-700/50">
            <div class="flex-1">
                <p class="text-sm font-semibold text-amber-800 dark:text-amber-300">
                    <flux:icon.clock class="mr-1 inline size-4 align-text-bottom" aria-hidden="true" />
                    {{ $trialDaysLeft === 1 ? 'Último dia do teste grátis' : "Seu teste grátis termina em {$trialDaysLeft} dias" }}
                </p>
                <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-400">Assine para a loja não ser suspensa no fim do teste.</p>
            </div>

            <a href="{{ route('admin.billing') }}"
               class="shrink-0 inline-flex items-center gap-1.5 text-xs font-bold text-white px-4 py-2 rounded-lg transition-colors whitespace-nowrap bg-[#7A00A3] hover:bg-[#5c0079]">
                <flux:icon.rocket-launch class="size-4" aria-hidden="true" /> Assinar agora
            </a>
        </div>
    @endif

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if ($canViewStock && $stockAlerts && (($stockAlerts['negative'] ?? 0) > 0 || ($stockAlerts['low'] ?? 0) > 0))
        <div class="rounded-xl border border-yellow-300 bg-yellow-50 p-4 flex flex-wrap items-center justify-between gap-3 dark:border-yellow-700/70 dark:bg-yellow-950/30">
            <div class="flex items-start gap-3">
                <flux:icon name="exclamation-triangle" class="size-5 shrink-0 text-yellow-700 dark:text-yellow-400 mt-0.5" aria-hidden="true" />
                <div class="text-sm text-yellow-900 dark:text-yellow-100">
                    <p class="font-semibold">Atenção no estoque de insumos</p>
                    <p class="text-xs text-yellow-800 dark:text-yellow-200 mt-0.5">
                        @if (($stockAlerts['negative'] ?? 0) > 0)
                            <strong>{{ $stockAlerts['negative'] }}</strong> item(ns) com saldo negativo
                        @endif
                        @if (($stockAlerts['negative'] ?? 0) > 0 && ($stockAlerts['low'] ?? 0) > 0)
                            ·
                        @endif
                        @if (($stockAlerts['low'] ?? 0) > 0)
                            <strong>{{ $stockAlerts['low'] }}</strong> item(ns) abaixo do estoque mínimo
                        @endif
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if (($stockAlerts['low'] ?? 0) > 0 && $canViewStockShopping)
                    <flux:button size="sm" variant="filled" :href="route('admin.stock.shopping')" wire:navigate>Ver lista de compras</flux:button>
                @endif
                @if (($stockAlerts['negative'] ?? 0) > 0 && $canViewStockCounts)
                    <flux:button size="sm" variant="ghost" :href="route('admin.stock.counts')" wire:navigate>Fazer contagem</flux:button>
                @endif
            </div>
        </div>
    @endif

    @if(isset($currentCompany) && $currentCompany->plan && $canSettings)
        <a href="{{ route('admin.billing') }}"
           class="flex items-center justify-between bg-white border rounded-xl p-4 shadow-sm hover:border-purple-300 transition-colors dark:bg-zinc-800 dark:border-zinc-700 dark:hover:border-purple-700">
            <div>
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Plano atual</p>
                <p class="text-xl font-bold mt-1
                    {{ ($currentCompany->isPro() || $currentCompany->isVeddi()) ? 'text-brand-600 dark:text-brand-400' :
                       ($currentCompany->isEssencial() ? 'text-purple-700 dark:text-purple-400' :
                       'text-neutral-600 dark:text-neutral-300') }}">
                    {{ $currentCompany->plan->label() }}
                </p>
                @if(! $currentCompany->isPro() && ! $currentCompany->isVeddi())
                    <p class="text-xs text-purple-600 dark:text-purple-400 mt-0.5">Ver planos →</p>
                @endif
            </div>
            <div class="w-10 h-10 rounded-xl flex items-center justify-center text-xl shrink-0
                {{ ($currentCompany->isPro() || $currentCompany->isVeddi()) ? 'bg-amber-100 dark:bg-amber-900/30' :
                   ($currentCompany->isEssencial() ? 'bg-purple-100 dark:bg-purple-900/30' :
                   'bg-neutral-100 dark:bg-zinc-700') }}">
                <flux:icon :name="($currentCompany->isPro() || $currentCompany->isVeddi()) ? 'star' : 'cube'" class="size-5" aria-hidden="true" />
            </div>
        </a>
    @endif

    {{-- @if($companyId !== 0)
        <a href="{{ route('admin.wallet') }}"
           class="flex items-center justify-between bg-white border rounded-xl p-4 shadow-sm hover:border-purple-300 transition-colors dark:bg-zinc-800 dark:border-zinc-700 dark:hover:border-purple-700">
            <div>
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Disponível para saque</p>
                <p class="text-2xl font-bold mt-1 {{ $availableBalance < 0 ? 'text-red-600 dark:text-red-400' : 'text-emerald-600 dark:text-emerald-400' }}">
                    R$ {{ number_format($availableBalance, 2, ',', '.') }}
                </p>
            </div>
            <div class="w-10 h-10 rounded-xl bg-emerald-100 dark:bg-emerald-900/30 flex items-center justify-center text-xl shrink-0">
                💰
            </div>
        </a>
    @endif --}}

    @if($canViewOrders)
        @unless($shift)
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Pedidos hoje</p>
                <p class="text-3xl font-bold text-brand-600 mt-1 dark:text-brand-400">{{ $todayOrders->count() }}</p>
            </div>
            @unless ($isCaixa)
                <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                    <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Receita hoje</p>
                    <p class="text-2xl font-bold text-green-600 mt-1 dark:text-green-400">R$ {{ number_format($todayRevenue, 2, ',', '.') }}</p>
                </div>
            @endunless
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Em preparo</p>
                <p class="text-3xl font-bold text-blue-600 mt-1 dark:text-blue-400">{{ $pendingOrders }}</p>
            </div>
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Total pedidos</p>
                <p class="text-3xl font-bold text-neutral-800 mt-1 dark:text-neutral-100">{{ $totalOrders }}</p>
            </div>
        </div>

        @endunless
        @if ($canCompareBranches)
            <livewire:admin.branch-comparison />
        @endif

        <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
            <div class="px-4 py-3 border-b flex items-center justify-between dark:border-zinc-700">
                <h2 class="font-semibold text-neutral-700 dark:text-neutral-200">Pedidos de hoje</h2>
                <a href="{{ route('admin.orders.index') }}" class="tap text-xs text-brand-600 hover:underline dark:text-brand-400">Ver todos</a>
            </div>
            <div class="divide-y dark:divide-zinc-700">
                @forelse ($todayOrders->sortByDesc('created_at')->take(10) as $order)
                    <a href="{{ route('admin.orders.show', $order) }}"
                        class="flex items-center justify-between px-4 py-3 hover:bg-neutral-50 transition-colors dark:hover:bg-zinc-700/50">
                        <div>
                            <p class="font-mono text-sm font-semibold dark:text-neutral-100">{{ $order->order_number }}</p>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $order->customer->name ?? '—' }}</p>
                        </div>
                        <div class="text-right">
                            @unless ($isCaixa)
                                <p class="text-sm font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($order->total, 2, ',', '.') }}</p>
                            @endunless
                            <x-admin.order-status :order="$order" />
                        </div>
                    </a>
                @empty
                    <p class="px-4 py-6 text-sm text-neutral-500 dark:text-neutral-400 text-center">Nenhum pedido hoje.</p>
                @endforelse
            </div>
        </div>
    @endif

    {{-- ══════════════ CARD BOAS-VINDAS / EXPLICAÇÃO DO SISTEMA ══════════════ --}}
    <div class="rounded-2xl overflow-hidden shadow-sm border border-purple-100 dark:border-purple-900/30">
        {{-- Header com gradiente da empresa --}}
        <div class="px-6 py-5 text-white" style="background: linear-gradient(135deg, #5c0079 0%, #7A00A3 60%, #9B10C8 100%);">
            <div class="flex items-center gap-4">
                <div class="w-12 h-12 rounded-xl bg-white/15 border border-white/25 flex items-center justify-center shrink-0 overflow-hidden">
                    @if(isset($currentCompany) && $currentCompany->logo_path)
                        <img src="{{ $currentCompany->logo_url }}" class="w-full h-full object-cover" alt="">
                    @else
                        <img src="{{ asset('logo_branca.png') }}" class="w-full h-full object-cover" alt="">
                    @endif
                </div>
                <div>
                    <h2 class="text-xl font-black leading-tight">
                        {{ isset($currentCompany) ? $currentCompany->name : config('app.name') }}
                    </h2>
                    @if(isset($currentCompany) && $currentCompany->tagline)
                        <p class="text-white/70 text-sm mt-0.5">{{ $currentCompany->tagline }}</p>
                    @endif
                    @if(isset($currentCompany) && $currentCompany->plan)
                        <span class="inline-flex items-center gap-1 text-xs font-bold px-2 py-0.5 rounded-full mt-1
                            {{ ($currentCompany->isPro() || $currentCompany->isVeddi()) ? 'bg-brand-400/30 text-brand-200' :
                               ($currentCompany->isEssencial() ? 'bg-purple-300/30 text-purple-100' :
                               'bg-white/20 text-white/80') }}">
                            <flux:icon :name="($currentCompany->isPro() || $currentCompany->isVeddi()) ? 'star' : 'cube'" class="size-3.5" aria-hidden="true" />
                            Plano {{ $currentCompany->plan->label() }}
                        </span>
                    @endif
                </div>
            </div>
        </div>

        {{-- Corpo: explicação do sistema + atalhos --}}
        <div class="bg-white dark:bg-zinc-800 px-6 py-5">
            @php
                $hasAnyQuickAction = $canViewOrders || $canViewBranches || $canViewProducts || $canSettings;
            @endphp

            @if($hasAnyQuickAction)
                <p class="text-sm font-semibold text-neutral-700 dark:text-neutral-200 mb-4">O que você pode fazer neste painel:</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    @if($canViewOrders)
                        <a href="{{ route('admin.orders.index') }}" class="flex items-start gap-3 p-3 rounded-xl border border-gray-100 hover:border-purple-200 transition-all dark:border-zinc-700 dark:hover:border-purple-800/50 dark:hover:bg-purple-900/20">
                            <div class="w-8 h-8 rounded-lg bg-amber-100 dark:bg-amber-900/30 flex items-center justify-center shrink-0 text-amber-700 dark:text-amber-300"><flux:icon.clipboard-document-list class="size-4" aria-hidden="true" /></div>
                            <div>
                                <p class="text-sm font-bold text-neutral-800 dark:text-neutral-100 leading-tight">Pedidos</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">Acompanhe e gerencie pedidos em tempo real.</p>
                            </div>
                        </a>
                    @endif
                    @if($canViewBranches)
                        <a href="{{ route('admin.branches.index') }}" class="flex items-start gap-3 p-3 rounded-xl border border-gray-100 hover:border-purple-200 transition-all dark:border-zinc-700 dark:hover:border-purple-800/50 dark:hover:bg-purple-900/20 ">
                            <div class="w-8 h-8 rounded-lg bg-blue-100 dark:bg-blue-900/30 flex items-center justify-center shrink-0 text-blue-700 dark:text-blue-300"><flux:icon.building-storefront class="size-4" aria-hidden="true" /></div>
                            <div>
                                <p class="text-sm font-bold text-neutral-800 dark:text-neutral-100 leading-tight">Filiais</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">Cadastre filiais com horário de funcionamento.</p>
                            </div>
                        </a>
                    @endif
                    @if($canViewProducts)
                        <a href="{{ route('admin.products.index') }}" class="flex items-start gap-3 p-3 rounded-xl border border-gray-100 hover:border-purple-200 transition-all dark:border-zinc-700 dark:hover:border-purple-800/50 dark:hover:bg-purple-900/20">
                            <div class="w-8 h-8 rounded-lg bg-green-100 dark:bg-green-900/30 flex items-center justify-center shrink-0 text-green-700 dark:text-green-300"><flux:icon.shopping-bag class="size-4" aria-hidden="true" /></div>
                            <div>
                                <p class="text-sm font-bold text-neutral-800 dark:text-neutral-100 leading-tight">Produtos</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">Gerencie cardápio, preços e disponibilidade por filial.</p>
                            </div>
                        </a>
                    @endif
                    @if($canViewStock)
                        <a href="{{ route('admin.stock.index') }}" wire:navigate class="flex items-start gap-3 p-3 rounded-xl border border-gray-100 hover:border-purple-200 transition-all dark:border-zinc-700 dark:hover:border-purple-800/50 dark:hover:bg-purple-900/20">
                            <div class="w-8 h-8 rounded-lg bg-purple-100 dark:bg-purple-900/30 flex items-center justify-center shrink-0 text-purple-700 dark:text-purple-300">
                                <flux:icon name="archive-box" class="size-4" aria-hidden="true" />
                            </div>
                            <div>
                                <p class="text-sm font-bold text-neutral-800 dark:text-neutral-100 leading-tight">Estoque</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">Insumos, compras, NF-e, contagem{{ $canViewCostReports ? ' e CMV' : '' }}.</p>
                            </div>
                        </a>
                    @endif
                    @if($canSettings)
                        <a href="{{ route('admin.settings') }}" class="flex items-start gap-3 p-3 rounded-xl border border-gray-100 hover:border-purple-200 transition-all dark:border-zinc-700 dark:hover:border-purple-800/50 dark:hover:bg-purple-900/20">
                            <div class="w-8 h-8 rounded-lg bg-purple-100 dark:bg-purple-900/30 flex items-center justify-center shrink-0 text-purple-700 dark:text-purple-300"><flux:icon.cog-6-tooth class="size-4" aria-hidden="true" /></div>
                            <div>
                                <p class="text-sm font-bold text-neutral-800 dark:text-neutral-100 leading-tight">Configurações</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">Personalize cores, logo, slogan e pagamento PIX.</p>
                            </div>
                        </a>
                    @endif
                </div>
            @endif

            {{-- Link direto para o chat --}}
            <div class="{{ $hasAnyQuickAction ? 'mt-4 pt-4 border-t border-gray-100 dark:border-zinc-700' : '' }} flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Link do chat de pedidos:</p>
                    <p class="text-sm font-mono font-semibold text-neutral-700 dark:text-neutral-200 mt-0.5">
                        {{ url('/') }}/{{ $currentCompany->slug ?? '' }}
                    </p>
                </div>
                <a
                    href="{{ url('/' . ($currentCompany->slug ?? '')) }}"
                    target="_blank"
                    class="shrink-0 inline-flex items-center gap-1.5 text-xs font-bold text-white px-4 py-2 rounded-lg transition-colors"
                    style="background: #7A00A3;"
                    onmouseover="this.style.background='#5c0079'" onmouseout="this.style.background='#7A00A3'"
                >
                    Abrir chat de pedidos
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                    </svg>
                </a>
            </div>
        </div>
    </div>

    @if($companyId !== 0)
        {{-- Broadcast: atualiza saldo da carteira em tempo real --}}
        <div
            wire:ignore
            x-data
            x-init="
                if (window.Echo) {
                    window.Echo.private('wallet.{{ $companyId }}')
                        .listen('WalletBalanceUpdated', () => {
                            $wire.refreshBalance();
                        });
                }
            "
        ></div>
    @endif
</div>

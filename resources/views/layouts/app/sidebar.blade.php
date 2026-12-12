@props(['bodyClass' => 'min-h-screen', 'orderNotifications' => true, 'title' => null])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head', ['title' => $title])
    </head>
    @php
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();
        $can = fn(string $perm) => $company && $user?->hasPermission($perm, $company);
        $roleSlug = $company ? $user?->roleForCompany($company) : null;
        // Tipo criado pela empresa: o menu segue só as permissões marcadas nele.
        $isCustomRole = $roleSlug && \App\Models\Role::where('company_id', $company->id)->where('slug', $roleSlug)->exists();
        // Garçom só opera mesas/comandas — sem acesso ao dashboard nem ao resto do painel.
        $isWaiterOnly = !$isCustomRole && $can('pdv.waiter_operate') && !$can('pdv.operate');
        $canWaiterPdv = $can('pdv.waiter_operate') && $company?->waiter_module_enabled;
        // Entregador só opera a fila de entregas — sem acesso ao dashboard nem ao resto do painel.
        $isDeliveryOnly = $roleSlug === 'entrega';
        // Cozinha/bar só operam a própria fila de pedidos — sem acesso ao dashboard nem ao resto do painel.
        $isStationOnly = in_array($roleSlug, ['cozinha', 'bar'], true);
        // Caixa não precisa de notificações de pedido — opera o PDV diretamente.
        $isCashier = $roleSlug === 'caixa';
        // Guia de primeiros passos: só enquanto setup_state existe e ainda não tem completed_at.
        $showSetupGuide = $company && is_array($company->setup_state) && ! isset($company->setup_state['completed_at']);
        $canPauseProducts = $company && $user?->canPauseProducts($company);
        // Sino, toasts e alarme abrem o pedido: sem orders.view (ex.: tipo só de garçom) cada clique dava 403.
        $showOrderNotifications = $orderNotifications && !$isWaiterOnly && !$isCashier && ($user?->isSuperAdmin() || $can('orders.view')) && !request()->routeIs('admin.pdv*');
    @endphp
    <body class="{{ $bodyClass }} bg-[#f8f8fb] dark:bg-[#0d1825]">
        <a href="#main-content"
           class="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50 focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-[#7A00A3] focus:shadow-lg focus:ring-2 focus:ring-[#7A00A3]">
            Pular para o conteúdo principal
        </a>
        <flux:sidebar sticky collapsible="mobile" class="veddi-sidebar border-e border-[#5c0079]">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ $user ? route($user->homeRouteName()) : route('admin.dashboard') }}" wire:navigate />

                @auth
                    @if(!auth()->user()?->isSuperAdmin() && $showOrderNotifications)
                        <livewire:admin.notification-bell />
                    @endif
                @endauth

                <flux:sidebar.collapse class="lg:hidden" />

            </flux:sidebar.header>

            @php
                // Seletor de empresa: só aparece pra quem tem vínculo com mais de uma empresa.
                $switchableCompanies = ($user && ! $user->isSuperAdmin())
                    ? $user->companies()->orderBy('companies.name')->get()
                    : collect();
            @endphp
            @if($switchableCompanies->count() > 1)
                <div class="px-3 pb-2" data-test="company-switcher">
                    <flux:dropdown position="bottom" align="start">
                        <flux:button variant="filled" icon="building-storefront" icon-trailing="chevron-down" class="w-full justify-between">
                            {{ $company?->name ?? 'Selecionar empresa' }}
                        </flux:button>

                        <flux:menu>
                            <flux:menu.radio.group>
                                @foreach($switchableCompanies as $switchable)
                                    <form method="POST" action="{{ route('admin.company.switch') }}">
                                        @csrf
                                        <input type="hidden" name="company_id" value="{{ $switchable->id }}">
                                        <flux:menu.item
                                            type="submit"
                                            :icon="$switchable->id === $company?->id ? 'check' : null"
                                        >
                                            {{ $switchable->name }}
                                        </flux:menu.item>
                                    </form>
                                @endforeach
                            </flux:menu.radio.group>
                        </flux:menu>
                    </flux:dropdown>
                </div>
            @endif

            <flux:sidebar.nav>

                @if(auth()->user()?->isSuperAdmin())
                    <flux:sidebar.group heading="Administração" class="grid">
                        <flux:sidebar.item icon="home" :href="route('superadmin.dashboard')" :current="request()->routeIs('superadmin.dashboard')" wire:navigate>
                            Dashboard
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="building-office-2" :href="route('superadmin.companies.index')" :current="request()->routeIs('superadmin.companies.*')" wire:navigate>
                            Empresas
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="users" :href="route('superadmin.users.index')" :current="request()->routeIs('superadmin.users.*')" wire:navigate>
                            Usuários
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="key" :href="route('superadmin.permissions.index')" :current="request()->routeIs('superadmin.permissions.*')" wire:navigate>
                            Permissões
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="chat-bubble-left-ellipsis" :href="route('superadmin.whatsapp.index')" :current="request()->routeIs('superadmin.whatsapp.*')" wire:navigate>
                            WhatsApp
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="link" :href="route('superadmin.integrations.index')" :current="request()->routeIs('superadmin.integrations.*')" wire:navigate>
                            Integrações
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="envelope" :href="route('superadmin.marketing.campaigns.index')" :current="request()->routeIs('superadmin.marketing.*')" wire:navigate>
                            E-mail marketing
                        </flux:sidebar.item>
                    </flux:sidebar.group>
                @else
                    @if($isWaiterOnly)
                        @if($company?->pdv_module_enabled && $company?->waiter_module_enabled)
                            <flux:sidebar.group heading="PDV" class="grid">
                                <flux:sidebar.item icon="table-cells" :href="route('admin.pdv.tabs')" :current="request()->routeIs('admin.pdv.tabs')" wire:navigate>
                                    Mesas / Comandas
                                </flux:sidebar.item>
                            </flux:sidebar.group>
                        @endif
                    @elseif($isDeliveryOnly)
                        <flux:sidebar.group heading="Entregas" class="grid">
                            <flux:sidebar.item icon="truck" :href="route('admin.orders.index')" :current="request()->routeIs('admin.orders.*')" wire:navigate>
                                Minhas entregas
                            </flux:sidebar.item>
                        </flux:sidebar.group>
                    @elseif($isStationOnly)
                        <flux:sidebar.group heading="Minha fila" class="grid">
                            <flux:sidebar.item icon="fire" :href="route('admin.orders.index')" :current="request()->routeIs('admin.orders.*')" wire:navigate>
                                Pedidos
                            </flux:sidebar.item>
                        </flux:sidebar.group>
                        @if($can('pdv.sell') && $company?->pdv_module_enabled)
                            <flux:sidebar.group heading="PDV" class="grid">
                                <flux:sidebar.item icon="computer-desktop" :href="route('admin.pdv.checkout')" :current="request()->routeIs('admin.pdv.checkout')" wire:navigate>
                                    Venda direta
                                </flux:sidebar.item>
                            </flux:sidebar.group>
                        @endif
                        @if($canPauseProducts)
                            <flux:sidebar.group heading="Cardápio" class="grid">
                                <flux:sidebar.item icon="pause-circle" :href="route('admin.products.pauses')" :current="request()->routeIs('admin.products.pauses')" wire:navigate>
                                    Pausar produtos
                                </flux:sidebar.item>
                            </flux:sidebar.group>
                        @endif
                        @php $stationStockRoute = \App\Support\Stock\StockNavigation::primaryRoute($user, $company); @endphp
                        @if($stationStockRoute)
                            <flux:sidebar.group heading="Estoque" class="grid">
                                <flux:sidebar.item icon="archive-box" :href="route($stationStockRoute)" :current="request()->routeIs('admin.stock.*')" wire:navigate>
                                    Estoque
                                </flux:sidebar.item>
                            </flux:sidebar.group>
                        @endif
                    @else

                    {{-- Dashboard é do painel administrativo (User::canAccessDashboard): caixa e demais papéis operacionais não veem. --}}
                    @if($company && $user?->canAccessDashboard($company))
                        <flux:sidebar.group :heading="__('Plataforma')" class="grid">
                            <flux:sidebar.item icon="home" :href="route('admin.dashboard')" :current="request()->routeIs('admin.dashboard')" wire:navigate>
                                {{ __('Dashboard') }}
                            </flux:sidebar.item>
                            @if($showSetupGuide && $user?->isCompanyAdmin($company) && $can('company.settings'))
                                <flux:sidebar.item icon="flag" :href="route('admin.setup')" :current="request()->routeIs('admin.setup')">
                                    {{ __('Primeiros passos') }}
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    {{-- Pedido do totem "pagar no caixa" é recebido em PDV › Comandas; não há item de menu próprio. --}}
                    @php
                        // Itens vendidos é só de company_admin, sem chave de permissão: papel customizado nunca vê nem acessa.
                        $showSoldItems = $company && $user?->isCompanyAdmin($company);
                    @endphp
                    @if($can('orders.view') || $can('orders.report') || $showSoldItems)
                        <flux:sidebar.group heading="Pedidos" class="grid">
                            @if($can('orders.view'))
                                <flux:sidebar.item icon="list-bullet" :href="route('admin.orders.index')" :current="request()->routeIs('admin.orders.index') || request()->routeIs('admin.orders.show')" wire:navigate>
                                    Pedidos
                                </flux:sidebar.item>
                            @endif
                            @if($can('orders.report'))
                                <flux:sidebar.item icon="chart-bar" :href="route('admin.orders.report')" :current="request()->routeIs('admin.orders.report')" wire:navigate>
                                    Relatório de pedidos
                                </flux:sidebar.item>
                            @endif
                            @if($showSoldItems)
                                <flux:sidebar.item icon="presentation-chart-line" :href="route('admin.reports.sold-items')" :current="request()->routeIs('admin.reports.sold-items')" wire:navigate>
                                    Itens vendidos
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    @if(($can('pdv.operate') || $can('pdv.sell') || $canWaiterPdv) && $company?->pdv_module_enabled)
                        <flux:sidebar.group heading="PDV" class="grid">
                                <flux:sidebar.item icon="computer-desktop" :href="route('admin.pdv')" :current="request()->routeIs('admin.pdv') || request()->routeIs('admin.pdv.checkout') || request()->routeIs('admin.pdv.tabs')" wire:navigate>
                                    PDV
                                </flux:sidebar.item>
                                @if($can('pdv.operate'))
                                    <flux:sidebar.item icon="chart-bar" :href="route('admin.pdv.report')" :current="request()->routeIs('admin.pdv.report')" wire:navigate>
                                        Relatório PDV
                                    </flux:sidebar.item>
                                @endif
                        </flux:sidebar.group>
                    @endif

                    @php
                        // Gerente (papel travado numa filial) vê só a própria: "Minha filial" em vez de "Filiais".
                        $isBranchManager = $company && $user?->isBranchManager($company);
                        $isBranchScoped = $company && $user?->isBranchScoped($company);
                        // As rotas de filiais/cardápio/cupons só aceitam admin, gerente e papéis customizados; caixa/cozinha/bar levariam 403.
                        $canAdminOrManagerRoutes = ! $isBranchScoped || $isBranchManager;
                        $showBranches   = $can('branches.view') && $canAdminOrManagerRoutes;
                        $showCategories = $can('categories.view') && $canAdminOrManagerRoutes;
                        $showProducts   = $can('products.view') && $canAdminOrManagerRoutes;
                        $stockPrimaryRoute = \App\Support\Stock\StockNavigation::primaryRoute($user, $company);
                        $showCostReports = \App\Support\Stock\StockNavigation::canViewCostReports($user, $company);
                        $showStock      = $stockPrimaryRoute !== null || $showCostReports;
                        $showCoupons    = $can('coupons.view') && $canAdminOrManagerRoutes;
                        $showPauses     = $canPauseProducts;
                        $showCardapio   = $showCategories || $showProducts || $showCoupons || $showPauses;
                    @endphp

                    {{-- Filial é a loja (endereço, horários, entrega, impressoras), não item de cardápio: grupo próprio, antes do cardápio. --}}
                    @if($showBranches)
                        <flux:sidebar.group heading="Loja" class="grid">
                            <flux:sidebar.item icon="building-storefront" :href="route('admin.branches.index')" :current="request()->routeIs('admin.branches.*')" wire:navigate>
                                {{ $isBranchScoped ? 'Minha filial' : 'Filiais' }}
                            </flux:sidebar.item>
                        </flux:sidebar.group>
                    @endif

                    @if($showCardapio)
                        <flux:sidebar.group heading="Cardápio" class="grid">
                            @if($showCategories)
                                <flux:sidebar.item icon="tag" :href="route('admin.categories.index')" :current="request()->routeIs('admin.categories.*')" wire:navigate>
                                    Categorias
                                </flux:sidebar.item>
                            @endif
                            @if($showProducts)
                                <flux:sidebar.item icon="shopping-bag" :href="route('admin.products.index')" :current="request()->routeIs('admin.products.*') && ! request()->routeIs('admin.products.pauses')" wire:navigate>
                                    Produtos
                                </flux:sidebar.item>
                            @endif
                            @if($showPauses)
                                <flux:sidebar.item icon="pause-circle" :href="route('admin.products.pauses')" :current="request()->routeIs('admin.products.pauses')" wire:navigate>
                                    Pausar produtos
                                </flux:sidebar.item>
                            @endif
                            @if($showCoupons)
                                <flux:sidebar.item icon="ticket" :href="route('admin.coupons.index')" :current="request()->routeIs('admin.coupons.*')" wire:navigate>
                                    Cupons
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    @if($showStock)
                        <flux:sidebar.group heading="Estoque" class="grid">
                            @if($stockPrimaryRoute)
                                <flux:sidebar.item icon="archive-box" :href="route($stockPrimaryRoute)" :current="request()->routeIs('admin.stock.*') && ! request()->routeIs('admin.stock.cost-reports')" wire:navigate>
                                    Estoque
                                </flux:sidebar.item>
                            @endif
                            @if($showCostReports)
                                <flux:sidebar.item icon="chart-bar" :href="route('admin.stock.cost-reports')" :current="request()->routeIs('admin.stock.cost-reports')" wire:navigate>
                                    Relatórios de custo
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    @if($company?->canUseFiscalNotes() && ($can('fiscal.view') || $can('fiscal.issue') || $can('fiscal.settings')))
                        <flux:sidebar.group heading="Fiscal" class="grid">
                            @if($can('fiscal.view'))
                                <flux:sidebar.item icon="clipboard-document-check" :href="route('admin.fiscal.control')" :current="request()->routeIs('admin.fiscal.control')" wire:navigate>
                                    Controle de notas
                                </flux:sidebar.item>
                            @endif
                            @if($can('fiscal.view') || $can('fiscal.issue'))
                                <flux:sidebar.item icon="document-text" :href="route('admin.fiscal.notes')" :current="request()->routeIs('admin.fiscal.notes')" wire:navigate>
                                    Notas Fiscais
                                </flux:sidebar.item>
                            @endif
                            @if(\App\Support\Fiscal\FiscalCorrectionLinks::canEditProducts($user, $company))
                                <flux:sidebar.item icon="squares-plus" :href="route('admin.fiscal.templates')" :current="request()->routeIs('admin.fiscal.templates')" wire:navigate>
                                    Tributação em lote
                                </flux:sidebar.item>
                            @endif
                            @if($can('fiscal.settings'))
                                <flux:sidebar.item icon="cog-6-tooth" :href="route('admin.fiscal.config')" :current="request()->routeIs('admin.fiscal.config')" wire:navigate>
                                    Dados fiscais
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    @php
                        // Rotas só de company_admin (Role::ADMIN_ONLY_PERMISSIONS): com a permissão por
                        // override individual, outro papel veria o item e levaria 403 ao clicar.
                        $isCompanyAdmin = $company && $user?->isCompanyAdmin($company);
                        $showUsers = $isCompanyAdmin && ($can('users.view') || $can('users.manage'));
                        $showRoles = $isCompanyAdmin && $can('roles.manage');
                        $showSettings = $isCompanyAdmin && $can('company.settings');
                        $showCardReconciliation = $company?->pdv_module_enabled && ($isCompanyAdmin || $can('pdv.card_terminal_reconcile'));
                    @endphp

                    @if($showUsers || $showRoles)
                        <flux:sidebar.group heading="Equipe" class="grid">
                            @if($showUsers)
                                <flux:sidebar.item icon="users" :href="route('admin.users.index')" :current="request()->routeIs('admin.users.*')" wire:navigate>
                                    Usuários
                                </flux:sidebar.item>
                            @endif
                            @if($showRoles)
                                <flux:sidebar.item icon="user-group" :href="route('admin.roles.index')" :current="request()->routeIs('admin.roles.*')" wire:navigate>
                                    Tipos de Usuário
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    {{-- Conciliação é financeira e tem permissão própria, independente das configurações. --}}
                    @php $showFinance = $company && $company->hasFinanceModule() && $can('finance.view') && $canAdminOrManagerRoutes; @endphp
                    @if($showSettings || $showCardReconciliation || $showFinance)
                        <flux:sidebar.group heading="Financeiro" class="grid">
                            @if($showFinance)
                                <flux:sidebar.item icon="chart-pie" :href="route('admin.finance.dashboard')" :current="request()->routeIs('admin.finance.dashboard')" wire:navigate>
                                    Painel financeiro
                                </flux:sidebar.item>
                                <flux:sidebar.item icon="arrow-up-tray" :href="route('admin.finance.payables')" :current="request()->routeIs('admin.finance.payables')" wire:navigate>
                                    Contas a pagar
                                </flux:sidebar.item>
                                <flux:sidebar.item icon="arrow-down-tray" :href="route('admin.finance.receivables')" :current="request()->routeIs('admin.finance.receivables')" wire:navigate>
                                    Contas a receber
                                </flux:sidebar.item>
                                <flux:sidebar.item icon="banknotes" :href="route('admin.finance.sales-receivables')" :current="request()->routeIs('admin.finance.sales-receivables')" wire:navigate>
                                    Recebíveis
                                </flux:sidebar.item>
                                <flux:sidebar.item icon="building-library" :href="route('admin.finance.accounts')" :current="request()->routeIs('admin.finance.accounts')" wire:navigate>
                                    Contas financeiras
                                </flux:sidebar.item>
                                @if($can('finance.reconcile'))
                                    <flux:sidebar.item icon="scale" :href="route('admin.finance.reconciliation')" :current="request()->routeIs('admin.finance.reconciliation')" wire:navigate>
                                        Conciliação bancária
                                    </flux:sidebar.item>
                                    <flux:sidebar.item icon="receipt-refund" :href="route('admin.finance.marketplace-settlements')" :current="request()->routeIs('admin.finance.marketplace-settlements')" wire:navigate>
                                        Repasse marketplaces
                                    </flux:sidebar.item>
                                @endif
                                @if($can('finance.reports'))
                                    <flux:sidebar.item icon="chart-bar" :href="route('admin.finance.dre')" :current="request()->routeIs('admin.finance.dre')" wire:navigate>
                                        DRE
                                    </flux:sidebar.item>
                                    <flux:sidebar.item icon="presentation-chart-line" :href="route('admin.finance.cash-flow')" :current="request()->routeIs('admin.finance.cash-flow')" wire:navigate>
                                        Fluxo de caixa
                                    </flux:sidebar.item>
                                    @if(! auth()->user()->lockedBranchId($company))
                                        <flux:sidebar.item icon="receipt-percent" :href="route('admin.finance.taxes')" :current="request()->routeIs('admin.finance.taxes')" wire:navigate>
                                            Impostos
                                        </flux:sidebar.item>
                                    @endif
                                @endif
                                @if($can('finance.export') && ! auth()->user()->lockedBranchId($company))
                                    <flux:sidebar.item icon="briefcase" :href="route('admin.finance.accountant')" :current="request()->routeIs('admin.finance.accountant')" wire:navigate>
                                        Contador
                                    </flux:sidebar.item>
                                @endif
                                @if($can('finance.manage') && ! auth()->user()->lockedBranchId($company))
                                    <flux:sidebar.item icon="adjustments-horizontal" :href="route('admin.finance.settings')" :current="request()->routeIs('admin.finance.settings')" wire:navigate>
                                        Taxas e repasses
                                    </flux:sidebar.item>
                                @endif
                            @endif
                            @if($showSettings)
                                <flux:sidebar.item icon="credit-card" :href="route('admin.billing')" :current="request()->routeIs('admin.billing')" wire:navigate>
                                    Assinatura
                                </flux:sidebar.item>
                                <flux:sidebar.item icon="banknotes" :href="route('admin.wallet')" :current="request()->routeIs('admin.wallet')" wire:navigate>
                                    Carteira
                                </flux:sidebar.item>
                            @endif
                            @if($showCardReconciliation)
                                @php $pendingReconcileCount = \App\Support\CardTerminal\PendingReconciliationCount::for($company, $user); @endphp
                                <flux:sidebar.item icon="check-badge" :href="route('admin.pdv.card-reconcile')" :current="request()->routeIs('admin.pdv.card-reconcile')" :badge="$pendingReconcileCount > 0 ? $pendingReconcileCount : null" badge:color="amber" wire:navigate>
                                    Conciliar maquininha
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    @if($showSettings)
                        <flux:sidebar.group heading="Configurações" class="grid">
                            <flux:sidebar.item icon="cog-6-tooth" :href="route('admin.settings')" :current="request()->routeIs('admin.settings')" wire:navigate>
                                Empresa
                            </flux:sidebar.item>
                            {{-- Rota só de company_admin, como a do WhatsApp: papel customizado com company.settings levaria 403. --}}
                            @if($company?->canUseIfoodIntegration() && $user?->isCompanyAdmin($company))
                                <flux:sidebar.item icon="link" :href="route('admin.integrations.index')" :current="request()->routeIs('admin.integrations.*') || request()->routeIs('admin.settings.ifood') || request()->routeIs('admin.settings.99food') || request()->routeIs('admin.settings.keeta*') || request()->routeIs('admin.settings.api')" wire:navigate>
                                    Integrações
                                </flux:sidebar.item>
                            @endif
                            @if($company?->canUseKiosk() && $user?->isCompanyAdmin($company))
                                <flux:sidebar.item icon="computer-desktop" :href="route('admin.kiosks.index')" :current="request()->routeIs('admin.kiosks.*')" wire:navigate>
                                    Totens
                                </flux:sidebar.item>
                            @endif
                            @if (!app()->environment('production'))
                                 @if($user?->isCompanyAdmin($company))
                                <flux:sidebar.item icon="chat-bubble-left-ellipsis" :href="route('admin.settings.whatsapp')" :current="request()->routeIs('admin.settings.whatsapp')" wire:navigate>
                                    WhatsApp
                                </flux:sidebar.item>
                            @endif
                            @endif
                            {{-- A rota é só de company_admin (route middleware): quem tem company.settings por papel customizado levaria 403. --}}
                           
                        </flux:sidebar.group>
                    @endif

                    @endif
                @endif
            </flux:sidebar.nav>

            <flux:spacer />

            {{-- Suporte fica só no menu: um botão flutuante cobria linhas, campos e chaves. --}}
            @if(in_array($roleSlug, ['company_admin', 'branch_manager'], true) && config('services.support.whatsapp_number'))
                <flux:sidebar.nav>
                    <flux:sidebar.item icon="chat-bubble-left-right" href="https://wa.me/{{ config('services.support.whatsapp_number') }}" target="_blank" rel="noopener noreferrer">
                        Suporte via WhatsApp
                    </flux:sidebar.item>
                </flux:sidebar.nav>
            @endif

            {{-- Theme toggle --}}
            <div x-data class="px-3 pb-2">
                <flux:radio.group variant="segmented" x-model="$flux.appearance" class="w-full" aria-label="Aparência do painel">
                    <flux:radio value="light" icon="sun" aria-label="Tema claro" />
                    <flux:radio value="dark" icon="moon" aria-label="Tema escuro" />
                    <flux:radio value="system" icon="computer-desktop" aria-label="Tema do sistema" />
                </flux:radio.group>
            </div>

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden bg-[#7A00A3] border-b border-[#5c0079]">
            <flux:sidebar.toggle class="lg:hidden !text-white" icon="bars-2" inset="left" aria-label="Abrir menu" />

            <flux:spacer />

            @auth
                @if(!auth()->user()?->isSuperAdmin() && $showOrderNotifications)
                    <livewire:admin.notification-bell />
                @endif
            @endauth

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
            
                        <flux:menu.item :href="route('profile.edit')" icon="user-circle" wire:navigate>
                            {{ __('Minha conta') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Sair') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @auth
            {{-- Caixa e telas do PDV ficam sem sino, toasts ou alarme de pedidos. --}}
            @if($showOrderNotifications)
                <livewire:admin.notifications />
                <livewire:admin.order-acceptance-alarm />
            @endif
            <livewire:admin.profile-modal />
        @endauth

        <x-admin.confirm-modal />

        @fluxScripts
    </body>
</html>

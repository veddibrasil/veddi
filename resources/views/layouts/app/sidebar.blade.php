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
        <flux:sidebar sticky collapsible="mobile" class="veddi-sidebar w-68 border-e border-[#5c0079]" data-sidebar-context="{{ $user?->id }}:{{ $company?->id ?? 'superadmin' }}">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ $user ? route($user->homeRouteName()) : route('admin.dashboard') }}" wire:navigate />

                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            {{-- Busca, empresa, tema, sino e conta ficam na barra do topo (x-admin.topbar): a sidebar é só navegação. --}}
            <flux:sidebar.nav>

                @if(auth()->user()?->isSuperAdmin())
                    <flux:sidebar.group heading="Administração" expandable :expanded="true">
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
                            <flux:sidebar.group heading="PDV" expandable :expanded="true">
                                <flux:sidebar.item icon="table-cells" :href="route('admin.pdv.tabs')" :current="request()->routeIs('admin.pdv.tabs')" wire:navigate>
                                    Mesas / Comandas
                                </flux:sidebar.item>
                            </flux:sidebar.group>
                        @endif
                    @elseif($isDeliveryOnly)
                        <flux:sidebar.group heading="Entregas" expandable :expanded="true">
                            <flux:sidebar.item icon="truck" :href="route('admin.orders.index')" :current="request()->routeIs('admin.orders.*')" wire:navigate>
                                Minhas entregas
                            </flux:sidebar.item>
                        </flux:sidebar.group>
                    @elseif($isStationOnly)
                        <flux:sidebar.group heading="Minha fila" expandable :expanded="true">
                            <flux:sidebar.item icon="fire" :href="route('admin.orders.index')" :current="request()->routeIs('admin.orders.*')" wire:navigate>
                                Pedidos
                            </flux:sidebar.item>
                        </flux:sidebar.group>
                        @if($can('pdv.sell') && $company?->pdv_module_enabled)
                            <flux:sidebar.group heading="PDV" expandable :expanded="true">
                                <flux:sidebar.item icon="computer-desktop" :href="route('admin.pdv.checkout')" :current="request()->routeIs('admin.pdv.checkout')" wire:navigate>
                                    Venda direta
                                </flux:sidebar.item>
                            </flux:sidebar.group>
                        @endif
                        @if($canPauseProducts)
                            <flux:sidebar.group heading="Cardápio" expandable :expanded="true">
                                <flux:sidebar.item icon="pause-circle" :href="route('admin.products.pauses')" :current="request()->routeIs('admin.products.pauses')" wire:navigate>
                                    Pausar produtos
                                </flux:sidebar.item>
                            </flux:sidebar.group>
                        @endif
                        @php $stationStockRoute = \App\Support\Stock\StockNavigation::primaryRoute($user, $company); @endphp
                        @if($stationStockRoute)
                            <flux:sidebar.group heading="Estoque" expandable :expanded="true">
                                <x-admin.sidebar-module module="stock" :tabs="\App\Support\Stock\StockNavigation::tabs($user, $company)" />
                            </flux:sidebar.group>
                        @endif
                    @else

                    @php
                        // Itens vendidos é só de company_admin, sem chave de permissão: papel customizado nunca vê nem acessa.
                        $showSoldItems = $company && $user?->isCompanyAdmin($company);
                        $canDashboard = $company && $user?->canAccessDashboard($company);
                        $showMenuEngineering = $can('orders.report') && \App\Services\Sales\MenuEngineeringService::enabledFor($company) && $user && \App\Http\Middleware\CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager']);
                        $showCrm = \App\Services\Crm\CrmAccess::enabledFor($company) && $can('crm.view') && $user && \App\Http\Middleware\CheckCompanyRole::allows($user, $company, ['company_admin']);
                        $showPdv = ($can('pdv.operate') || $can('pdv.sell') || $canWaiterPdv) && $company?->pdv_module_enabled;

                        // Gerente (papel travado numa filial) vê só a própria: "Minha filial" em vez de "Filiais".
                        $isBranchManager = $company && $user?->isBranchManager($company);
                        $isBranchScoped = $company && $user?->isBranchScoped($company);
                        // As rotas de filiais/cardápio/cupons só aceitam admin, gerente e papéis customizados; caixa/cozinha/bar levariam 403.
                        $canAdminOrManagerRoutes = ! $isBranchScoped || $isBranchManager;
                        $showBranches   = $can('branches.view') && $canAdminOrManagerRoutes;
                        $showCategories = $can('categories.view') && $canAdminOrManagerRoutes;
                        $showProducts   = $can('products.view') && $canAdminOrManagerRoutes;
                        $stockTabs = \App\Support\Stock\StockNavigation::tabs($user, $company);
                        $showStock = $stockTabs !== [];
                        $showCoupons    = $can('coupons.view') && $canAdminOrManagerRoutes;
                        $showPauses     = $canPauseProducts;
                        $showCardapio   = $showCategories || $showProducts || $showCoupons || $showPauses;

                        // Rotas só de company_admin (Role::ADMIN_ONLY_PERMISSIONS): com a permissão por
                        // override individual, outro papel veria o item e levaria 403 ao clicar.
                        $isCompanyAdmin = $company && $user?->isCompanyAdmin($company);
                        $showUsers = $isCompanyAdmin && ($can('users.view') || $can('users.manage'));
                        $showRoles = $isCompanyAdmin && $can('roles.manage');
                        $showSettings = $isCompanyAdmin && $can('company.settings');
                        $showCardReconciliation = $company?->pdv_module_enabled && ($isCompanyAdmin || $can('pdv.card_terminal_reconcile'));
                        $showFiscal = $company?->canUseFiscalNotes() && ($can('fiscal.view') || $can('fiscal.issue') || $can('fiscal.settings'));
                        // Rotas só de company_admin, como a do WhatsApp: papel customizado com company.settings levaria 403.
                        $showIntegrations = $showSettings && $company?->canUseIfoodIntegration();
                        $showKiosks = $showSettings && $company?->canUseKiosk();
                        $showWhatsApp = $showSettings && ! app()->environment('production');

                        $financeTabs = \App\Support\Finance\FinanceNavigation::tabs($user, $company);
                        if ($showSettings) {
                            $financeTabs['billing'] = ['label' => 'Assinatura', 'route' => 'admin.billing', 'icon' => 'credit-card'];
                            $financeTabs['wallet'] = ['label' => 'Carteira', 'route' => 'admin.wallet', 'icon' => 'banknotes'];
                        }
                        if ($showCardReconciliation) {
                            $pendingReconcileCount = \App\Support\CardTerminal\PendingReconciliationCount::for($company, $user);
                            $financeTabs['card-reconcile'] = [
                                'label' => 'Conciliar maquininha',
                                'route' => 'admin.pdv.card-reconcile',
                                'icon' => 'check-badge',
                                'badge' => $pendingReconcileCount > 0 ? $pendingReconcileCount : null,
                            ];
                        }

                        // Grupos de gestão nascem fechados e abrem quando a tela atual é deles; o sidebar-scroll.js
                        // guarda na sessão o que a pessoa abriu ou fechou. Vendas é o dia a dia e nasce aberto.
                        $openStore = request()->routeIs('admin.branches.*', 'admin.settings', 'admin.integrations.*', 'admin.settings.ifood', 'admin.settings.99food', 'admin.settings.keeta*', 'admin.settings.api', 'admin.kiosks.*', 'admin.settings.whatsapp');
                    @endphp

                    {{-- Tela inicial fica solta no topo, sem título de grupo. --}}
                    @if($canDashboard)
                        <flux:sidebar.item icon="home" :href="route('admin.dashboard')" :current="request()->routeIs('admin.dashboard')" wire:navigate>
                            {{ __('Dashboard') }}
                        </flux:sidebar.item>
                        @if($showSetupGuide && $user?->isCompanyAdmin($company) && $can('company.settings'))
                            <flux:sidebar.item icon="flag" :href="route('admin.setup')" :current="request()->routeIs('admin.setup')">
                                {{ __('Primeiros passos') }}
                            </flux:sidebar.item>
                        @endif
                    @endif

                    {{-- Pedidos e os relatórios de venda ficam juntos (MenuTitleConsistencyTest). --}}
                    @if($can('orders.view') || $can('orders.report') || $showSoldItems || $showCrm)
                        <flux:sidebar.group heading="Vendas" expandable :expanded="true">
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
                            @if($can('orders.report'))
                                <flux:sidebar.item icon="funnel" :href="route('admin.reports.chat-funnel')" :current="request()->routeIs('admin.reports.chat-funnel')" wire:navigate>
                                    Funil do chat
                                </flux:sidebar.item>
                            @endif
                            @if($showMenuEngineering)
                                <flux:sidebar.item icon="squares-2x2" :href="route('admin.reports.menu-engineering')" :current="request()->routeIs('admin.reports.menu-engineering')" wire:navigate>
                                    Engenharia de cardápio
                                </flux:sidebar.item>
                            @endif
                            @if($showCrm)
                                <flux:sidebar.item icon="users" :href="route('admin.crm.customers')" :current="request()->routeIs('admin.crm.*')" wire:navigate>
                                    Clientes
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    @if($showPdv)
                        <flux:sidebar.group heading="PDV" expandable :expanded="! $canDashboard || request()->routeIs('admin.pdv', 'admin.pdv.checkout', 'admin.pdv.tabs', 'admin.pdv.report')">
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

                    @if($showCardapio)
                        <flux:sidebar.group heading="Cardápio" expandable :expanded="request()->routeIs('admin.categories.*', 'admin.products.*', 'admin.coupons.*')">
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
                        <flux:sidebar.group heading="Estoque" expandable :expanded="request()->routeIs('admin.stock.*')">
                            <x-admin.sidebar-module module="stock" :tabs="$stockTabs" />
                        </flux:sidebar.group>
                    @endif

                    @if($financeTabs !== [])
                        <flux:sidebar.group heading="Financeiro" expandable :expanded="request()->routeIs('admin.finance.*', 'admin.pdv.card-reconcile', 'admin.billing', 'admin.wallet')">
                            <x-admin.sidebar-module module="finance" :tabs="$financeTabs" />
                        </flux:sidebar.group>
                    @endif

                    @if($showFiscal)
                        <flux:sidebar.group heading="Fiscal" expandable :expanded="request()->routeIs('admin.fiscal.*')">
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

                    @if($showBranches || $showSettings)
                        <flux:sidebar.group heading="Loja" expandable :expanded="$openStore">
                            @if($showBranches)
                                <flux:sidebar.item icon="building-storefront" :href="route('admin.branches.index')" :current="request()->routeIs('admin.branches.index')" wire:navigate>
                                    {{ $isBranchScoped ? 'Minha filial' : 'Filiais' }}
                                </flux:sidebar.item>
                                @if($can('branches.create') && ! $isBranchScoped)
                                    <flux:sidebar.item icon="plus" :href="route('admin.branches.create')" :current="request()->routeIs('admin.branches.create')" wire:navigate>
                                        Nova filial
                                    </flux:sidebar.item>
                                @endif
                                @php
                                    $sidebarBranches = $company->branches()
                                        ->when($user->lockedBranchId($company), fn ($query, $branchId) => $query->whereKey($branchId))
                                        ->orderBy('name')->get();
                                @endphp
                                @foreach($sidebarBranches as $sidebarBranch)
                                    <x-admin.sidebar-branch :branch="$sidebarBranch" />
                                @endforeach
                            @endif
                            @if($showSettings)
                                <flux:sidebar.item icon="cog-6-tooth" :href="route('admin.settings')" :current="request()->routeIs('admin.settings')" wire:navigate>
                                    Empresa
                                </flux:sidebar.item>
                            @endif
                            @if($showIntegrations)
                                <flux:sidebar.item icon="link" :href="route('admin.integrations.index')" :current="request()->routeIs('admin.integrations.*') || request()->routeIs('admin.settings.ifood') || request()->routeIs('admin.settings.99food') || request()->routeIs('admin.settings.keeta*') || request()->routeIs('admin.settings.api')" wire:navigate>
                                    Integrações
                                </flux:sidebar.item>
                            @endif
                            @if($showKiosks)
                                <flux:sidebar.item icon="device-tablet" :href="route('admin.kiosks.index')" :current="request()->routeIs('admin.kiosks.*')" wire:navigate>
                                    Totens
                                </flux:sidebar.item>
                            @endif
                            @if($showWhatsApp)
                                <flux:sidebar.item icon="chat-bubble-left-ellipsis" :href="route('admin.settings.whatsapp')" :current="request()->routeIs('admin.settings.whatsapp')" wire:navigate>
                                    WhatsApp
                                </flux:sidebar.item>
                            @endif
                        </flux:sidebar.group>
                    @endif

                    @if($showUsers || $showRoles)
                        <flux:sidebar.group heading="Equipe" expandable :expanded="request()->routeIs('admin.users.*', 'admin.roles.*')">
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
        </flux:sidebar>

        <x-admin.topbar :company="$company" :user="$user" :show-order-notifications="$showOrderNotifications" />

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

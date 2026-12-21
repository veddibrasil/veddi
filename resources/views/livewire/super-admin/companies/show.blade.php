<div class="space-y-6">
    <x-admin.page-header
        :back-route="route('superadmin.companies.index')"
        back-label="Voltar para empresas"
        :title="$company->name"
        :description="'Resumo, uso e módulos · '.$company->slug"
    >
        <x-slot:actions>
            <x-admin.button icon="pencil-square" :href="route('superadmin.companies.edit', $company)">Editar empresa</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.flash-status />

    @if ($company->plan?->isLegacy() && ! $company->isCancelled())
        @include('livewire.super-admin.companies._plan-migration')
    @endif

    @include('livewire.super-admin.companies._commercial')

    {{-- Status geral --}}
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Status</p>
            <p class="mt-1">
                <span class="px-2 py-0.5 rounded-full text-xs font-medium
                    {{ $company->status === 'ACTIVE' ? 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-400'
                       : ($company->status === 'PENDING_PAYMENT' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-400'
                       : 'bg-red-100 text-red-700 dark:bg-red-900/50 dark:text-red-400') }}">
                    {{ $company->statusLabel() }}
                </span>
            </p>
            <p class="text-xs text-neutral-500 mt-1 dark:text-neutral-400">{{ $company->active ? 'Ativa' : 'Inativa' }}</p>
        </div>
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Plano</p>
            <p class="text-xl font-bold mt-1 text-neutral-800 dark:text-neutral-100">{{ $company->plan?->label() ?? '—' }}</p>
        </div>
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Filiais</p>
            <p class="text-2xl font-bold mt-1 text-neutral-800 dark:text-neutral-100">{{ $branchesCount }}</p>
        </div>
        <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Produtos</p>
            <p class="text-2xl font-bold mt-1 text-neutral-800 dark:text-neutral-100">{{ $productsCount }}</p>
        </div>
    </div>

    {{-- Pedidos --}}
    <div>
        <h2 class="text-lg font-semibold text-neutral-700 dark:text-neutral-200 mb-3">Pedidos</h2>
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Total de pedidos</p>
                <p class="text-2xl font-bold mt-1 text-neutral-800 dark:text-neutral-100">{{ $totalOrders }}</p>
            </div>
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Pedidos este mês</p>
                <p class="text-2xl font-bold mt-1 text-brand-600 dark:text-brand-400">{{ $ordersThisMonth }}</p>
            </div>
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Ticket médio</p>
                <p class="text-2xl font-bold mt-1 text-neutral-800 dark:text-neutral-100">R$ {{ number_format($avgTicket, 2, ',', '.') }}</p>
            </div>
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Pedidos pagos</p>
                <p class="text-2xl font-bold mt-1 text-neutral-800 dark:text-neutral-100">{{ $paidOrdersCount }}</p>
            </div>
        </div>

        <div class="bg-white border rounded-xl shadow-sm mt-4 overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
            <div class="px-4 py-3 border-b dark:border-zinc-700">
                <h3 class="font-semibold text-sm text-neutral-700 dark:text-neutral-200">Pedidos por status</h3>
            </div>
            <div class="p-4 flex flex-wrap gap-3">
                @forelse($ordersByStatus as $status => $count)
                    <span class="px-3 py-1.5 rounded-lg bg-neutral-50 border text-xs font-medium text-neutral-700 dark:bg-zinc-700/50 dark:border-zinc-700 dark:text-neutral-200">
                        {{ $status }}: <span class="font-bold">{{ $count }}</span>
                    </span>
                @empty
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum pedido registrado.</p>
                @endforelse
            </div>
        </div>
    </div>

    {{-- Faturamento --}}
    <div>
        <h2 class="text-lg font-semibold text-neutral-700 dark:text-neutral-200 mb-3">Faturamento</h2>
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Receita bruta total</p>
                <p class="text-xl font-bold mt-1 text-green-600 dark:text-green-400">R$ {{ number_format($totalRevenue, 2, ',', '.') }}</p>
            </div>
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Receita este mês</p>
                <p class="text-xl font-bold mt-1 text-green-600 dark:text-green-400">R$ {{ number_format($revenueThisMonth, 2, ',', '.') }}</p>
            </div>
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Taxa da plataforma</p>
                <p class="text-xl font-bold mt-1 text-neutral-800 dark:text-neutral-100">R$ {{ number_format($totalPlatformFee, 2, ',', '.') }}</p>
                <p class="text-[11px] text-neutral-500 mt-1 dark:text-neutral-400">Taxa do plano + margem PIX retida em pagamentos antigos. Hoje as duas são zero.</p>
                <div class="mt-2 pt-2 border-t border-neutral-100 dark:border-zinc-700 space-y-1">
                    <div class="flex items-center justify-between text-xs">
                        <span class="text-neutral-500 dark:text-neutral-400">Taxa do plano</span>
                        <span class="font-semibold text-neutral-700 dark:text-neutral-200">R$ {{ number_format($totalPlanFee, 2, ',', '.') }}</span>
                    </div>
                    <div class="flex items-center justify-between text-xs">
                        <span class="text-neutral-500 dark:text-neutral-400">Margem PIX (Vindi)</span>
                        <span class="font-semibold text-neutral-700 dark:text-neutral-200">R$ {{ number_format($totalPixPlatformFee, 2, ',', '.') }}</span>
                    </div>
                </div>
            </div>
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Valor líquido à empresa</p>
                <p class="text-xl font-bold mt-1 text-neutral-800 dark:text-neutral-100">R$ {{ number_format($totalNetValue, 2, ',', '.') }}</p>
            </div>
        </div>

        @if($monthlyHistory->isNotEmpty())
            <div class="bg-white border rounded-xl shadow-sm mt-4 overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                <div class="px-4 py-3 border-b dark:border-zinc-700">
                    <h3 class="font-semibold text-sm text-neutral-700 dark:text-neutral-200">Histórico (últimos 6 meses)</h3>
                </div>
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:text-neutral-400">
                        <tr>
                            <th class="px-4 py-2 text-left">Mês</th>
                            <th class="px-4 py-2 text-center">Pedidos</th>
                            <th class="px-4 py-2 text-right">Receita</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach($monthlyHistory as $row)
                            <tr>
                                <td data-label="Mês" class="px-4 py-2 text-neutral-700 dark:text-neutral-300">{{ \Carbon\Carbon::createFromFormat('Y-m', $row->month)->translatedFormat('M/Y') }}</td>
                                <td data-label="Pedidos" class="px-4 py-2 text-center text-neutral-700 dark:text-neutral-300">{{ $row->orders_count }}</td>
                                <td data-label="Receita" class="px-4 py-2 text-right font-medium text-neutral-800 dark:text-neutral-100">R$ {{ number_format($row->revenue, 2, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    {{-- Carteira / Assinatura --}}
    <div>
        <h2 class="text-lg font-semibold text-neutral-700 dark:text-neutral-200 mb-3">Carteira e assinatura</h2>
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-2">
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Saldo disponível</p>
                <p class="text-xl font-bold mt-1 text-emerald-600 dark:text-emerald-400">R$ {{ number_format($balance['available_balance'], 2, ',', '.') }}</p>
            </div>
            <div class="bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
                <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Assinatura</p>
                @if($subscription)
                    <p class="text-sm font-bold mt-1 text-neutral-800 dark:text-neutral-100">{{ $subscription->status }}</p>
                    <p class="text-sm mt-1 text-neutral-700 dark:text-neutral-300">R$ {{ number_format($subscription->amount, 2, ',', '.') }} · {{ $subscription->billing_cycle }}</p>
                    <p class="text-xs text-neutral-500 mt-0.5 dark:text-neutral-400">Próx. venc.: {{ $subscription->next_due_date?->format('d/m/Y') ?? '—' }}</p>
                    <p class="text-xs text-neutral-500 mt-0.5 dark:text-neutral-400">Último pagamento: {{ $subscription->last_payment_at?->format('d/m/Y H:i') ?? 'Não registrado' }}</p>
                @else
                    <p class="text-sm text-neutral-500 mt-1 dark:text-neutral-400">Sem assinatura</p>
                @endif
            </div>
        </div>
    </div>

    {{-- Usuários --}}
    <div>
        <h2 class="text-lg font-semibold text-neutral-700 dark:text-neutral-200 mb-3">Usuários ({{ $users->count() }})</h2>
        <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
            <table class="table-stack w-full text-sm">
                <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:text-neutral-400">
                    <tr>
                        <th class="px-4 py-2 text-left">Nome</th>
                        <th class="px-4 py-2 text-left">E-mail</th>
                        <th class="px-4 py-2 text-left">Papel</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @forelse($users as $user)
                        <tr>
                            <td data-label="Nome" class="px-4 py-2 font-medium text-neutral-800 dark:text-neutral-100">{{ $user->name }}</td>
                            <td data-label="E-mail" class="px-4 py-2 text-neutral-500 dark:text-neutral-400">{{ $user->email }}</td>
                            <td data-label="Papel" class="px-4 py-2 text-neutral-700 dark:text-neutral-300">{{ $user->pivot->role }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="px-4 py-6 text-center text-neutral-500 dark:text-neutral-400">Nenhum usuário vinculado.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if(isset($healthSnapshots) && $healthSnapshots->isNotEmpty())
        <div class="rounded-xl border border-neutral-200 bg-white dark:border-zinc-700 dark:bg-zinc-800">
            <div class="border-b border-neutral-200 px-5 py-3 dark:border-zinc-700">
                <h2 class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Histórico de saúde e risco de churn</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:text-neutral-400">
                        <tr>
                            <th class="px-4 py-2 text-left">Data</th>
                            <th class="px-4 py-2 text-left">Score</th>
                            <th class="px-4 py-2 text-left">Pedidos 7d</th>
                            <th class="px-4 py-2 text-left">Sinais</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach($healthSnapshots as $snap)
                            <tr>
                                <td data-label="Data" class="px-4 py-2">{{ $snap->snapshot_date?->format('d/m/Y') }}</td>
                                <td data-label="Score" class="px-4 py-2 num font-semibold">{{ $snap->score }}/100 ({{ $snap->risk_level }})</td>
                                <td data-label="Pedidos 7d" class="px-4 py-2 num">{{ $snap->orders_last_7d }}</td>
                                <td data-label="Sinais" class="px-4 py-2 text-xs text-neutral-600 dark:text-neutral-300">
                                    {{ collect($snap->signals)->pluck('message')->implode(' · ') ?: 'Sem alertas' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

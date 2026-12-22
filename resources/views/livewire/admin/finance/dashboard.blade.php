<div class="space-y-4">
    <x-admin.page-header title="Financeiro" description="Onde está o dinheiro da empresa." />

    <x-admin.finance-nav current="dashboard" />

    @if ($missingFees > 0)
        <x-admin.alert variant="warning">
            {{ $missingFees }} {{ $missingFees === 1 ? 'recebível está' : 'recebíveis estão' }} sem taxa cadastrada, então o líquido aparece sem desconto.
            @if ($canManage)
                <a href="{{ route('admin.finance.settings') }}" wire:navigate class="font-semibold hover:underline">Cadastrar taxas e repasses →</a>
            @endif
        </x-admin.alert>
    @endif

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ([
            ['A pagar vencido', $due['payable_overdue'], 'admin.finance.payables', null],
            ['A pagar em 7 dias', $due['payable_7'], 'admin.finance.payables', 7],
            ['A pagar em 30 dias', $due['payable_30'], 'admin.finance.payables', 30],
            ['A receber vencido', $due['receivable_overdue'], 'admin.finance.receivables', null],
            ['A receber em 7 dias', $due['receivable_7'], 'admin.finance.receivables', 7],
            ['A receber em 30 dias', $due['receivable_30'], 'admin.finance.receivables', 30],
        ] as [$label, $cents, $route, $days])
            <x-admin.stat-card
                :href="route($route, $days === null
                    ? ['status' => 'overdue']
                    : ['de' => today()->toDateString(), 'ate' => today()->addDays($days)->toDateString()])"
                wire:key="due-{{ $loop->index }}"
                :label="$label"
                :value="\App\Support\Money::format($cents)"
                :hint="$route === 'admin.finance.receivables' ? 'Líquido previsto' : null"
                :value-class="$days === null && $cents > 0 ? 'text-red-600 dark:text-red-400' : 'text-neutral-800 dark:text-neutral-100'"
            />
        @endforeach
    </div>

    @if ($canReports)
        <div class="flex flex-wrap gap-2">
            <flux:button size="sm" :href="route('admin.finance.dre')" wire:navigate icon="chart-bar">Ver DRE</flux:button>
            <flux:button size="sm" :href="route('admin.finance.cash-flow')" wire:navigate icon="presentation-chart-line">Ver fluxo de caixa</flux:button>
        </div>
    @endif

    <h2 class="text-sm font-semibold uppercase tracking-wide text-neutral-700 dark:text-neutral-300">Contas</h2>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($accounts as $account)
            <x-admin.stat-card wire:key="account-{{ $loop->index }}" :label="$account['type']" :value="$account['balance']" :hint="$account['name']" />
        @empty
            <x-admin.empty-state class="sm:col-span-2 lg:col-span-3" icon="building-library" title="Nenhuma conta cadastrada">
                As contas mostram onde o dinheiro está. Elas nascem sozinhas quando o módulo é ativado.
            </x-admin.empty-state>
        @endforelse
    </div>
</div>

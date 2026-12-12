<div class="space-y-4">
    <x-admin.page-header title="Financeiro" description="Onde está o dinheiro da empresa." />

    @if ($missingFees > 0)
        <div role="status" class="bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm dark:bg-amber-900/30 dark:border-amber-700 dark:text-amber-300">
            {{ $missingFees }} {{ $missingFees === 1 ? 'recebível está' : 'recebíveis estão' }} sem taxa cadastrada, então o líquido aparece sem desconto.
            @if ($canManage)
                <a href="{{ route('admin.finance.settings') }}" wire:navigate class="font-medium underline">Cadastrar taxas e repasses</a>
            @endif
        </div>
    @endif

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ([
            ['A pagar vencido', $due['payable_overdue'], 'admin.finance.payables', true],
            ['A pagar em 7 dias', $due['payable_7'], 'admin.finance.payables', false],
            ['A pagar em 30 dias', $due['payable_30'], 'admin.finance.payables', false],
            ['A receber vencido', $due['receivable_overdue'], 'admin.finance.receivables', true],
            ['A receber em 7 dias', $due['receivable_7'], 'admin.finance.receivables', false],
            ['A receber em 30 dias', $due['receivable_30'], 'admin.finance.receivables', false],
        ] as [$label, $cents, $route, $alert])
            <a href="{{ route($route) }}" wire:navigate wire:key="due-{{ $loop->index }}" class="rounded-lg border border-zinc-200 p-4 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">
                <div class="text-sm text-zinc-500">{{ $label }}</div>
                <div class="mt-1 text-xl font-semibold {{ $alert && $cents > 0 ? 'text-red-600 dark:text-red-400' : '' }}">{{ \App\Support\Money::format($cents) }}</div>
            </a>
        @endforeach
    </div>

    @if ($canReports)
        <div class="flex flex-wrap gap-2">
            <flux:button size="sm" :href="route('admin.finance.dre')" wire:navigate icon="chart-bar">Ver DRE</flux:button>
            <flux:button size="sm" :href="route('admin.finance.cash-flow')" wire:navigate icon="presentation-chart-line">Ver fluxo de caixa</flux:button>
        </div>
    @endif

    <h2 class="text-sm font-medium text-zinc-500">Contas</h2>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($accounts as $account)
            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" wire:key="account-{{ $loop->index }}">
                <div class="text-sm text-zinc-500">{{ $account['type'] }}</div>
                <div class="font-medium">{{ $account['name'] }}</div>
                <div class="mt-2 text-xl font-semibold">{{ $account['balance'] }}</div>
            </div>
        @empty
            <p class="text-sm text-zinc-500">Nenhuma conta cadastrada.</p>
        @endforelse
    </div>
</div>

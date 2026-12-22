<div class="space-y-4">
    <x-admin.page-header
        title="Resultado por canal"
        description="Compare faturamento, taxas (maquininha, Pix e marketplaces), CMV e margem de contribuição entre canais."
    >
        <x-slot:actions>
            @unless ($periodError)
                <x-admin.button variant="outline" icon="arrow-down-tray" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">Exportar CSV</x-admin.button>
            @endunless
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.finance-nav current="channel-results" :report-params="$this->reportParams()" />
    <p class="text-sm text-zinc-600 dark:text-zinc-300">{{ $basis === 'cash' ? 'Caixa considera a data do recebimento.' : 'Competência considera a data de criação do pedido.' }}</p>

    {{-- Filtros --}}
    <x-admin.filter-card :count="count($report['rows'] ?? [])" cols="sm:grid-cols-2 lg:grid-cols-4">
        <flux:select wire:model.live="basis" label="Regime">
            <flux:select.option value="accrual">Competência (data da venda)</flux:select.option>
            <flux:select.option value="cash">Caixa (data da baixa)</flux:select.option>
        </flux:select>
        <flux:input type="date" wire:model.live="from" label="De" />
        <flux:input type="date" wire:model.live="to" label="Até" />
        @if(! $locked && $branches->count() > 1)
            <flux:select wire:model.live="branchFilter" label="Filial">
                <flux:select.option value="">Todas as filiais</flux:select.option>
                @foreach($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
        <div class="flex flex-wrap items-end gap-2 sm:col-span-2 lg:col-span-4">
            <flux:button size="sm" wire:click="preset('last_7d')">7 dias</flux:button>
            <flux:button size="sm" wire:click="preset('month')">Este mês</flux:button>
            <flux:button size="sm" wire:click="preset('last_month')">Mês passado</flux:button>
        </div>
    </x-admin.filter-card>

    @if ($periodError)
        <p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $periodError }}</p>
    @else
    @if(! $report['cmv_enabled'])
        <x-admin.alert variant="warning" heading="CMV não incluído neste cálculo">
            Ative o módulo <strong>Estoque Geral</strong> com fichas técnicas para incluir o custo real dos insumos por canal. Enquanto isso, a margem reflete o faturamento líquido de taxas.
        </x-admin.alert>
    @elseif($report['cmv_incomplete'])
        <x-admin.alert variant="warning" heading="CMV parcial no período">
            Alguns insumos baixados no período ainda não tinham custo unitário registrado. Confira as entradas de estoque para fechar a margem exata.
        </x-admin.alert>
    @endif

    {{-- Totais --}}
    @php
        $tot = $report['totals'];
        $peak = max(1, collect($report['rows'])->max('gross_cents'));
        $prior = collect($previous['rows'])->keyBy('channel');
        $difference = $tot['gross_cents'] - $dreGross;
        $prevFromBr = \Illuminate\Support\Carbon::parse($previous['from'])->format('d/m/Y');
        $prevToBr = \Illuminate\Support\Carbon::parse($previous['to'])->format('d/m/Y');
    @endphp
    <section class="space-y-4 rounded-xl border bg-white p-4 text-sm shadow-sm num dark:border-zinc-700 dark:bg-zinc-800">
        <div>
            <h2 class="text-base font-semibold text-neutral-900 dark:text-neutral-100">Faturamento e margem de contribuição</h2>
            <p class="mt-1 text-neutral-600 dark:text-neutral-300">Receita bruta da DRE: <strong>{{ \App\Support\Money::format($dreGross) }}</strong> · Período anterior ({{ $prevFromBr }} a {{ $prevToBr }}): <strong>{{ \App\Support\Money::format($previous['totals']['gross_cents']) }}</strong></p>
            @if($difference)
                <p role="status" class="mt-1 text-amber-700 dark:text-amber-400">Diferença entre canais e DRE: {{ \App\Support\Money::format($difference) }}. Confira lançamentos manuais, estornos e datas de reconhecimento.</p>
            @else
                <p class="mt-1 text-neutral-600 dark:text-neutral-400">Receita dos canais conciliada com a DRE.</p>
            @endif
        </div>
        @if($report['rows'] !== [])
            <div class="grid gap-4 lg:grid-cols-2">
                @foreach($report['rows'] as $row)
                    <div class="space-y-2" wire:key="ch-bars-{{ $row['channel'] }}">
                        <p class="font-semibold text-neutral-900 dark:text-neutral-100">{{ $row['label'] }}</p>
                        <div>
                            <div class="flex flex-wrap justify-between gap-x-3 text-xs text-neutral-600 dark:text-neutral-300">
                                <span>Vendas {{ \App\Support\Money::format($row['gross_cents']) }}</span>
                                <span class="text-neutral-600 dark:text-neutral-400">Antes {{ \App\Support\Money::format($prior->get($row['channel'])['gross_cents'] ?? 0) }}</span>
                            </div>
                            <div class="mt-1 h-2 overflow-hidden rounded-full bg-neutral-100 dark:bg-zinc-700"><div class="h-full rounded-full bg-brand-600 dark:bg-brand-400" style="width:{{ max(0,100*$row['gross_cents']/$peak) }}%"></div></div>
                        </div>
                        <div>
                            <div class="flex flex-wrap justify-between gap-x-3 text-xs text-neutral-600 dark:text-neutral-300">
                                <span>Margem {{ \App\Support\Money::format($row['contribution_margin_cents']) }}</span>
                                <span class="text-neutral-600 dark:text-neutral-400">Antes {{ \App\Support\Money::format($prior->get($row['channel'])['contribution_margin_cents'] ?? 0) }}</span>
                            </div>
                            <div class="mt-1 h-2 overflow-hidden rounded-full bg-neutral-100 dark:bg-zinc-700"><div class="h-full rounded-full {{ $row['contribution_margin_cents'] < 0 ? 'bg-red-600 dark:bg-red-400' : 'bg-emerald-600 dark:bg-emerald-400' }}" style="width:{{ min(100,100*abs($row['contribution_margin_cents'])/$peak) }}%"></div></div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-admin.stat-card label="Faturamento bruto" :value="'R$ '.number_format($tot['gross_cents'] / 100, 2, ',', '.')" :hint="$tot['orders_count'].' pedido(s) · ticket R$ '.number_format($tot['average_ticket_cents'] / 100, 2, ',', '.')" />
        <x-admin.stat-card label="Taxas totais" :value="'R$ '.number_format($tot['fees_cents'] / 100, 2, ',', '.')" :hint="number_format($tot['fee_pct'], 1, ',', '.').'% do faturamento'" value-class="text-amber-700 dark:text-amber-400" />
        <x-admin.stat-card label="CMV" :value="$report['cmv_enabled'] ? 'R$ '.number_format($tot['cmv_cents'] / 100, 2, ',', '.') : '—'" :hint="$report['cmv_enabled'] ? number_format($tot['cmv_pct'], 1, ',', '.').'% do faturamento' : 'Estoque Geral inativo'" />
        <x-admin.stat-card label="Margem de contribuição" :value="'R$ '.number_format($tot['contribution_margin_cents'] / 100, 2, ',', '.')" :hint="number_format($tot['margin_pct'], 1, ',', '.').'% de margem'" value-class="text-emerald-700 dark:text-emerald-400" />
    </div>

    {{-- Tabela comparativa --}}
    <div class="overflow-x-auto rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
        @if($report['rows'] === [])
            <x-admin.empty-state icon="chart-bar" title="Sem vendas confirmadas no período">
                Ajuste as datas ou a filial para comparar o resultado entre canais.
            </x-admin.empty-state>
        @else
            <table aria-label="Resultado por canal" class="table-stack min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                <thead>
                    <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                        <th scope="col" class="px-4 py-3">Canal</th>
                        <th scope="col" class="px-4 py-3 text-right">Pedidos</th>
                        <th scope="col" class="px-4 py-3 text-right">Faturamento</th>
                        <th scope="col" class="px-4 py-3 text-right">Taxas</th>
                        @if($report['cmv_enabled'])
                            <th scope="col" class="px-4 py-3 text-right">CMV</th>
                        @endif
                        <th scope="col" class="px-4 py-3 text-right">Margem</th>
                        <th scope="col" class="px-4 py-3 text-right">Sobra / R$ 100</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                    @foreach($report['rows'] as $row)
                        <tr wire:key="ch-row-{{ $row['channel'] }}">
                            <td data-label="Canal" class="px-4 py-3">
                                <p class="font-semibold text-neutral-900 dark:text-neutral-100">{{ $row['label'] }}</p>
                                <div class="mt-1 h-1.5 w-32 overflow-hidden rounded-full bg-neutral-100 dark:bg-zinc-700">
                                    <div class="h-full rounded-full bg-brand-500 dark:bg-brand-400" style="width: {{ min(100, $row['revenue_share_pct']) }}%"></div>
                                </div>
                                <p class="mt-0.5 text-xs text-neutral-600 dark:text-neutral-400 num">{{ number_format($row['revenue_share_pct'], 1, ',', '.') }}% das vendas</p>
                            </td>
                            <td data-label="Pedidos" class="px-4 py-3 text-right num">
                                <p class="font-medium">{{ $row['orders_count'] }}</p>
                                <p class="text-xs text-neutral-600 dark:text-neutral-400">Ticket R$ {{ number_format($row['average_ticket_cents'] / 100, 2, ',', '.') }}</p>
                            </td>
                            <td data-label="Faturamento" class="px-4 py-3 text-right font-medium num">
                                R$ {{ number_format($row['gross_cents'] / 100, 2, ',', '.') }}
                            </td>
                            <td data-label="Taxas" class="px-4 py-3 text-right num text-amber-700 dark:text-amber-400">
                                <p>R$ {{ number_format($row['fees_cents'] / 100, 2, ',', '.') }}</p>
                                <p class="text-xs">{{ number_format($row['fee_pct'], 1, ',', '.') }}%</p>
                            </td>
                            @if($report['cmv_enabled'])
                                <td data-label="CMV" class="px-4 py-3 text-right num">
                                    <p>R$ {{ number_format($row['cmv_cents'] / 100, 2, ',', '.') }}</p>
                                    <p class="text-xs text-neutral-600 dark:text-neutral-400">{{ number_format($row['cmv_pct'], 1, ',', '.') }}%</p>
                                </td>
                            @endif
                            <td data-label="Margem" class="px-4 py-3 text-right num font-semibold {{ $row['contribution_margin_cents'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-600 dark:text-red-400' }}">
                                <p>R$ {{ number_format($row['contribution_margin_cents'] / 100, 2, ',', '.') }}</p>
                                <p class="text-xs">{{ number_format($row['margin_pct'], 1, ',', '.') }}%</p>
                            </td>
                            <td data-label="Sobra / R$ 100" class="px-4 py-3 text-right num font-bold text-neutral-900 dark:text-neutral-100">
                                R$ {{ number_format($row['net_per_100_cents'] / 100, 2, ',', '.') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    @endif
</div>

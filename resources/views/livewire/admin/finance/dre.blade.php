@php
    use App\Support\Money;
    $fmt = fn (int $c) => Money::format($c);
    $neg = fn (int $c) => $c < 0 ? 'text-red-600 dark:text-red-400' : '';
    $sub = [
        'net_revenue' => 'Receita líquida', 'gross_profit' => 'Lucro bruto', 'contribution_margin' => 'Margem de contribuição',
        'ebitda' => 'Resultado operacional', 'result_before_tax' => 'Resultado antes dos impostos', 'net_result' => 'Resultado líquido',
    ];
    // Depois de qual seção cada subtotal aparece.
    $after = ['deductions' => 'net_revenue', 'cogs' => 'gross_profit', 'variable_expenses' => 'contribution_margin', 'marketing' => 'ebitda', 'financial' => 'result_before_tax', 'income_tax' => 'net_result'];
    $ind = $dre['indicators'] ?? [];
    $pct = fn ($v) => $v === null ? '-' : number_format($v, 1, ',', '.').'%';
    // Variação sobre o período comparado; sem base (zero) não há percentual.
    $variation = function (int $cur, ?int $before) {
        return $before === null || $before === 0 ? '-' : number_format(($cur - $before) / abs($before) * 100, 1, ',', '.').'%';
    };
@endphp
<div class="space-y-4">
    <x-admin.page-header title="DRE" description="Resultado do período: receita, custos, despesas e o que sobra.">
        <x-slot:actions>
            @unless ($periodError)
            <x-admin.button icon="document-text" wire:click="exportPdf">PDF</x-admin.button>
            <x-admin.button icon="arrow-down-tray" wire:click="exportCsv">Exportar CSV</x-admin.button>
            @endunless
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.finance-nav current="dre" :report-params="$this->reportParams()" />
    <p class="text-sm text-zinc-600 dark:text-zinc-300">{{ $basis === 'cash' ? 'Caixa considera a data da baixa.' : 'Competência considera a data de competência do lançamento.' }}</p>

    <x-admin.filter-card cols="sm:grid-cols-2 lg:grid-cols-5">
        <flux:input wire:model.live="from" type="date" label="De" />
        <flux:input wire:model.live="to" type="date" label="Até" />
        <flux:select wire:model.live="basis" label="Base">
            <flux:select.option value="accrual">Competência (data da venda)</flux:select.option>
            <flux:select.option value="cash">Caixa (data da baixa)</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="compare" label="Comparar com">
            <flux:select.option value="">Sem comparação</flux:select.option>
            <flux:select.option value="previous">Período anterior</flux:select.option>
            <flux:select.option value="year">Mesmo período do ano passado</flux:select.option>
        </flux:select>
        @if (! $locked && $branches->count() > 1)
            <flux:select wire:model.live="branchFilter" label="Filial">
                <flux:select.option value="">Todas (consolidado)</flux:select.option>
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
        <div class="flex flex-wrap items-end gap-2 sm:col-span-2 lg:col-span-5">
            <flux:button size="sm" wire:click="preset('month')">Este mês</flux:button>
            <flux:button size="sm" wire:click="preset('last_month')">Mês passado</flux:button>
            <flux:button size="sm" wire:click="preset('year')">Ano</flux:button>
        </div>
    </x-admin.filter-card>

    @if ($periodError)
        <p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $periodError }}</p>
    @else

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-admin.stat-card label="CMV" :value="$pct($ind['cmv_pct'])" hint="da receita líquida" />
        <x-admin.stat-card label="CMV + pessoal" :value="$pct($ind['prime_cost_pct'])" hint="custo primário" />
        <x-admin.stat-card label="Ticket médio" :value="$ind['average_ticket'] === null ? '-' : $fmt($ind['average_ticket'])" :hint="$ind['orders'].' pedidos'" />
        <x-admin.stat-card label="Ponto de equilíbrio" :value="$ind['break_even'] === null ? '-' : $fmt($ind['break_even'])" hint="receita líquida no período" />
    </div>

    @include('livewire.admin.finance._dre-chart')

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        <table aria-label="Demonstrativo de resultado" class="min-w-full text-sm">
            @if ($previous !== null)
                <thead>
                    <tr class="text-xs uppercase tracking-wide text-neutral-500">
                        <th scope="col" class="px-4 py-2 text-left font-medium">Período</th>
                        <th scope="col" class="px-4 py-2 text-right font-medium">{{ \Illuminate\Support\Carbon::parse($dre['from'])->format('d/m/Y') }} a {{ \Illuminate\Support\Carbon::parse($dre['to'])->format('d/m/Y') }}</th>
                        <th scope="col" class="px-4 py-2 text-right font-medium">{{ $compareRange }}</th>
                        <th scope="col" class="px-4 py-2 text-right font-medium">Variação</th>
                    </tr>
                </thead>
            @else
                <thead class="sr-only"><tr><th scope="col">Categoria</th><th scope="col">Valor</th></tr></thead>
            @endif
            <tbody>
                @foreach ($dre['sections'] as $section)
                    @php $secBefore = $previous['sec:'.$section['key']] ?? null; @endphp
                    <tr class="bg-neutral-50 dark:bg-zinc-700/50 font-medium" wire:key="sec-{{ $section['key'] }}">
                        <td class="px-4 py-2.5">{{ $section['label'] }}</td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">{{ $fmt($section['total']) }}</td>
                        @if ($previous !== null)
                            <td class="px-4 py-2.5 text-right whitespace-nowrap text-neutral-500">{{ $fmt($secBefore ?? 0) }}</td>
                            <td class="px-4 py-2.5 text-right whitespace-nowrap">{{ $variation($section['total'], $secBefore) }}</td>
                        @endif
                    </tr>
                    @foreach ($section['lines'] as $line)
                        @php $lineBefore = $previous['line:'.$section['key'].':'.($line['category_id'] ?? $line['label'])] ?? null; @endphp
                        <tr class="border-t border-neutral-100 dark:border-zinc-700" wire:key="line-{{ $section['key'] }}-{{ $loop->index }}">
                            <td class="pl-8 pr-4 py-2 text-neutral-700 dark:text-neutral-300">{{ $line['label'] }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap text-neutral-700 dark:text-neutral-300">{{ $fmt($line['cents']) }}</td>
                            @if ($previous !== null)
                                <td class="px-4 py-2 text-right whitespace-nowrap text-neutral-500">{{ $fmt($lineBefore ?? 0) }}</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap text-neutral-700 dark:text-neutral-300">{{ $variation($line['cents'], $lineBefore) }}</td>
                            @endif
                        </tr>
                    @endforeach
                    @if (isset($after[$section['key']]))
                        @php $key = $after[$section['key']]; $subBefore = $previous['sub:'.$key] ?? null; @endphp
                        <tr class="border-y-2 border-neutral-200 dark:border-zinc-600 font-semibold" wire:key="sub-{{ $key }}">
                            <td class="px-4 py-3">= {{ $sub[$key] }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap {{ $neg($dre['subtotals'][$key]) }}">{{ $fmt($dre['subtotals'][$key]) }}</td>
                            @if ($previous !== null)
                                <td class="px-4 py-3 text-right whitespace-nowrap text-neutral-500">{{ $fmt($subBefore ?? 0) }}</td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">{{ $variation($dre['subtotals'][$key], $subBefore) }}</td>
                            @endif
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($dre['uncategorized']['in'] || $dre['uncategorized']['out'])
        <x-admin.alert variant="warning">Lançamentos sem categoria ficam fora do DRE: entradas {{ $fmt($dre['uncategorized']['in']) }}, saídas {{ $fmt($dre['uncategorized']['out']) }}. Categorize em Contas a pagar e Contas a receber.</x-admin.alert>
    @endif

    <ul class="text-xs text-neutral-500 space-y-1 list-disc pl-5">
        @foreach ($dre['notes'] as $note)
            <li>{{ $note }}</li>
        @endforeach
        <li>Investimentos, empréstimos, retiradas de sócios e compras para estoque não entram no resultado.</li>
    </ul>
    @endif
</div>

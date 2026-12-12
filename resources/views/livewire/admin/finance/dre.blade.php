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
    $ind = $dre['indicators'];
    $pct = fn ($v) => $v === null ? '-' : number_format($v, 1, ',', '.').'%';
    // Variação sobre o período comparado; sem base (zero) não há percentual.
    $variation = function (int $cur, ?int $before) {
        return $before === null || $before === 0 ? '-' : number_format(($cur - $before) / abs($before) * 100, 1, ',', '.').'%';
    };
@endphp
<div class="space-y-4">
    <x-admin.page-header title="DRE" description="Resultado do período: receita, custos, despesas e o que sobra.">
        <x-slot:actions>
            <x-admin.button icon="document-text" wire:click="exportPdf">PDF</x-admin.button>
            <x-admin.button icon="arrow-down-tray" wire:click="exportCsv">Exportar CSV</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <section class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700" aria-label="Filtros">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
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
            <div class="flex items-end gap-2">
                <flux:button size="sm" wire:click="preset('month')">Este mês</flux:button>
                <flux:button size="sm" wire:click="preset('last_month')">Mês passado</flux:button>
                <flux:button size="sm" wire:click="preset('year')">Ano</flux:button>
            </div>
        </div>
    </section>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="text-sm text-zinc-500">CMV</div>
            <div class="mt-1 text-xl font-semibold">{{ $pct($ind['cmv_pct']) }}</div>
            <div class="text-xs text-zinc-500">da receita líquida</div>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="text-sm text-zinc-500">CMV + pessoal</div>
            <div class="mt-1 text-xl font-semibold">{{ $pct($ind['prime_cost_pct']) }}</div>
            <div class="text-xs text-zinc-500">custo primário</div>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="text-sm text-zinc-500">Ticket médio</div>
            <div class="mt-1 text-xl font-semibold">{{ $ind['average_ticket'] === null ? '-' : $fmt($ind['average_ticket']) }}</div>
            <div class="text-xs text-zinc-500">{{ $ind['orders'] }} pedidos</div>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="text-sm text-zinc-500">Ponto de equilíbrio</div>
            <div class="mt-1 text-xl font-semibold">{{ $ind['break_even'] === null ? '-' : $fmt($ind['break_even']) }}</div>
            <div class="text-xs text-zinc-500">receita líquida no período</div>
        </div>
    </div>

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        <table class="min-w-full text-sm">
            @if ($previous !== null)
                <thead>
                    <tr class="text-xs uppercase tracking-wide text-neutral-500">
                        <th class="px-4 py-2 text-left font-medium">Período</th>
                        <th class="px-4 py-2 text-right font-medium">{{ \Illuminate\Support\Carbon::parse($dre['from'])->format('d/m/Y') }} a {{ \Illuminate\Support\Carbon::parse($dre['to'])->format('d/m/Y') }}</th>
                        <th class="px-4 py-2 text-right font-medium">{{ $compareRange }}</th>
                        <th class="px-4 py-2 text-right font-medium">Variação</th>
                    </tr>
                </thead>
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
                        @php $lineBefore = $previous['line:'.$section['key'].':'.$line['label']] ?? null; @endphp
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
        <flux:callout variant="warning" icon="exclamation-triangle">
            <flux:callout.text>
                Lançamentos sem categoria ficam fora do DRE: entradas {{ $fmt($dre['uncategorized']['in']) }}, saídas {{ $fmt($dre['uncategorized']['out']) }}. Categorize em Contas a pagar e Contas a receber.
            </flux:callout.text>
        </flux:callout>
    @endif

    <ul class="text-xs text-neutral-500 space-y-1 list-disc pl-5">
        @foreach ($dre['notes'] as $note)
            <li>{{ $note }}</li>
        @endforeach
        <li>Investimentos, empréstimos, retiradas de sócios e compras para estoque não entram no resultado.</li>
    </ul>
</div>

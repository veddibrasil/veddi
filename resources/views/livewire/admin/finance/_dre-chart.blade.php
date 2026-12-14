@php
    // Barras horizontais do resultado em cada degrau do DRE, na escala da receita bruta do período.
    $gross = collect($dre['sections'])->firstWhere('key', 'gross_revenue')['total'] ?? 0;
    $steps = [
        'Receita bruta' => $gross,
        'Receita líquida' => $dre['subtotals']['net_revenue'],
        'Lucro bruto' => $dre['subtotals']['gross_profit'],
        'Margem de contribuição' => $dre['subtotals']['contribution_margin'],
        'Resultado operacional' => $dre['subtotals']['ebitda'],
        'Resultado líquido' => $dre['subtotals']['net_result'],
    ];
    $scale = max(1, $gross, ...array_map('abs', array_values($steps)));
@endphp
@if ($gross > 0 || $dre['subtotals']['net_result'] !== 0)
    <section class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700" data-testid="dre-chart">
        <h2 class="text-sm font-semibold text-neutral-800 dark:text-neutral-100 mb-3">Do faturamento ao resultado</h2>
        <ul class="space-y-2">
            @foreach ($steps as $label => $cents)
                @php $width = $cents === 0 ? 0 : max(1, round(abs($cents) / $scale * 100)); @endphp
                <li class="grid grid-cols-[9rem_1fr_7rem] items-center gap-2 text-xs sm:text-sm">
                    <span class="text-neutral-600 dark:text-neutral-300 truncate">{{ $label }}</span>
                    <span class="h-3 rounded bg-neutral-100 dark:bg-zinc-700 overflow-hidden" role="img" aria-label="{{ $label }}: {{ $fmt($cents) }}">
                        <span class="block h-full rounded {{ $cents < 0 ? 'bg-rose-500' : ($label === 'Resultado líquido' ? 'bg-emerald-500' : 'bg-violet-500') }}" style="width: {{ $width }}%"></span>
                    </span>
                    <span class="text-right whitespace-nowrap {{ $neg($cents) }}">{{ $fmt($cents) }}</span>
                </li>
            @endforeach
        </ul>
    </section>
@endif

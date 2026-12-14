@php
    // Gráfico em SVG puro (sem JS): barras de entrada/saída por período e linha do saldo. Complementa a tabela.
    $rows = array_values($flow['rows']);
    $n = count($rows);
    $W = 720; $H = 220; $padL = 8; $padR = 8; $padT = 12; $padB = 22;
    $plotW = $W - $padL - $padR; $plotH = $H - $padT - $padB;
    $maxFlow = max(1, ...array_map(fn ($r) => max($r['realized_in'] + $r['projected_in'], $r['realized_out'] + $r['projected_out']), $rows ?: [['realized_in' => 0, 'projected_in' => 0, 'realized_out' => 0, 'projected_out' => 0]]));
    $balances = array_column($rows, 'balance');
    $minBal = min(0, ...($balances ?: [0]));
    $maxBal = max(1, ...($balances ?: [1]));
    $span = max(1, $maxBal - $minBal);
    $slot = $n > 0 ? $plotW / $n : $plotW;
    $barW = max(2, min(18, $slot * 0.35));
    $yBal = fn (int $v) => $padT + $plotH - (($v - $minBal) / $span) * $plotH;
    $yBar = fn (int $v) => $plotH * ($v / $maxFlow);
    $baseline = $padT + $plotH;
    $points = [];
    foreach ($rows as $i => $r) { $points[] = round($padL + $slot * ($i + 0.5), 1).','.round($yBal($r['balance']), 1); }
    $zeroY = round($yBal(0), 1);
    $summary = $n.' períodos; saldo final previsto '.\App\Support\Money::format($flow['closing']).'; menor saldo '.\App\Support\Money::format($flow['min_balance']);
@endphp
@if ($n > 1)
    <section class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
            <h2 class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Entradas, saídas e saldo</h2>
            <div class="flex flex-wrap gap-3 text-[11px] text-neutral-500 dark:text-neutral-400">
                <span><span class="inline-block w-2.5 h-2.5 rounded-sm bg-emerald-500 align-middle"></span> Entrou</span>
                <span><span class="inline-block w-2.5 h-2.5 rounded-sm bg-rose-500 align-middle"></span> Saiu</span>
                <span><span class="inline-block w-2.5 h-2.5 rounded-sm bg-emerald-500/40 align-middle"></span> <span class="inline-block w-2.5 h-2.5 rounded-sm bg-rose-500/40 align-middle"></span> Previsto</span>
                <span><span class="inline-block w-4 h-0.5 bg-violet-600 align-middle"></span> Saldo</span>
            </div>
        </div>
        <svg viewBox="0 0 {{ $W }} {{ $H }}" class="w-full h-auto" role="img" aria-label="{{ $summary }}" data-testid="cash-flow-chart">
            <line x1="{{ $padL }}" x2="{{ $W - $padR }}" y1="{{ $zeroY }}" y2="{{ $zeroY }}" class="stroke-neutral-300 dark:stroke-zinc-600" stroke-dasharray="3 3" />
            @foreach ($rows as $i => $r)
                @php
                    $cx = $padL + $slot * ($i + 0.5);
                    $inReal = $yBar($r['realized_in']); $inProj = $yBar($r['projected_in']);
                    $outReal = $yBar($r['realized_out']); $outProj = $yBar($r['projected_out']);
                @endphp
                <g>
                    <title>{{ $r['label'] }}: entrou {{ \App\Support\Money::format($r['realized_in']) }}, saiu {{ \App\Support\Money::format($r['realized_out']) }}, a entrar {{ \App\Support\Money::format($r['projected_in']) }}, a sair {{ \App\Support\Money::format($r['projected_out']) }}, saldo {{ \App\Support\Money::format($r['balance']) }}</title>
                    <rect x="{{ round($cx - $barW - 0.5, 1) }}" y="{{ round($baseline - $inReal, 1) }}" width="{{ round($barW, 1) }}" height="{{ round($inReal, 1) }}" class="fill-emerald-500" />
                    <rect x="{{ round($cx - $barW - 0.5, 1) }}" y="{{ round($baseline - $inReal - $inProj, 1) }}" width="{{ round($barW, 1) }}" height="{{ round($inProj, 1) }}" class="fill-emerald-500/40" />
                    <rect x="{{ round($cx + 0.5, 1) }}" y="{{ round($baseline - $outReal, 1) }}" width="{{ round($barW, 1) }}" height="{{ round($outReal, 1) }}" class="fill-rose-500" />
                    <rect x="{{ round($cx + 0.5, 1) }}" y="{{ round($baseline - $outReal - $outProj, 1) }}" width="{{ round($barW, 1) }}" height="{{ round($outProj, 1) }}" class="fill-rose-500/40" />
                </g>
            @endforeach
            <polyline points="{{ implode(' ', $points) }}" fill="none" class="stroke-violet-600" stroke-width="2" stroke-linejoin="round" />
            @foreach ($rows as $i => $r)
                @if ($r['negative'])
                    <circle cx="{{ round($padL + $slot * ($i + 0.5), 1) }}" cy="{{ round($yBal($r['balance']), 1) }}" r="3" class="fill-red-600" />
                @endif
            @endforeach
            <text x="{{ $padL }}" y="{{ $H - 6 }}" class="fill-neutral-500 text-[10px]">{{ $rows[0]['label'] }}</text>
            <text x="{{ $W - $padR }}" y="{{ $H - 6 }}" text-anchor="end" class="fill-neutral-500 text-[10px]">{{ $rows[$n - 1]['label'] }}</text>
        </svg>
        <p class="text-[11px] text-neutral-500 dark:text-neutral-400 mt-1">Pontos vermelhos: saldo previsto negativo. Passe o mouse sobre uma barra para ver os valores.</p>
    </section>
@endif

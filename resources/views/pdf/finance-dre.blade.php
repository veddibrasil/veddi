<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>DRE {{ $periodLabel ?? $month->format('m/Y') }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        td, th { padding: 3px 4px; }
        th { text-align: left; background: #eee; }
        .num { text-align: right; white-space: nowrap; }
        .sub td { font-weight: bold; border-top: 1px solid #999; }
        .note { margin-top: 10px; font-size: 9px; color: #555; }
    </style>
</head>
<body>
    @php $fmt = fn (int $c) => ($c < 0 ? '-' : '').'R$ '.number_format(abs($c) / 100, 2, ',', '.'); @endphp
    <h1>DRE {{ ($basisLabel ?? 'por competência') }} — {{ $periodLabel ?? $month->format('m/Y') }}</h1>
    <div class="muted">{{ $company->name }} · {{ $scopeLabel ?? 'consolidado' }} · gerado em {{ now()->format('d/m/Y H:i') }}</div>

    <table>
        @foreach($dre['sections'] as $section)
            <tr><th colspan="2">{{ $section['label'] }}</th></tr>
            @foreach($section['lines'] as $line)
                <tr><td>{{ $line['label'] }}</td><td class="num">{{ $fmt($line['cents']) }}</td></tr>
            @endforeach
            <tr class="sub"><td>Total de {{ $section['label'] }}</td><td class="num">{{ $fmt($section['total']) }}</td></tr>
        @endforeach
        <tr><th colspan="2">Resultado</th></tr>
        @foreach(['net_revenue' => 'Receita líquida', 'gross_profit' => 'Lucro bruto', 'contribution_margin' => 'Margem de contribuição', 'ebitda' => 'EBITDA', 'result_before_tax' => 'Resultado antes do imposto', 'net_result' => 'Resultado líquido'] as $key => $label)
            <tr class="sub"><td>{{ $label }}</td><td class="num">{{ $fmt($dre['subtotals'][$key] ?? 0) }}</td></tr>
        @endforeach
    </table>

    @if(($dre['uncategorized']['in'] ?? 0) || ($dre['uncategorized']['out'] ?? 0))
        <div class="note">Fora do DRE por falta de categoria: entradas {{ $fmt($dre['uncategorized']['in']) }}, saídas {{ $fmt($dre['uncategorized']['out']) }}.</div>
    @endif
    @foreach($dre['notes'] as $note)
        <div class="note">{{ $note }}</div>
    @endforeach
    <div class="note">Estimativa gerencial. Não substitui a apuração do contador.</div>
</body>
</html>

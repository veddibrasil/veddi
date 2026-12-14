<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Imposto estimado {{ $month->format('m/Y') }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        h2 { font-size: 12px; margin: 14px 0 4px; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 3px 4px; border-bottom: 1px solid #ddd; }
        .num { text-align: right; white-space: nowrap; }
        .note { margin-top: 8px; font-size: 9px; color: #555; }
    </style>
</head>
<body>
    @php $money = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.'); @endphp
    <h1>Imposto estimado — {{ $month->format('m/Y') }}</h1>
    <div class="muted">{{ $company->name }} · gerado em {{ now()->format('d/m/Y H:i') }}</div>

    @foreach($estimates as $estimate)
        <h2>{{ $estimate->profile?->name ?: 'CNPJ '.$estimate->profile?->cnpj_root }} · {{ \App\Models\TaxProfile::REGIMES[$estimate->profile?->regime] ?? $estimate->profile?->regime }}</h2>
        <table>
            <tr><td>Receita do mês</td><td class="num">{{ $money($estimate->revenue) }}</td></tr>
            <tr><td>Receita com ICMS-ST</td><td class="num">{{ $money($estimate->revenue_st) }}</td></tr>
            <tr><td>Receita monofásica</td><td class="num">{{ $money($estimate->revenue_monophasic) }}</td></tr>
            <tr><td>RBT12</td><td class="num">{{ $money($estimate->rbt12) }}</td></tr>
            <tr><td>Faixa</td><td class="num">{{ $estimate->bracket ?? '—' }}</td></tr>
            <tr><td>Alíquota nominal / efetiva</td><td class="num">{{ number_format((float) $estimate->nominal_rate, 2, ',', '.') }}% / {{ number_format((float) $estimate->effective_rate * 100, 4, ',', '.') }}%</td></tr>
            <tr><td><strong>Imposto estimado</strong></td><td class="num"><strong>{{ $money($estimate->estimated_amount) }}</strong></td></tr>
            <tr><td>Pago (baixas e guias conciliadas)</td><td class="num">{{ $money($estimate->paid_amount) }}</td></tr>
            <tr><td>Tabela</td><td class="num">{{ $estimate->table_version ?? '—' }}</td></tr>
        </table>
        @foreach((array) $estimate->warnings as $warning)
            <div class="note">⚠ {{ $warning }}</div>
        @endforeach
    @endforeach

    <div class="note">Estimativa para planejamento. Não gera guia nem PGDAS-D: a apuração e a declaração são do contador.</div>
</body>
</html>

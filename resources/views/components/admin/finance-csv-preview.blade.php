@props(['rows'])

<div role="status" aria-live="polite" class="space-y-1 text-sm break-words">
    <strong>Prévia das primeiras linhas</strong>
    <ol class="space-y-1">
        @forelse ($rows as $line)
            <li>
                {{ $loop->iteration }}.
                @if (! $line)
                    <span class="text-red-700 dark:text-red-300">Linha inválida. Confira os dados e as colunas.</span>
                @elseif (isset($line['order_ref']))
                    Pedido {{ $line['order_ref'] }} @isset($line['gross']) · Bruto {{ \App\Support\Money::format($line['gross']) }} @endisset
                    · Comissão {{ \App\Support\Money::format($line['commission']) }}
                    @isset($line['net']) · Líquido {{ \App\Support\Money::format($line['net']) }} @endisset
                @else
                    {{ $line['posted_at'] }} · {{ $line['memo'] }} · {{ \App\Support\Money::format($line['amount']) }}
                @endif
            </li>
        @empty
            <li>Nenhum dado para exibir.</li>
        @endforelse
    </ol>
</div>

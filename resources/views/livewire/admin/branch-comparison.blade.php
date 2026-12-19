@php
    $money = fn (float $value) => 'R$ '.number_format($value, 2, ',', '.');
    $rows = $comparison['rows'];
    $totals = $comparison['totals'];
    $previousLabel = $periods[$comparison['period']]['previous'];
    $reportDates = [
        'dateStart' => $comparison['start']->format('Y-m-d'),
        'dateEnd' => $comparison['end']->format('Y-m-d'),
    ];
@endphp

<section class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="branch-comparison-title" data-test="branch-comparison">
    <div class="px-4 py-3 border-b flex flex-wrap items-center justify-between gap-3 dark:border-zinc-700">
        <div>
            <h2 id="branch-comparison-title" class="font-semibold text-neutral-700 dark:text-neutral-200">Comparativo de filiais</h2>
            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                Pedidos confirmados, sem consumo de funcionário. Variação contra {{ $previousLabel }}.
            </p>
        </div>

        <flux:radio.group wire:model.live="period" variant="segmented" size="sm" aria-label="Período do comparativo">
            @foreach ($periods as $key => $meta)
                <flux:radio :value="$key" :label="$meta['label']" />
            @endforeach
        </flux:radio.group>
    </div>

    <div class="overflow-x-auto" wire:loading.class="opacity-60" wire:target="period">
        <table class="table-stack table-stack--grid w-full text-sm">
            <thead>
                <tr class="border-b text-left dark:border-zinc-700">
                    <th scope="col" class="px-4 py-2 font-medium text-neutral-500 dark:text-neutral-400">Filial</th>
                    <th scope="col" class="px-4 py-2 font-medium text-neutral-500 dark:text-neutral-400 text-right">Faturamento</th>
                    <th scope="col" class="px-4 py-2 font-medium text-neutral-500 dark:text-neutral-400 text-right">Pedidos</th>
                    <th scope="col" class="px-4 py-2 font-medium text-neutral-500 dark:text-neutral-400 text-right">Ticket médio</th>
                    <th scope="col" class="px-4 py-2 font-medium text-neutral-500 dark:text-neutral-400 text-right">Cancelados</th>
                    <th scope="col" class="px-4 py-2 font-medium text-neutral-500 dark:text-neutral-400 text-right">Variação</th>
                </tr>
            </thead>
            <tbody class="divide-y dark:divide-zinc-700">
                @foreach ($rows as $row)
                    <tr wire:key="branch-row-{{ $row['branch_id'] }}" data-test="branch-row-{{ $row['branch_id'] }}">
                        <td data-label="Filial" class="px-4 py-3">
                            @if ($canOpenReport)
                                <a href="{{ route('admin.orders.report', ['branchFilter' => $row['branch_id'], ...$reportDates]) }}"
                                   class="tap inline-flex items-center font-semibold text-neutral-800 hover:text-[#7A00A3] hover:underline dark:text-neutral-100 dark:hover:text-purple-300">
                                    {{ $row['name'] }}
                                </a>
                            @else
                                <span class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $row['name'] }}</span>
                            @endif
                            @unless ($row['active'])
                                <span class="ml-1 text-xs text-neutral-500 dark:text-neutral-400">(inativa)</span>
                            @endunless
                            <div class="mt-1.5 h-1.5 w-full max-w-48 rounded-full bg-neutral-100 overflow-hidden dark:bg-zinc-700"
                                 role="img" aria-label="{{ number_format($row['share'], 1, ',', '.') }}% do faturamento da rede">
                                <div class="h-full rounded-full bg-[#7A00A3] dark:bg-purple-400" style="width: {{ $row['share'] }}%"></div>
                            </div>
                        </td>
                        <td data-label="Faturamento" class="px-4 py-3 text-right tabular-nums">
                            <span class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $money($row['revenue']) }}</span>
                            <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ number_format($row['share'], 1, ',', '.') }}% da rede</span>
                        </td>
                        <td data-label="Pedidos" class="px-4 py-3 text-right tabular-nums text-neutral-700 dark:text-neutral-300">{{ $row['orders'] }}</td>
                        <td data-label="Ticket médio" class="px-4 py-3 text-right tabular-nums text-neutral-700 dark:text-neutral-300">{{ $money($row['average_ticket']) }}</td>
                        <td data-label="Cancelados" class="px-4 py-3 text-right tabular-nums {{ $row['cancelled'] > 0 ? 'text-red-600 dark:text-red-400' : 'text-neutral-500 dark:text-neutral-400' }}">{{ $row['cancelled'] }}</td>
                        <td data-label="Variação" class="px-4 py-3 text-right tabular-nums">
                            @include('livewire.admin.partials.branch-comparison-change', ['change' => $row['change']])
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="border-t-2 bg-neutral-50 dark:border-zinc-600 dark:bg-zinc-900/40">
                    <th scope="row" data-label="Filial" class="px-4 py-3 text-left font-semibold text-neutral-800 dark:text-neutral-100">Toda a rede</th>
                    <td data-label="Faturamento" class="px-4 py-3 text-right tabular-nums font-bold text-neutral-900 dark:text-white">{{ $money($totals['revenue']) }}</td>
                    <td data-label="Pedidos" class="px-4 py-3 text-right tabular-nums font-semibold text-neutral-800 dark:text-neutral-100">{{ $totals['orders'] }}</td>
                    <td data-label="Ticket médio" class="px-4 py-3 text-right tabular-nums font-semibold text-neutral-800 dark:text-neutral-100">{{ $money($totals['average_ticket']) }}</td>
                    <td data-label="Cancelados" class="px-4 py-3 text-right tabular-nums text-neutral-700 dark:text-neutral-300">{{ $totals['cancelled'] }}</td>
                    <td data-label="Variação" class="px-4 py-3 text-right tabular-nums">
                        @include('livewire.admin.partials.branch-comparison-change', ['change' => $totals['change']])
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>

<div class="space-y-5">
    @php
        $money = fn (?float $amount) => $amount === null ? 'Sem custo' : 'R$ '.number_format($amount, 2, ',', '.');
        $quantity = function (array $row) {
            [$value, $unit] = \App\Support\StockUnit::toDisplay($row['quantity'], $row['unit']);

            return rtrim(rtrim(number_format($value, 3, ',', '.'), '0'), ',').' '.$unit;
        };
    @endphp

    <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Relatórios de custo</h1>

    @if ($branches->isEmpty())
        <flux:text>Nenhuma filial disponível.</flux:text>
    @else
        <form wire:submit="applyFilters" class="flex flex-wrap items-start gap-3 rounded-xl border bg-white p-4 dark:border-zinc-700 dark:bg-zinc-800">
            <flux:select label="Filial" wire:model="branchFilter" :disabled="$branches->count() === 1">
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input type="date" label="De" wire:model="dateFrom" />
            <flux:input type="date" label="Até" wire:model="dateTo" />
            <flux:button type="submit" variant="primary" class="mt-6">Aplicar filtros</flux:button>
        </form>
    @endif

    @if ($results)
        <flux:text size="sm">
            {{ $branches->find((int) $appliedFilters['branchFilter'])->name }}
            · {{ \Carbon\CarbonImmutable::parse($appliedFilters['dateFrom'])->format('d/m/Y') }}
            a {{ \Carbon\CarbonImmutable::parse($appliedFilters['dateTo'])->format('d/m/Y') }}
        </flux:text>

        @foreach (['consumption' => 'Consumo por período', 'losses' => 'Perdas por motivo'] as $report => $title)
            <section class="rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
                <div class="border-b px-4 py-3 dark:border-zinc-700">
                    <flux:heading size="lg">{{ $title }}</flux:heading>
                    @if ($report === 'consumption')
                        <flux:text size="sm">Baixas de pedidos menos devoluções registradas no período.</flux:text>
                    @else
                        <flux:text size="sm">Perdas líquidas de estornos e consumo mantido em pedidos cancelados ou estornados.</flux:text>
                    @endif
                </div>
                @if ($results[$report]->isEmpty())
                    <p class="px-4 py-6 text-sm text-neutral-500 dark:text-neutral-400">Nenhum movimento encontrado no período.</p>
                @else
                    <table class="table-stack w-full text-sm">
                        <thead class="border-b text-neutral-500 dark:border-zinc-700 dark:text-neutral-400">
                            <tr>
                                @if ($report === 'losses')
                                    <th scope="col" class="px-4 py-2 text-left">Motivo</th>
                                @endif
                                <th scope="col" class="px-4 py-2 text-left">Item</th>
                                <th scope="col" class="px-4 py-2 text-right">Quantidade</th>
                                <th scope="col" class="px-4 py-2 text-right">Custo</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y dark:divide-zinc-700">
                            @foreach ($results[$report] as $row)
                                <tr>
                                    @if ($report === 'losses')
                                        <td data-label="Motivo" class="px-4 py-2">{{ $row['reason'] }}</td>
                                    @endif
                                    <td data-label="Item" class="px-4 py-2">{{ $row['name'] }}</td>
                                    <td data-label="Quantidade" class="px-4 py-2 text-right">{{ $quantity($row) }}</td>
                                    <td data-label="Custo" class="px-4 py-2 text-right">{{ $money($row['cost']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>
        @endforeach

        <section class="rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
            <div class="border-b px-4 py-3 dark:border-zinc-700">
                <flux:heading size="lg">Margem por produto</flux:heading>
                <flux:text size="sm">Receita bruta dos itens vendidos antes dos descontos e taxas do pedido. A margem usa os insumos registrados para cada item vendido. Para revenda, usa o custo da última entrada lançada até a venda que segue válida.</flux:text>
            </div>
            @if ($results['margins']->isEmpty())
                <p class="px-4 py-6 text-sm text-neutral-500 dark:text-neutral-400">Nenhum produto vendido no período.</p>
            @else
                <table class="table-stack w-full text-sm">
                    <thead class="border-b text-neutral-500 dark:border-zinc-700 dark:text-neutral-400">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left">Produto</th>
                            <th scope="col" class="px-4 py-2 text-right">Vendidos</th>
                            <th scope="col" class="px-4 py-2 text-right">Receita bruta</th>
                            <th scope="col" class="px-4 py-2 text-right">Custo dos itens</th>
                            <th scope="col" class="px-4 py-2 text-right">Margem bruta</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y dark:divide-zinc-700">
                        @foreach ($results['margins'] as $row)
                            <tr>
                                <td data-label="Produto" class="px-4 py-2">{{ $row['name'] }}</td>
                                <td data-label="Vendidos" class="px-4 py-2 text-right">{{ number_format($row['quantity'], 0, ',', '.') }}</td>
                                <td data-label="Receita bruta" class="px-4 py-2 text-right">{{ $money($row['revenue']) }}</td>
                                <td data-label="Custo dos itens" class="px-4 py-2 text-right">{{ $money($row['cost']) }}</td>
                                <td data-label="Margem bruta" class="px-4 py-2 text-right">
                                    {{ $row['margin'] !== null ? $money($row['margin']) : '—' }}
                                    @if ($row['margin_percent'] !== null)
                                        ({{ number_format($row['margin_percent'], 1, ',', '.') }}%)
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section class="rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
            <div class="border-b px-4 py-3 dark:border-zinc-700">
                <flux:heading size="lg">CMV real × teórico</flux:heading>
                <flux:text size="sm">Para cada insumo, o CMV real usa o valor do saldo na primeira contagem, mais compras líquidas, menos o valor do saldo na última contagem. O teórico soma o custo das baixas líquidas das vendas entre essas contagens.</flux:text>
            </div>
            @if ($results['comparison']->isEmpty())
                <p class="px-4 py-6 text-sm text-neutral-500 dark:text-neutral-400">Comparativo indisponível. São necessárias duas contagens fechadas com o mesmo insumo no período.</p>
            @else
                <table class="table-stack w-full text-sm">
                    <thead class="border-b text-neutral-500 dark:border-zinc-700 dark:text-neutral-400">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left">Insumo</th>
                            <th scope="col" class="px-4 py-2 text-left">Contagens</th>
                            <th scope="col" class="px-4 py-2 text-right">CMV real</th>
                            <th scope="col" class="px-4 py-2 text-right">CMV teórico</th>
                            <th scope="col" class="px-4 py-2 text-right">Diferença</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y dark:divide-zinc-700">
                        @foreach ($results['comparison'] as $row)
                            <tr>
                                <td data-label="Insumo" class="px-4 py-2">{{ $row['name'] }}</td>
                                <td data-label="Contagens" class="px-4 py-2">
                                    {{ \Carbon\CarbonImmutable::parse($row['from'])->format('d/m/Y H:i') }}
                                    a {{ \Carbon\CarbonImmutable::parse($row['to'])->format('d/m/Y H:i') }}
                                </td>
                                <td data-label="CMV real" class="px-4 py-2 text-right">{{ $money($row['real']) }}</td>
                                <td data-label="CMV teórico" class="px-4 py-2 text-right">{{ $money($row['theoretical']) }}</td>
                                <td data-label="Diferença" class="px-4 py-2 text-right">{{ $row['real'] !== null && $row['theoretical'] !== null ? $money($row['real'] - $row['theoretical']) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <div class="border-t px-4 py-3 dark:border-zinc-700">
                <flux:text size="sm">
                    CMV estimado de revenda no período
                    <strong>{{ $results['resaleCost'] !== null ? $money($results['resaleCost']) : 'Indisponível' }}</strong>
                </flux:text>
            </div>
        </section>
    @endif
</div>

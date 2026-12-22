<div class="space-y-5">

    @php
        $money = fn (?float $amount) => $amount === null ? 'Sem custo' : 'R$ '.number_format($amount, 2, ',', '.');
        $quantity = function (array $row) {
            [$value, $unit] = \App\Support\StockUnit::toDisplay($row['quantity'], $row['unit']);

            return rtrim(rtrim(number_format($value, 3, ',', '.'), '0'), ',').' '.$unit;
        };
    @endphp

    <x-admin.page-header title="Relatórios de custo">
        <x-slot:description>
            @if ($results)
                {{ $branches->find((int) $appliedFilters['branchFilter'])?->name }}
                · {{ \Carbon\CarbonImmutable::parse($appliedFilters['dateFrom'])->format('d/m/Y') }}
                a {{ \Carbon\CarbonImmutable::parse($appliedFilters['dateTo'])->format('d/m/Y') }}
            @else
                Quanto custou o que você vendeu: margem, CMV e perdas por filial.
            @endif
        </x-slot:description>
        <x-slot:actions>
            @if ($results)
                <flux:button variant="ghost" icon="arrow-down-tray" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">
                    <span wire:loading.remove wire:target="exportCsv">Exportar CSV</span>
                    <span wire:loading wire:target="exportCsv">Exportando...</span>
                </flux:button>
            @endif
            <flux:button variant="ghost" icon="clipboard-document-check" :href="route('admin.stock.coverage')" wire:navigate>
                Fichas pendentes
            </flux:button>
            <flux:button variant="ghost" icon="list-bullet" :href="route('admin.stock.movements')" wire:navigate>
                Extrato
            </flux:button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.stock-nav current="cost-reports" />

    @if ($branches->isEmpty())
        <div class="bg-white border rounded-xl shadow-sm p-6 text-sm text-neutral-500 dark:bg-zinc-800 dark:border-zinc-700 dark:text-neutral-400">
            Nenhuma filial disponível.
        </div>
    @else
        <form wire:submit="applyFilters" class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700">
            <h2 class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar relatório</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
                <flux:select label="Filial" wire:model="branchFilter" :disabled="$branches->count() === 1">
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="date" label="De" wire:model="dateFrom" />
                <flux:input type="date" label="Até" wire:model="dateTo" />
                <flux:button type="submit" variant="primary" class="w-full sm:w-auto" wire:loading.attr="disabled" wire:target="applyFilters">
                    <span wire:loading.remove wire:target="applyFilters">Aplicar filtros</span>
                    <span wire:loading wire:target="applyFilters">Calculando...</span>
                </flux:button>
            </div>
        </form>
    @endif

    @if ($results)
        @foreach (['consumption' => 'Consumo por período', 'losses' => 'Perdas por motivo'] as $report => $title)
            <section class="bg-white border rounded-xl shadow-sm overflow-hidden dark:border-zinc-700 dark:bg-zinc-800">
                <div class="border-b px-4 py-3 dark:border-zinc-700">
                    <flux:heading level="2" size="lg">{{ $title }}</flux:heading>
                    @if ($report === 'consumption')
                        <flux:text size="sm">Baixas de pedidos menos devoluções registradas no período.</flux:text>
                    @else
                        <flux:text size="sm">Perdas líquidas de estornos e consumo mantido em pedidos cancelados ou estornados.</flux:text>
                    @endif
                </div>
                @if ($results[$report]->isEmpty())
                    <p class="px-4 py-6 text-sm text-neutral-600 dark:text-neutral-400">Nenhum movimento encontrado no período.</p>
                @else
                    <div class="overflow-x-auto">
                    <table class="table-stack w-full text-sm">
                        <thead class="bg-neutral-50 border-b text-neutral-600 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:border-zinc-700 dark:text-neutral-300">
                            <tr>
                                @if ($report === 'losses')
                                    <th scope="col" class="px-4 py-2.5 text-left">Motivo</th>
                                @endif
                                <th scope="col" class="px-4 py-2.5 text-left">Item</th>
                                <th scope="col" class="px-4 py-2.5 text-right">Quantidade</th>
                                <th scope="col" class="px-4 py-2.5 text-right">Custo</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y dark:divide-zinc-700">
                            @foreach ($results[$report] as $row)
                                <tr wire:key="report-{{ $report }}-{{ $loop->index }}-{{ md5(($row['reason'] ?? '').'|'.$row['name']) }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                    @if ($report === 'losses')
                                        <td data-label="Motivo" class="px-4 py-2.5">{{ $row['reason'] }}</td>
                                    @endif
                                    <td data-label="Item" class="px-4 py-2.5 font-medium">{{ $row['name'] }}</td>
                                    <td data-label="Quantidade" class="px-4 py-2.5 text-right">{{ $quantity($row) }}</td>
                                    <td data-label="Custo" class="px-4 py-2.5 text-right">{{ $money($row['cost']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        @php $totalReportCost = $results[$report]->sum(fn ($r) => (float) ($r['cost'] ?? 0)); @endphp
                        <tfoot class="bg-neutral-50 border-t font-semibold text-neutral-800 dark:bg-zinc-700/50 dark:border-zinc-700 dark:text-neutral-100">
                            <tr>
                                <td colspan="{{ $report === 'losses' ? 3 : 2 }}" class="px-4 py-2.5 text-right text-xs uppercase tracking-wide text-neutral-600 dark:text-neutral-300">Total apurado</td>
                                <td class="px-4 py-2.5 text-right">{{ $money($totalReportCost) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                    </div>
                @endif
            </section>
        @endforeach

        <section class="bg-white border rounded-xl shadow-sm overflow-hidden dark:border-zinc-700 dark:bg-zinc-800">
            <div class="border-b px-4 py-3 dark:border-zinc-700">
                <flux:heading level="2" size="lg">Margem por produto</flux:heading>
                <flux:text size="sm">Receita bruta dos itens vendidos antes dos descontos e taxas do pedido. A margem usa os insumos registrados para cada item vendido. Para revenda, usa o custo da última entrada lançada até a venda que segue válida.</flux:text>
            </div>
            @if ($results['margins']->isEmpty())
                <p class="px-4 py-6 text-sm text-neutral-600 dark:text-neutral-400">Nenhum produto vendido no período.</p>
            @else
                <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 border-b text-neutral-600 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:border-zinc-700 dark:text-neutral-300">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 text-left">Produto</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Vendidos</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Receita bruta</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Custo dos itens</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Margem bruta</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y dark:divide-zinc-700">
                        @foreach ($results['margins'] as $row)
                            <tr wire:key="margin-{{ $row['product_id'] ?? $loop->index }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td data-label="Produto" class="px-4 py-2.5 font-medium">{{ $row['name'] }}</td>
                                <td data-label="Vendidos" class="px-4 py-2.5 text-right">{{ number_format($row['quantity'], 0, ',', '.') }}</td>
                                <td data-label="Receita bruta" class="px-4 py-2.5 text-right">{{ $money($row['revenue']) }}</td>
                                <td data-label="Custo dos itens" class="px-4 py-2.5 text-right">{{ $money($row['cost']) }}</td>
                                <td data-label="Margem bruta" class="px-4 py-2.5 text-right {{ $row['margin'] !== null && $row['margin'] < 0 ? 'text-red-700 dark:text-red-400 font-semibold' : '' }}">
                                    {{ $row['margin'] !== null ? $money($row['margin']) : '—' }}
                                    @if ($row['margin_percent'] !== null)
                                        ({{ number_format($row['margin_percent'], 1, ',', '.') }}%)
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    @php
                        $totalMarginQty = $results['margins']->sum('quantity');
                        $totalMarginRev = $results['margins']->sum('revenue');
                        $allMarginCostsKnown = ! $results['margins']->containsStrict('cost', null);
                        $totalMarginCost = $allMarginCostsKnown ? $results['margins']->sum('cost') : null;
                        $totalMarginValue = $totalMarginCost !== null ? $totalMarginRev - $totalMarginCost : null;
                    @endphp
                    <tfoot class="bg-neutral-50 border-t font-semibold text-neutral-800 dark:bg-zinc-700/50 dark:border-zinc-700 dark:text-neutral-100">
                        <tr>
                            <td class="px-4 py-2.5 text-xs uppercase tracking-wide text-neutral-600 dark:text-neutral-300">Totais</td>
                            <td class="px-4 py-2.5 text-right">{{ number_format($totalMarginQty, 0, ',', '.') }}</td>
                            <td class="px-4 py-2.5 text-right">{{ $money($totalMarginRev) }}</td>
                            <td class="px-4 py-2.5 text-right">{{ $money($totalMarginCost) }}</td>
                            <td class="px-4 py-2.5 text-right {{ $totalMarginValue !== null && $totalMarginValue < 0 ? 'text-red-700 dark:text-red-400' : '' }}">
                                {{ $totalMarginValue !== null ? $money($totalMarginValue) : '—' }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
                </div>
            @endif
        </section>

        <section class="bg-white border rounded-xl shadow-sm overflow-hidden dark:border-zinc-700 dark:bg-zinc-800">
            <div class="border-b px-4 py-3 dark:border-zinc-700">
                <flux:heading level="2" size="lg">CMV real × teórico</flux:heading>
                <flux:text size="sm">Para cada insumo, o CMV real usa o valor do saldo na primeira contagem, mais compras líquidas, menos o valor do saldo na última contagem. O teórico soma o custo das baixas líquidas das vendas entre essas contagens.</flux:text>
            </div>
            @if ($results['comparison']->isEmpty())
                <p class="px-4 py-6 text-sm text-neutral-600 dark:text-neutral-400">
                    Comparativo indisponível. São necessárias duas contagens fechadas com o mesmo insumo no período.
                    <a href="{{ route('admin.stock.counts') }}" wire:navigate class="text-brand-600 hover:underline dark:text-brand-400 font-medium ml-1">Ir para Contagem →</a>
                </p>
            @else
                <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 border-b text-neutral-600 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:border-zinc-700 dark:text-neutral-300">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 text-left">Insumo</th>
                            <th scope="col" class="px-4 py-2.5 text-left">Contagens</th>
                            <th scope="col" class="px-4 py-2.5 text-right">CMV real</th>
                            <th scope="col" class="px-4 py-2.5 text-right">CMV teórico</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Diferença</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y dark:divide-zinc-700">
                        @foreach ($results['comparison'] as $row)
                            @php $diffCmv = ($row['real'] !== null && $row['theoretical'] !== null) ? ($row['real'] - $row['theoretical']) : null; @endphp
                            <tr wire:key="cmv-{{ $row['stock_item_id'] ?? $loop->index }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td data-label="Insumo" class="px-4 py-2.5 font-medium">{{ $row['name'] }}</td>
                                <td data-label="Contagens" class="px-4 py-2.5">
                                    {{ \Carbon\CarbonImmutable::parse($row['from'])->format('d/m/Y H:i') }}
                                    a {{ \Carbon\CarbonImmutable::parse($row['to'])->format('d/m/Y H:i') }}
                                </td>
                                <td data-label="CMV real" class="px-4 py-2.5 text-right">{{ $money($row['real']) }}</td>
                                <td data-label="CMV teórico" class="px-4 py-2.5 text-right">{{ $money($row['theoretical']) }}</td>
                                <td data-label="Diferença" class="px-4 py-2.5 text-right {{ $diffCmv !== null && $diffCmv > 0 ? 'text-red-700 dark:text-red-400 font-semibold' : ($diffCmv !== null && $diffCmv < 0 ? 'text-emerald-700 dark:text-emerald-400' : '') }}">
                                    {{ $diffCmv !== null ? ($diffCmv > 0 ? '+' : '').$money($diffCmv) : '—' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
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

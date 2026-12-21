@php
    use App\Support\Money;

    $classStyles = [
        'star' => ['dot' => 'fill-green-500', 'badge' => 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300', 'criteria' => 'Alta venda · alta margem'],
        'plowhorse' => ['dot' => 'fill-amber-500', 'badge' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300', 'criteria' => 'Alta venda · baixa margem'],
        'puzzle' => ['dot' => 'fill-blue-500', 'badge' => 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300', 'criteria' => 'Baixa venda · alta margem'],
        'dog' => ['dot' => 'fill-red-500', 'badge' => 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300', 'criteria' => 'Baixa venda · baixa margem'],
    ];
@endphp

<div class="space-y-6">
    <x-admin.page-header
        title="Engenharia de cardápio"
        description="Quais produtos vendem muito e dão boa margem, e o que fazer com cada um."
    />

    @unless($stockActive)
        <x-admin.alert variant="info" icon="information-circle" heading="A margem depende do Estoque Geral">
            Sem o Estoque Geral ativo não há custo dos produtos, então eles aparecem em "Sem custo". Com o módulo, cadastre a ficha técnica (insumos) ou lance as entradas de revenda com custo.
        </x-admin.alert>
    @endunless

    <x-admin.filter-card cols="sm:grid-cols-2 lg:grid-cols-4" :count="$items->count()">
        <flux:select wire:model.live="branchFilter" label="Filial">
            @foreach($branches as $branch)
                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="period" label="Período">
            @foreach(\App\Livewire\Admin\Reports\MenuEngineering::PERIODS as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="categoryFilter" label="Categoria">
            <option value="">Todas</option>
            @foreach($categories as $id => $name)
                <option value="{{ $id }}">{{ $name }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="classFilter" label="Classificação">
            <option value="">Todas</option>
            @foreach($classes as $key => $class)
                <option value="{{ $key }}">{{ $class['label'] }}</option>
            @endforeach
        </flux:select>
    </x-admin.filter-card>

    @if($analysis === null)
        <x-admin.empty-state title="Nenhuma filial disponível" icon="building-storefront">
            Escolha uma filial à qual você tem acesso.
        </x-admin.empty-state>
    @elseif($analysis['items'] === [] && $analysis['without_cost'] === [])
        <x-admin.empty-state title="Sem vendas no período" icon="chart-bar">
            Não há vendas confirmadas desta filial no período escolhido.
        </x-admin.empty-state>
    @else
        @if($analysis['items'] !== [])
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                @foreach($classes as $key => $class)
                    <button type="button" wire:click="$set('classFilter', '{{ $classFilter === $key ? '' : $key }}')"
                        class="rounded-xl border bg-white p-4 text-left shadow-sm transition-colors hover:border-brand-300 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-500 dark:border-zinc-700 dark:bg-zinc-800 dark:hover:border-brand-700 {{ $classFilter === $key ? 'border-brand-500 dark:border-brand-500' : '' }}"
                        aria-pressed="{{ $classFilter === $key ? 'true' : 'false' }}">
                        <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $classStyles[$key]['badge'] }}">{{ $class['label'] }}</span>
                        <p class="mt-2 text-2xl font-bold num text-neutral-800 dark:text-neutral-100">{{ $analysis['counts'][$key] }}</p>
                        <p class="mt-0.5 text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ $classStyles[$key]['criteria'] }}</p>
                        <p class="mt-0.5 text-xs text-neutral-600 dark:text-neutral-400">{{ $class['action'] }}</p>
                    </button>
                @endforeach
            </div>

            @php
                $maxMix = max(1, max(array_column($analysis['items'], 'mix_pct')));
                $margins = array_column($analysis['items'], 'unit_margin_cents');
                $minMargin = min(0, min($margins));
                $maxMargin = max(1, max($margins));
                $span = max(1, $maxMargin - $minMargin);
                $x = fn (float $mix) => 40 + ($mix / ($maxMix * 1.1)) * 540;
                $y = fn (int $cents) => 250 - (($cents - $minMargin) / ($span * 1.1)) * 230;
                $thresholdX = $x((float) $analysis['thresholds']['popularity_pct']);
                $thresholdY = $y((int) $analysis['thresholds']['avg_margin_cents']);
            @endphp
            <section class="rounded-xl border bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-800" aria-labelledby="matrix-title">
                <h2 id="matrix-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Matriz popularidade × margem</h2>
                <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-400">
                    Linha vertical: popularidade mínima ({{ number_format($analysis['thresholds']['popularity_pct'], 1, ',', '.') }}% das vendas). Linha horizontal: margem média por unidade ({{ Money::format($analysis['thresholds']['avg_margin_cents']) }}).
                </p>
                <svg viewBox="0 0 600 280" class="mt-3 h-auto w-full" role="img" aria-label="Gráfico de dispersão dos produtos por popularidade e margem">
                    <line x1="40" y1="250" x2="590" y2="250" class="stroke-neutral-300 dark:stroke-zinc-600" />
                    <line x1="40" y1="10" x2="40" y2="250" class="stroke-neutral-300 dark:stroke-zinc-600" />
                    <line x1="{{ $thresholdX }}" y1="10" x2="{{ $thresholdX }}" y2="250" stroke-dasharray="4 4" class="stroke-neutral-400 dark:stroke-zinc-500" />
                    <line x1="40" y1="{{ $thresholdY }}" x2="590" y2="{{ $thresholdY }}" stroke-dasharray="4 4" class="stroke-neutral-400 dark:stroke-zinc-500" />
                    <text x="586" y="22" text-anchor="end" class="fill-neutral-600 dark:fill-neutral-400 text-[10px]">Estrela</text>
                    <text x="46" y="22" class="fill-neutral-600 dark:fill-neutral-400 text-[10px]">Quebra-cabeça</text>
                    <text x="586" y="244" text-anchor="end" class="fill-neutral-600 dark:fill-neutral-400 text-[10px]">Cavalo de batalha</text>
                    <text x="46" y="244" class="fill-neutral-600 dark:fill-neutral-400 text-[10px]">Abacaxi</text>
                    <text x="315" y="272" text-anchor="middle" class="fill-neutral-600 dark:fill-neutral-400 text-[10px]">Popularidade (% das vendas) →</text>
                    <text x="14" y="130" text-anchor="middle" transform="rotate(-90 14 130)" class="fill-neutral-600 dark:fill-neutral-400 text-[10px]">Margem unitária →</text>
                    @foreach($analysis['items'] as $row)
                        @php($dimmed = $classFilter !== '' && $classFilter !== $row['class'])
                        <circle cx="{{ $x((float) $row['mix_pct']) }}" cy="{{ $y((int) $row['unit_margin_cents']) }}" r="{{ $dimmed ? 4 : 5.5 }}" class="{{ $classStyles[$row['class']]['dot'] }} {{ $dimmed ? 'opacity-25' : 'opacity-90' }}">
                            <title>{{ $row['name'] }}: {{ number_format($row['mix_pct'], 1, ',', '.') }}% das vendas, margem {{ Money::format($row['unit_margin_cents']) }}</title>
                        </circle>
                    @endforeach
                </svg>
            </section>

            <div class="overflow-x-auto rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
                <table class="table-stack min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                    <thead>
                        <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                            <th class="px-3 py-3">Produto</th>
                            <th class="px-3 py-3">Classificação</th>
                            <th class="px-3 py-3 text-right">Vendidos</th>
                            <th class="px-3 py-3 text-right">% das vendas</th>
                            <th class="px-3 py-3 text-right">Preço médio</th>
                            <th class="px-3 py-3 text-right">Custo unit.</th>
                            <th class="px-3 py-3 text-right">Margem unit.</th>
                            <th class="px-3 py-3 text-right">Margem total</th>
                            <th class="px-3 py-3 text-right"><span class="sr-only">Ações</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                        @forelse($items as $row)
                            <tr wire:key="me-{{ $row['product_id'] }}">
                                <td data-label="Produto" class="px-3 py-2">
                                    <p class="font-medium text-neutral-800 dark:text-neutral-100">{{ $row['name'] }}</p>
                                    @if($row['category'])
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $row['category'] }}</p>
                                    @endif
                                </td>
                                <td data-label="Classificação" class="px-3 py-2">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $classStyles[$row['class']]['badge'] }}">{{ $row['label'] }}</span>
                                    <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ $row['action'] }}</p>
                                </td>
                                <td data-label="Vendidos" class="px-3 py-2 text-right num">{{ number_format($row['quantity'], 0, ',', '.') }}</td>
                                <td data-label="% das vendas" class="px-3 py-2 text-right num">{{ number_format($row['mix_pct'], 1, ',', '.') }}%</td>
                                <td data-label="Preço médio" class="px-3 py-2 text-right num">{{ Money::format($row['unit_price_cents']) }}</td>
                                <td data-label="Custo unit." class="px-3 py-2 text-right num">{{ Money::format($row['unit_cost_cents']) }}</td>
                                <td data-label="Margem unit." class="px-3 py-2 text-right num {{ $row['unit_margin_cents'] < 0 ? 'text-red-600 dark:text-red-400' : '' }}">
                                    {{ Money::format($row['unit_margin_cents']) }}
                                    @if($row['margin_pct'] !== null)
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ number_format($row['margin_pct'], 1, ',', '.') }}%</span>
                                    @endif
                                </td>
                                <td data-label="Margem total" class="px-3 py-2 text-right num">{{ Money::format($row['margin_cents']) }}</td>
                                <td data-label="Ações" class="px-3 py-2 text-right whitespace-nowrap">
                                    @if($canEditProducts && $row['exists'])
                                        <a href="{{ route('admin.products.edit', $row['product_id']) }}" wire:navigate class="inline-flex min-h-8 max-sm:min-h-11 items-center whitespace-nowrap rounded-md px-2 text-sm font-medium text-brand-700 hover:bg-brand-50 dark:text-brand-400 dark:hover:bg-brand-900/20">Editar preço</a>
                                    @endif
                                    @if($canManageSupplies && $stockActive && $row['exists'])
                                        <a href="{{ route('admin.products.recipe', $row['product_id']) }}" wire:navigate class="inline-flex min-h-8 max-sm:min-h-11 items-center whitespace-nowrap rounded-md px-2 text-sm font-medium text-brand-700 hover:bg-brand-50 dark:text-brand-400 dark:hover:bg-brand-900/20">Ficha técnica</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9">
                                    <x-admin.empty-state title="Nenhum produto nesta classificação" icon="funnel">
                                        Limpe o filtro de classificação para ver todos os produtos analisados.
                                        <x-slot:action>
                                            <x-admin.button variant="outline" wire:click="$set('classFilter', '')">Ver todos</x-admin.button>
                                        </x-slot:action>
                                    </x-admin.empty-state>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif

        @if($analysis['without_cost'] !== [])
            <section class="space-y-3" aria-labelledby="without-cost-title">
                <h2 id="without-cost-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">
                    Sem custo ({{ count($analysis['without_cost']) }})
                </h2>
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Estes produtos venderam no período, mas o custo é desconhecido. Complete a ficha técnica para calcular a margem.</p>
                <div class="overflow-x-auto rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
                    <table class="table-stack min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                        <thead>
                            <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                                <th class="px-3 py-3">Produto</th>
                                <th class="px-3 py-3">Motivo</th>
                                <th class="px-3 py-3 text-right">Vendidos</th>
                                <th class="px-3 py-3 text-right">Faturamento</th>
                                <th class="px-3 py-3 text-right"><span class="sr-only">Ações</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                            @foreach($analysis['without_cost'] as $row)
                                <tr wire:key="me-nc-{{ $row['product_id'] }}">
                                    <td data-label="Produto" class="px-3 py-2 font-medium text-neutral-800 dark:text-neutral-100">{{ $row['name'] }}</td>
                                    <td data-label="Motivo" class="px-3 py-2 text-neutral-600 dark:text-neutral-400">{{ $row['reason'] }}</td>
                                    <td data-label="Vendidos" class="px-3 py-2 text-right num">{{ number_format($row['quantity'], 0, ',', '.') }}</td>
                                    <td data-label="Faturamento" class="px-3 py-2 text-right num">{{ Money::format($row['revenue_cents']) }}</td>
                                    <td data-label="Ações" class="px-3 py-2 text-right">
                                        @if($canManageSupplies && $stockActive && $row['exists'])
                                            <a href="{{ route('admin.products.recipe', $row['product_id']) }}" wire:navigate class="inline-flex min-h-8 max-sm:min-h-11 items-center whitespace-nowrap rounded-md px-2 text-sm font-medium text-brand-700 hover:bg-brand-50 dark:text-brand-400 dark:hover:bg-brand-900/20">Completar ficha técnica</a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endif
</div>

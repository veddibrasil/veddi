<div class="space-y-4">
    <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Cobertura de ficha técnica</h1>
    <p class="text-sm text-neutral-500 dark:text-neutral-400">
        Produtos vendidos no período sem ficha técnica cadastrada. Adicione as fichas para calcular o consumo de insumos.
    </p>

    {{-- Filtros --}}
    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap gap-3 items-end">
            <div>
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">De</label>
                <flux:input wire:model.live="dateFrom" type="date" />
            </div>
            <div>
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Até</label>
                <flux:input wire:model.live="dateTo" type="date" />
            </div>
            <div class="flex-1 min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial</label>
                <flux:select wire:model.live="branchFilter">
                    <flux:select.option value="">Todas as filiais</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </div>
    </div>

    {{-- Resumo --}}
    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex gap-8">
            <div>
                <span class="text-xs font-medium text-neutral-500 uppercase dark:text-neutral-400">Produtos vendidos</span>
                <p class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">{{ $totalSold }}</p>
            </div>
            <div>
                <span class="text-xs font-medium text-neutral-500 uppercase dark:text-neutral-400">Sem ficha</span>
                <p class="text-2xl font-bold {{ $noRecipe > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">{{ $noRecipe }}</p>
            </div>
        </div>
    </div>

    {{-- Produtos sem ficha --}}
    <div class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
        <div class="px-4 py-3 border-b dark:border-zinc-700">
            <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Produtos sem ficha técnica</h2>
        </div>
        @if ($productsWithoutRecipe->isEmpty())
            <p class="text-center py-10 text-sm text-neutral-400 dark:text-neutral-500">Todos os produtos vendidos têm ficha técnica. ✓</p>
        @else
            <table class="min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2 text-left">Produto</th>
                        <th class="px-4 py-2 text-right">Qtd vendida</th>
                        <th class="px-4 py-2 text-right">Ação</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($productsWithoutRecipe->sortByDesc('qty') as $row)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $row['name'] }}</td>
                            <td class="px-4 py-3 text-sm font-mono text-right text-neutral-600 dark:text-neutral-300">{{ $row['qty'] }}</td>
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route('admin.products.recipe', $row['id']) }}" wire:navigate
                                    class="text-xs text-blue-600 hover:underline dark:text-blue-400">
                                    Cadastrar ficha →
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- Avulsos de marketplace --}}
    @if ($avulsos->isNotEmpty())
        <div class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
            <div class="px-4 py-3 border-b dark:border-zinc-700">
                <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Avulsos de marketplace</h2>
                <p class="text-xs text-neutral-400 mt-0.5">Itens sem vínculo com produto do sistema. Disponível para vínculo em versão futura.</p>
            </div>
            <table class="min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2 text-left">Nome externo</th>
                        <th class="px-4 py-2 text-right">Qtd vendida</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($avulsos as $av)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td class="px-4 py-3 text-sm text-neutral-600 dark:text-neutral-300">{{ $av->name }}</td>
                            <td class="px-4 py-3 text-sm font-mono text-right text-neutral-600 dark:text-neutral-300">{{ (int) $av->total_qty }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

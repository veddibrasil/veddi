<div class="space-y-4">
    <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Cobertura de ficha técnica</h1>
    <p class="text-sm text-neutral-500 dark:text-neutral-400">
        Produtos vendidos no período sem ficha técnica cadastrada. Adicione as fichas para calcular o consumo de insumos.
    </p>

    @if (session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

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
                <p class="text-xs text-neutral-400 mt-0.5">Itens sem produto vinculado no sistema. Clique em "Vincular" para baixar insumo nas próximas vendas.</p>
            </div>
            <table class="min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2 text-left">Canal</th>
                        <th class="px-4 py-2 text-left">Nome externo</th>
                        <th class="px-4 py-2 text-right">Qtd vendida</th>
                        <th class="px-4 py-2 text-right">Insumo</th>
                        <th class="px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($avulsos as $av)
                        @php
                            $linkKey = $av->channel.'|'.strtolower(trim($av->external_name));
                            $link = $existingLinks->get($linkKey);
                        @endphp
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td class="px-4 py-3 text-xs font-mono text-neutral-500 dark:text-neutral-400">{{ $av->channel }}</td>
                            <td class="px-4 py-3 text-sm text-neutral-600 dark:text-neutral-300">{{ $av->external_name }}</td>
                            <td class="px-4 py-3 text-sm font-mono text-right text-neutral-600 dark:text-neutral-300">{{ (int) $av->total_qty }}</td>
                            <td class="px-4 py-3 text-sm text-right">
                                @if ($link)
                                    <span class="text-green-600 dark:text-green-400 font-medium">
                                        {{ $link->stockItem->name ?? '—' }}
                                        <span class="text-neutral-400 font-normal">(× {{ number_format((float) $link->quantity_per_unit, 3) }})</span>
                                    </span>
                                @else
                                    <span class="text-neutral-400 text-xs">sem vínculo</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                @if ($link)
                                    <flux:button size="xs" variant="ghost" class="text-red-500"
                                        wire:click="removeLink('{{ $av->channel }}', '{{ addslashes($av->external_name) }}')"
                                        wire:confirm="Remover vínculo?">
                                        Remover
                                    </flux:button>
                                @else
                                    <flux:button size="xs" variant="ghost"
                                        wire:click="openLinkModal('{{ $av->channel }}', '{{ addslashes($av->external_name) }}')">
                                        Vincular
                                    </flux:button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- Modal: vincular avulso a item de estoque --}}
    <flux:modal wire:model="showLinkModal" class="max-w-md">
        <div class="p-5 space-y-4">
            <h2 class="font-semibold text-neutral-800 dark:text-neutral-100">Vincular item avulso</h2>
            <p class="text-sm text-neutral-500 dark:text-neutral-400">
                Canal: <strong>{{ $linkChannel }}</strong><br>
                Nome externo: <strong>{{ $linkExternalName }}</strong>
            </p>

            <div>
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Item de estoque *</label>
                <flux:select wire:model="linkStockItemId">
                    <flux:select.option value="">Selecione...</flux:select.option>
                    @foreach ($stockItems as $si)
                        <flux:select.option value="{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div>
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Quantidade de insumo por unidade vendida *</label>
                <flux:input type="number" step="0.001" min="0.001" wire:model="linkQty" />
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <flux:button variant="ghost" wire:click="$set('showLinkModal', false)">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="saveLink">Salvar</flux:button>
            </div>
        </div>
    </flux:modal>
</div>

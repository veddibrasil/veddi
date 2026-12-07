<div class="space-y-4">
    <x-admin.stock-nav current="coverage" />

    <div>
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Cobertura de ficha técnica</h1>
        <p class="text-sm text-neutral-500 dark:text-neutral-400 mt-1">
            Produtos vendidos no período sem ficha técnica cadastrada. Adicione as fichas para calcular o consumo de insumos.
        </p>
    </div>

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if (! $stockModuleEnabled)
        <div class="bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-200">
            O módulo de estoque de insumos está desligado. Ative para editar fichas técnicas nos produtos.
            @if ($isCompanyAdmin)
                <a href="{{ route('admin.stock.settings') }}" wire:navigate class="font-medium underline ml-1">Ir para Ajustes →</a>
            @endif
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="coverage-filters-title">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 id="coverage-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar período</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $noRecipe }} de {{ $totalSold }} {{ $totalSold === 1 ? 'produto vendido' : 'produtos vendidos' }} sem ficha
                </p>
            </div>
            @if ($hasFilters)
                <flux:button wire:click="resetFilters" variant="ghost" size="sm" icon="x-mark">
                    Limpar filtros
                </flux:button>
            @endif
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <flux:input wire:model.live="dateFrom" type="date" label="De" />
            <flux:input wire:model.live="dateTo" type="date" label="Até" />
            <flux:select wire:model.live="branchFilter" label="Filial">
                <flux:select.option value="">Todas as filiais</flux:select.option>
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </section>

    {{-- Resumo --}}
    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
        <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
            <span class="text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Produtos vendidos</span>
            <p class="text-2xl font-bold text-neutral-800 dark:text-neutral-100 mt-1">{{ $totalSold }}</p>
        </div>
        <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
            <span class="text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Sem ficha</span>
            <p class="text-2xl font-bold mt-1 {{ $noRecipe > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">{{ $noRecipe }}</p>
        </div>
    </div>

    {{-- Produtos sem ficha --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        <div class="px-4 py-3 border-b dark:border-zinc-700">
            <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Produtos sem ficha técnica</h2>
        </div>
        @if ($productsWithoutRecipe->isEmpty())
            <p class="text-center py-10 text-sm text-neutral-400 dark:text-neutral-500">Todos os produtos vendidos têm ficha técnica. ✓</p>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2.5 text-left">Produto</th>
                        <th class="px-4 py-2.5 text-right">Qtd vendida</th>
                        <th class="px-4 py-2.5 text-right">Ação</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($productsWithoutRecipe->sortByDesc('qty') as $row)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Produto" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $row['name'] }}</td>
                            <td data-label="Qtd vendida" class="px-4 py-3 text-sm font-mono text-right text-neutral-600 dark:text-neutral-300">{{ $row['qty'] }}</td>
                            <td class="px-4 py-3 text-right">
                                @if ($canOpenRecipe)
                                    <a href="{{ route('admin.products.recipe', $row['id']) }}" wire:navigate
                                        class="text-xs font-medium text-amber-600 hover:underline dark:text-amber-400">
                                        Cadastrar ficha →
                                    </a>
                                @else
                                    <span class="text-xs text-neutral-400">Ative o estoque nos Ajustes</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- Avulsos de marketplace --}}
    @if ($avulsos->isNotEmpty())
        <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
            <div class="px-4 py-3 border-b dark:border-zinc-700">
                <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Avulsos de marketplace</h2>
                <p class="text-xs text-neutral-400 mt-0.5">Itens sem produto vinculado no sistema. Clique em "Vincular" para baixar insumo nas próximas vendas.</p>
            </div>
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2.5 text-left">Canal</th>
                        <th class="px-4 py-2.5 text-left">Nome externo</th>
                        <th class="px-4 py-2.5 text-right">Qtd vendida</th>
                        <th class="px-4 py-2.5 text-right">Insumo</th>
                        <th class="px-4 py-2.5 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($avulsos as $av)
                        @php
                            $linkKey = $av->channel.'|'.strtolower(trim($av->external_name));
                            $link = $existingLinks->get($linkKey);
                        @endphp
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Canal" class="px-4 py-3 text-xs font-mono text-neutral-500 dark:text-neutral-400">{{ $av->channel }}</td>
                            <td data-label="Nome externo" class="px-4 py-3 text-sm text-neutral-600 dark:text-neutral-300">{{ $av->external_name }}</td>
                            <td data-label="Qtd vendida" class="px-4 py-3 text-sm font-mono text-right text-neutral-600 dark:text-neutral-300">{{ (int) $av->total_qty }}</td>
                            <td data-label="Insumo" class="px-4 py-3 text-sm text-right">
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
                                @if ($canManageLinks)
                                    @if ($link)
                                        <flux:button size="xs" variant="ghost" class="!text-red-600 dark:!text-red-400"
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
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- Modal: vincular avulso a item de estoque --}}
    <flux:modal wire:model.self="showLinkModal" class="w-full max-w-md">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Vincular item avulso</flux:heading>
                <flux:subheading class="mt-1">
                    Canal: <strong>{{ $linkChannel }}</strong> · Nome externo: <strong>{{ $linkExternalName }}</strong>
                </flux:subheading>
            </div>

            <div class="space-y-4">
                <flux:select wire:model="linkStockItemId" label="Item de estoque *">
                    <flux:select.option value="">Selecione...</flux:select.option>
                    @foreach ($stockItems as $si)
                        <flux:select.option value="{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input type="number" step="0.001" min="0.001" wire:model="linkQty" label="Quantidade de insumo por unidade vendida *" />
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="$set('showLinkModal', false)">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="saveLink" wire:loading.attr="disabled" wire:target="saveLink">
                    <span wire:loading.remove wire:target="saveLink">Salvar</span>
                    <span wire:loading wire:target="saveLink">Salvando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>

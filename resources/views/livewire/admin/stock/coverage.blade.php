<div class="space-y-4">

    <x-admin.page-header title="Fichas pendentes" description="Produtos vendidos no período sem ficha técnica cadastrada. Adicione as fichas para calcular o consumo de insumos." />

    <x-admin.stock-nav current="coverage" />

    @if (session('status'))
        <x-admin.alert variant="success">{{ session('status') }}</x-admin.alert>
    @endif

    @if ($showReconcilePrompt && $canManageLinks)
        <div role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-brand-200 bg-brand-50/70 px-4 py-3 text-sm text-brand-900 dark:border-brand-800 dark:bg-brand-950/30 dark:text-brand-200">
            <span>Quer recalcular o consumo dos pedidos recentes (últimas 48h) com este vínculo?</span>
            <div class="flex items-center gap-2">
                <flux:button size="sm" variant="primary" icon="arrow-path" wire:click="reconcileRecentOrders" wire:loading.attr="disabled" wire:target="reconcileRecentOrders">
                    <span wire:loading.remove wire:target="reconcileRecentOrders">Reconciliar pedidos recentes (48h)</span>
                    <span wire:loading wire:target="reconcileRecentOrders">Reconciliando...</span>
                </flux:button>
                <flux:button size="sm" variant="ghost" wire:click="$set('showReconcilePrompt', false)">Agora não</flux:button>
            </div>
        </div>
    @endif

    @if (! $stockModuleEnabled)
        <div class="bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-200">
            O módulo de estoque de insumos está desligado. Ative para editar fichas técnicas nos produtos.
            @if ($isCompanyAdmin)
                <a href="{{ route('admin.stock.settings') }}" wire:navigate class="font-semibold hover:underline ml-1">Ir para Ajustes →</a>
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
    <div class="grid grid-cols-2 gap-3 max-w-2xl">
        <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
            <span class="text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Produtos vendidos</span>
            <p class="text-2xl font-bold text-neutral-800 dark:text-neutral-100 mt-1">{{ $totalSold }}</p>
        </div>
        <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
            <span class="text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Sem ficha</span>
            <p class="text-2xl font-bold mt-1 {{ $noRecipe > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-700 dark:text-green-400' }}">{{ $noRecipe }}</p>
        </div>
    </div>

    {{-- Produtos sem ficha --}}
    <div wire:loading.class="opacity-60 transition-opacity" wire:target="dateFrom,dateTo,branchFilter,resetFilters" class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        <div class="px-4 py-3 border-b dark:border-zinc-700">
            <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Produtos sem ficha técnica</h2>
        </div>
        @if ($productsWithoutRecipe->isEmpty())
            <p class="text-center py-10 text-sm text-neutral-600 dark:text-neutral-400">Todos os produtos vendidos têm ficha técnica. ✓</p>
        @else
            <div class="overflow-x-auto">
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th scope="col" class="px-4 py-2.5 text-left">Produto</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Qtd vendida</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Ação</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($productsWithoutRecipe->sortByDesc('qty') as $row)
                        <tr wire:key="no-recipe-{{ $row['id'] }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Produto" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $row['name'] }}</td>
                            <td data-label="Qtd vendida" class="px-4 py-3 text-sm font-mono text-right text-neutral-600 dark:text-neutral-300">{{ $row['qty'] }}</td>
                            <td class="px-4 py-3 text-right">
                                @if ($canOpenRecipe)
                                    <a href="{{ route('admin.products.recipe', $setupStep !== null ? [$row['id'], ...array_filter(['origem' => 'guia', 'passo' => $setupStep, 'filial' => $setupBranchId, 'sub' => $setupTab])] : [$row['id'], 'from' => 'coverage']) }}" @if ($setupStep === null) wire:navigate @endif
                                        class="tap inline-flex min-h-9 max-sm:min-h-11 items-center text-xs font-medium text-brand-600 hover:underline dark:text-brand-400">
                                        Cadastrar ficha →
                                    </a>
                                @else
                                    <span class="text-xs text-neutral-500 dark:text-neutral-400">Ative o estoque nos Ajustes</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </div>

    {{-- Avulsos de marketplace --}}
    @if ($avulsos->isNotEmpty())
        <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
            <div class="px-4 py-3 border-b dark:border-zinc-700">
                <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Avulsos de marketplace</h2>
                <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-0.5">Itens sem produto vinculado no sistema. Clique em "Vincular" para baixar insumo nas próximas vendas.</p>
            </div>
            <div class="overflow-x-auto">
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th scope="col" class="px-4 py-2.5 text-left">Canal</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Nome externo</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Qtd vendida</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Insumo</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($avulsos as $av)
                        @php
                            $linkKey = $av->channel.'|'.mb_strtolower(trim($av->external_name));
                            $link = $existingLinks->get($linkKey);
                            $channelLabel = match (strtolower((string) $av->channel)) {
                                'ifood' => 'iFood',
                                '99food' => '99Food',
                                'keeta' => 'Keeta',
                                default => ucfirst((string) $av->channel),
                            };
                        @endphp
                        <tr wire:key="avulso-{{ md5($linkKey) }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Canal" class="px-4 py-3 text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ $channelLabel }}</td>
                            <td data-label="Nome externo" class="px-4 py-3 text-sm text-neutral-600 dark:text-neutral-300">{{ $av->external_name }}</td>
                            <td data-label="Qtd vendida" class="px-4 py-3 text-sm font-mono text-right text-neutral-600 dark:text-neutral-300">{{ (int) $av->total_qty }}</td>
                            <td data-label="Insumo" class="px-4 py-3 text-sm text-right">
                                @if ($link)
                                    <span class="text-green-700 dark:text-green-400 font-medium">
                                        {{ $link->stockItem->name ?? '—' }}
                                        <span class="text-neutral-600 dark:text-neutral-400 font-normal">(× {{ number_format((float) $link->quantity_per_unit, 3) }})</span>
                                    </span>
                                @else
                                    <span class="text-neutral-500 dark:text-neutral-400 text-xs">sem vínculo</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                @if ($canManageLinks)
                                    @if ($link)
                                        <flux:button size="xs" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                            wire:click="removeLink('{{ $av->channel }}', '{{ addslashes($av->external_name) }}')"
                                            wire:loading.attr="disabled"
                                            wire:target="removeLink"
                                            wire:confirm="O vínculo entre este item externo e o insumo será removido."
                                            data-confirm-title="Remover vínculo?"
                                            data-confirm-action="Remover"
                                            data-confirm-variant="danger">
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
        </div>
    @endif

    {{-- Modal: vincular avulso a item de estoque --}}
    <flux:modal wire:model.self="showLinkModal" class="w-full max-w-md">
        <div x-enter-next="$wire.saveLink()" class="space-y-5">
            <div>
                <flux:heading size="lg">Vincular item avulso</flux:heading>
                <flux:subheading class="mt-1">
                    Canal: <strong>{{ $linkChannel }}</strong> · Nome externo: <strong>{{ $linkExternalName }}</strong>
                </flux:subheading>
            </div>

            <div class="space-y-4">
                <div>
                    <div class="flex items-center justify-between gap-2 mb-1.5">
                        <label for="coverage-stock-item-select" class="text-sm font-medium text-neutral-800 dark:text-neutral-200">Item de estoque *</label>
                        <button
                            type="button"
                            wire:click="toggleInlineItemForm"
                            class="text-xs font-medium text-brand-600 hover:text-brand-700 hover:underline dark:text-brand-400"
                        >
                            {{ $showInlineItemForm ? 'Fechar cadastro rápido' : 'Novo insumo' }}
                        </button>
                    </div>
                    <flux:select id="coverage-stock-item-select" aria-label="Item de estoque" wire:model="linkStockItemId">
                        <flux:select.option value="">Selecione...</flux:select.option>
                        @foreach ($stockItems as $si)
                            <flux:select.option value="{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</flux:select.option>
                        @endforeach
                    </flux:select>
                    @error('linkStockItemId') <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p> @enderror

                    @if ($showInlineItemForm)
                        <div x-reveal x-enter-next="$wire.saveInlineItem()" class="mt-2.5 rounded-xl border border-amber-200 bg-amber-50/50 dark:bg-zinc-900/50 dark:border-amber-800/50 p-3 space-y-2.5">
                            <p class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Cadastrar insumo rápido</p>
                            <div class="space-y-2">
                                <div>
                                    <flux:input size="sm" aria-label="Nome do insumo" wire:model="quickItemName" placeholder="Nome do insumo *" />
                                    @error('quickItemName') <p class="text-[11px] text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                </div>
                                <div class="grid grid-cols-2 gap-2">
                                    <flux:select size="sm" wire:model="quickItemKind" aria-label="Tipo">
                                        <flux:select.option value="ingredient">Ingrediente</flux:select.option>
                                        <flux:select.option value="packaging">Embalagem</flux:select.option>
                                        <flux:select.option value="cleaning">Limpeza</flux:select.option>
                                        <flux:select.option value="disposable">Descartável</flux:select.option>
                                        <flux:select.option value="other">Outro</flux:select.option>
                                    </flux:select>
                                    <flux:select size="sm" wire:model="quickItemUnit" aria-label="Unidade">
                                        <flux:select.option value="un">un</flux:select.option>
                                        <flux:select.option value="g">g</flux:select.option>
                                        <flux:select.option value="ml">ml</flux:select.option>
                                    </flux:select>
                                </div>
                            </div>
                            <div class="flex justify-end gap-2">
                                <flux:button type="button" size="xs" variant="ghost" wire:click="toggleInlineItemForm">Cancelar</flux:button>
                                <flux:button type="button" size="xs" variant="primary" wire:click="saveInlineItem" wire:loading.attr="disabled" wire:target="saveInlineItem">
                                    Salvar insumo
                                </flux:button>
                            </div>
                        </div>
                    @endif
                </div>

                <flux:input type="number" step="0.001" min="0.001" wire:model="linkQty" label="Quantidade de insumo por unidade vendida *" />
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="$set('showLinkModal', false)">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="saveLink" wire:loading.attr="disabled" wire:target="saveLink">
                    <span wire:loading.remove wire:target="saveLink">Salvar vínculo</span>
                    <span wire:loading wire:target="saveLink">Salvando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>

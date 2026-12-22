<div class="space-y-4">
    <x-admin.page-header
        :back-route="$from === 'coverage' ? route('admin.stock.coverage') : route('admin.products.edit', $product)"
        :back-label="$from === 'coverage' ? 'Voltar para Fichas pendentes' : 'Voltar para o produto'"
        title="Ficha técnica"
        :description="'Insumos que cada venda de '.$product->name.' consome do estoque.'"
    >
        <x-slot:actions>
            @if ($nextPendingProduct)
                <flux:button variant="outline" icon-trailing="arrow-right" wire:click="quickAddLineAndNextPending" wire:loading.attr="disabled" wire:target="quickAddLineAndNextPending">
                    Salvar e ir para o próximo sem ficha
                </flux:button>
            @endif
            <flux:button variant="ghost" icon="clipboard-document-check" :href="route('admin.stock.coverage')" wire:navigate>
                Fichas pendentes
            </flux:button>
            <flux:button variant="ghost" icon="document-duplicate"
                x-on:click="$flux.modal('copy-recipe').show()">
                Copiar ficha
            </flux:button>
            @if ($lines->isNotEmpty())
                <flux:button variant="ghost" icon="squares-plus"
                    x-on:click="$flux.modal('batch-copy-recipe').show()">
                    Aplicar em lote
                </flux:button>
            @endif
            <flux:button variant="ghost" icon="plus" wire:click="openCreate">
                Adicionar linha
            </flux:button>
        </x-slot:actions>
    </x-admin.page-header>

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Resumo de custo --}}
    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap items-center gap-6">
            <div>
                <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase">Preço de venda</span>
                <p class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($product->price, 2, ',', '.') }}</p>
            </div>
            <div>
                <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase">Custo estimado</span>
                <p class="text-lg font-semibold {{ $hasCost && $totalCost > $product->price ? 'text-red-600 dark:text-red-400' : 'text-neutral-800 dark:text-neutral-100' }}">
                    {{ $hasCost ? 'R$ '.number_format($totalCost, 2, ',', '.') : 'Sem custo' }}
                </p>
            </div>
            @if ($hasCost && $totalCost > $product->price)
                <div class="bg-red-50 border border-red-200 text-red-700 px-3 py-1.5 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
                    ⚠ Custo maior que o preço de venda — verifique as quantidades.
                </div>
            @endif
            @if (! $hasCost && $lines->isNotEmpty())
                <span class="text-xs text-neutral-600 dark:text-neutral-400">Sem custo médio cadastrado nas filiais.</span>
            @endif
            @if ($branches->count() > 1)
                <div class="ml-auto min-w-[180px]">
                    <flux:select wire:model.live="costBranchId" size="sm" aria-label="Filial para cálculo de custo">
                        @foreach ($branches as $b)
                            <flux:select.option value="{{ $b->id }}">Custo: {{ $b->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif
        </div>
    </div>

    {{-- Adição rápida inline --}}
    <div
        x-data
        x-on:recipe-quick-added.window="$nextTick(() => $refs.quickItemSelect?.focus())"
        class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700"
    >
        <form wire:submit.prevent="quickAddLine" x-enter-next class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
            <div class="sm:col-span-5">
                <div class="flex items-center justify-between gap-2 mb-1">
                    <label for="quick-recipe-item" class="block text-xs font-medium text-neutral-600 dark:text-neutral-300">Adicionar insumo rápido</label>
                    <button
                        type="button"
                        wire:click="openQuickItemModal"
                        class="inline-flex min-h-8 items-center text-xs font-medium text-brand-600 hover:text-brand-700 hover:underline dark:text-brand-400"
                    >
                        Novo insumo
                    </button>
                </div>
                <flux:select id="quick-recipe-item" x-ref="quickItemSelect" wire:model="quick_stock_item_id" aria-label="Adicionar insumo rápido">
                    <flux:select.option value="">Selecione um insumo...</flux:select.option>
                    @foreach ($stockItems as $si)
                        <flux:select.option value="{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</flux:select.option>
                    @endforeach
                </flux:select>
                @error('quick_stock_item_id') <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p> @enderror
            </div>
            <div class="sm:col-span-3">
                <flux:input wire:model="quick_quantity" label="Quantidade" type="number" step="0.001" min="0.001" placeholder="Ex: 150" />
            </div>
            <div class="sm:col-span-2">
                <flux:select wire:model="quick_context" label="Contexto">
                    <flux:select.option value="always">Sempre</flux:select.option>
                    <flux:select.option value="to_go">Viagem</flux:select.option>
                    <flux:select.option value="dine_in">Salão</flux:select.option>
                </flux:select>
            </div>
            <div class="sm:col-span-2">
                <flux:button type="submit" variant="primary" class="w-full" icon="plus" wire:loading.attr="disabled" wire:target="quickAddLine">
                    Adicionar
                </flux:button>
            </div>
        </form>
    </div>

    {{-- Tabela de linhas --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($lines->isEmpty())
            <div class="text-center py-16 text-neutral-500 dark:text-neutral-400">
                <p class="text-sm">Nenhuma linha na ficha técnica.</p>
                <p class="text-xs mt-1">Adicione os insumos que compõem este produto.</p>
            </div>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th scope="col" class="px-4 py-2.5 text-left">Insumo</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Quantidade</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Contexto</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Adicional</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($lines as $line)
                        <tr wire:key="recipe-line-{{ $line->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Insumo" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">
                                {{ $line->stockItem?->name ?? '—' }}
                            </td>
                            <td data-label="Quantidade" class="px-4 py-3 text-sm font-mono text-neutral-600 dark:text-neutral-300">
                                {{ $line->quantity }} {{ $line->stockItem?->unit }}
                            </td>
                            <td data-label="Contexto" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $contexts[$line->context] ?? $line->context }}
                            </td>
                            <td data-label="Adicional" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $line->productOption?->name ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <div class="flex items-center justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" wire:click="editLine({{ $line->id }})">
                                        Editar
                                    </flux:button>
                                    <flux:button size="sm" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                        wire:click="removeLine({{ $line->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="removeLine({{ $line->id }})"
                                        wire:confirm="Este insumo será removido da ficha técnica do produto."
                                        data-confirm-title="Remover linha da ficha?"
                                        data-confirm-action="Remover"
                                        data-confirm-variant="danger">
                                        Remover
                                    </flux:button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- Modal: linha da ficha --}}
    <flux:modal name="line-form" class="w-full max-w-md">
        <div x-enter-next="$wire.saveLine()" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingLineId ? 'Editar linha' : 'Nova linha' }}</flux:heading>
                <flux:subheading class="mt-1">Defina quanto deste insumo é consumido por unidade vendida.</flux:subheading>
            </div>

            <div class="space-y-4">
                <div>
                    <div class="flex items-center justify-between gap-2 mb-1.5">
                        <label for="recipe-line-item" class="text-sm font-medium text-neutral-800 dark:text-neutral-200">Insumo *</label>
                        <button
                            type="button"
                            wire:click="openQuickItemModal"
                            class="inline-flex min-h-8 items-center text-xs font-medium text-brand-600 hover:text-brand-700 hover:underline dark:text-brand-400"
                        >
                            Novo insumo
                        </button>
                    </div>
                    <flux:select id="recipe-line-item" aria-label="Insumo" wire:model="form_stock_item_id">
                        <flux:select.option value="">— Selecione —</flux:select.option>
                        @foreach ($stockItems as $item)
                            <flux:select.option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</flux:select.option>
                        @endforeach
                    </flux:select>
                    @error('form_stock_item_id') <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p> @enderror
                </div>

                <flux:input wire:model="form_quantity" label="Quantidade *" type="number" step="0.001" min="0.001" />

                <flux:select wire:model="form_context" label="Contexto *">
                    <flux:select.option value="always">Sempre</flux:select.option>
                    <flux:select.option value="to_go">Viagem</flux:select.option>
                    <flux:select.option value="dine_in">Salão</flux:select.option>
                </flux:select>

                @if ($productOptions->isNotEmpty())
                    <flux:select wire:model="form_product_option_id" label="Adicional (opcional)">
                        <flux:select.option value="">— Nenhum (linha do produto) —</flux:select.option>
                        @foreach ($productOptions as $opt)
                            <flux:select.option value="{{ $opt->id }}">{{ $opt->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="saveLine" wire:loading.attr="disabled" wire:target="saveLine">
                    <span wire:loading.remove wire:target="saveLine">Salvar insumo</span>
                    <span wire:loading wire:target="saveLine">Salvando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Modal: copiar ficha --}}
    <flux:modal name="copy-recipe" class="w-full max-w-md">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Copiar ficha de outro produto</flux:heading>
                <flux:subheading class="mt-1">As linhas atuais serão substituídas pelas do produto selecionado.</flux:subheading>
            </div>

            <flux:input wire:model.live.debounce.300ms="copySearch" label="Buscar produto" placeholder="Digite o nome..." icon="magnifying-glass" clearable />

            @error('copyFromProductId')
                <p role="alert" class="text-xs text-red-500">{{ $message }}</p>
            @enderror

            @if ($copyProducts->isNotEmpty())
                <ul class="border rounded-xl divide-y dark:border-zinc-700 dark:divide-zinc-700 max-h-60 overflow-y-auto">
                    @foreach ($copyProducts as $p)
                        <li wire:key="copy-product-{{ $p->id }}" class="px-3 py-2 flex items-center justify-between hover:bg-neutral-50 dark:hover:bg-zinc-700">
                            <span class="text-sm text-neutral-800 dark:text-neutral-100">{{ $p->name }}</span>
                            <flux:button size="sm" variant="ghost"
                                wire:click="$set('copyFromProductId', {{ $p->id }}); copyFromProduct()"
                                wire:loading.attr="disabled"
                                wire:target="copyFromProduct"
                                wire:confirm="Substituir todas as linhas atuais desta ficha técnica pelas de “{{ $p->name }}”?"
                                data-confirm-title="Substituir ficha técnica?"
                                data-confirm-action="Substituir"
                                data-confirm-variant="warning">
                                Copiar
                            </flux:button>
                        </li>
                    @endforeach
                </ul>
            @elseif ($copySearch)
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum produto encontrado.</p>
            @endif

            <div class="flex justify-end pt-2 border-t dark:border-zinc-700">
                <flux:modal.close>
                    <flux:button variant="ghost">Fechar</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>

    {{-- Modal: aplicar cópia em lote --}}
    <flux:modal name="batch-copy-recipe" class="w-full max-w-md">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">Aplicar ficha em lote</flux:heading>
                <flux:subheading class="mt-1">
                    Copia as linhas desta ficha para os produtos marcados (substituindo a ficha atual deles).
                </flux:subheading>
            </div>

            <flux:input wire:model.live.debounce.300ms="batchSearch" label="Filtrar produtos" placeholder="Ex: Pizza..." icon="magnifying-glass" clearable />
            @error('batchTargetProductIds') <p role="alert" class="text-xs text-red-500">{{ $message }}</p> @enderror

            <div class="max-h-64 overflow-y-auto border rounded-xl divide-y dark:border-zinc-700 dark:divide-zinc-700">
                @forelse ($batchProducts as $bp)
                    <label wire:key="batch-product-{{ $bp->id }}" class="flex items-center gap-2.5 px-3 py-2 text-sm text-neutral-800 dark:text-neutral-100 hover:bg-neutral-50 dark:hover:bg-zinc-700/40 cursor-pointer">
                        <input type="checkbox" wire:model.live="batchTargetProductIds" value="{{ $bp->id }}" class="rounded border-neutral-300 text-brand-600 focus:ring-brand-500" />
                        <span>{{ $bp->name }}</span>
                    </label>
                @empty
                    <p class="px-3 py-4 text-center text-xs text-neutral-500 dark:text-neutral-400">Nenhum produto disponível.</p>
                @endforelse
            </div>

            <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="applyBatchCopy"
                    :disabled="empty($batchTargetProductIds)"
                    wire:confirm="Substituir a ficha técnica de {{ count($batchTargetProductIds) }} produto(s) selecionado(s)?"
                    data-confirm-title="Aplicar ficha em lote?"
                    data-confirm-action="Aplicar ficha"
                    data-confirm-variant="warning"
                    wire:loading.attr="disabled" wire:target="applyBatchCopy">
                    <span wire:loading.remove wire:target="applyBatchCopy">
                        {{ count($batchTargetProductIds) > 0 ? 'Aplicar em '.count($batchTargetProductIds).' produto(s)' : 'Aplicar ficha' }}
                    </span>
                    <span wire:loading wire:target="applyBatchCopy">Aplicando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Micro-modal: cadastrar insumo rápido sem sair da ficha técnica --}}
    <flux:modal wire:model.self="showQuickItemModal" class="w-full max-w-md">
        <div x-enter-next="$wire.saveQuickItem()" class="space-y-4">
            <div>
                <flux:heading size="lg">Novo insumo rápido</flux:heading>
                <flux:subheading class="mt-1">O insumo será criado e selecionado automaticamente para esta ficha técnica.</flux:subheading>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="sm:col-span-2">
                    <flux:input wire:model="quickItemName" label="Nome *" placeholder="Ex: Queijo cheddar" />
                </div>
                <flux:select wire:model="quickItemKind" label="Tipo *">
                    <flux:select.option value="ingredient">Ingrediente</flux:select.option>
                    <flux:select.option value="packaging">Embalagem</flux:select.option>
                    <flux:select.option value="cleaning">Limpeza</flux:select.option>
                    <flux:select.option value="disposable">Descartável</flux:select.option>
                    <flux:select.option value="other">Outro</flux:select.option>
                </flux:select>
                <flux:select wire:model="quickItemUnit" label="Unidade base *">
                    <flux:select.option value="g">g (gramas)</flux:select.option>
                    <flux:select.option value="ml">ml (mililitros)</flux:select.option>
                    <flux:select.option value="un">un (unidade)</flux:select.option>
                </flux:select>
            </div>

            <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="$set('showQuickItemModal', false)">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="saveQuickItem" wire:loading.attr="disabled" wire:target="saveQuickItem">
                    Criar e selecionar
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>

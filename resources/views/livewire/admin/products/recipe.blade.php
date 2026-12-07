<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <div class="flex flex-wrap items-center gap-2 text-sm text-neutral-500 dark:text-neutral-400 mb-1">
                <a href="{{ route('admin.products.index') }}" wire:navigate class="hover:underline">Produtos</a>
                <span>/</span>
                <a href="{{ route('admin.products.edit', $product) }}" wire:navigate class="hover:underline">{{ $product->name }}</a>
                <span>/</span>
                <span>Ficha técnica</span>
            </div>
            <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Ficha técnica</h1>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <flux:button size="sm" variant="ghost" icon="clipboard-document-check" :href="route('admin.stock.coverage')" wire:navigate>
                Cobertura
            </flux:button>
            <flux:button size="sm" variant="ghost" icon="document-duplicate"
                x-on:click="$flux.modal('copy-recipe').show()">
                Copiar ficha
            </flux:button>
            <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreate">
                Adicionar linha
            </flux:button>
        </div>
    </div>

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
                <span class="text-xs text-neutral-400">Sem custo médio cadastrado nas filiais.</span>
            @endif
        </div>
    </div>

    {{-- Tabela de linhas --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($lines->isEmpty())
            <div class="text-center py-16 text-neutral-400 dark:text-neutral-500">
                <p class="text-sm">Nenhuma linha na ficha técnica.</p>
                <p class="text-xs mt-1">Adicione os insumos que compõem este produto.</p>
            </div>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2.5 text-left">Insumo</th>
                        <th class="px-4 py-2.5 text-left">Quantidade</th>
                        <th class="px-4 py-2.5 text-left">Contexto</th>
                        <th class="px-4 py-2.5 text-left">Adicional</th>
                        <th class="px-4 py-2.5 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($lines as $line)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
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
                                        wire:confirm="Remover esta linha da ficha?">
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
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingLineId ? 'Editar linha' : 'Nova linha' }}</flux:heading>
                <flux:subheading class="mt-1">Defina quanto deste insumo é consumido por unidade vendida.</flux:subheading>
            </div>

            <div class="space-y-4">
                <flux:select wire:model="form_stock_item_id" label="Insumo *">
                    <flux:select.option value="">— Selecione —</flux:select.option>
                    @foreach ($stockItems as $item)
                        <flux:select.option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</flux:select.option>
                    @endforeach
                </flux:select>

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
                    <span wire:loading.remove wire:target="saveLine">Salvar</span>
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
                        <li class="px-3 py-2 flex items-center justify-between hover:bg-neutral-50 dark:hover:bg-zinc-700">
                            <span class="text-sm text-neutral-800 dark:text-neutral-100">{{ $p->name }}</span>
                            <flux:button size="sm" variant="ghost"
                                wire:click="$set('copyFromProductId', {{ $p->id }}); copyFromProduct()">
                                Copiar
                            </flux:button>
                        </li>
                    @endforeach
                </ul>
            @elseif ($copySearch)
                <p class="text-sm text-neutral-400">Nenhum produto encontrado.</p>
            @endif

            <div class="flex justify-end pt-2 border-t dark:border-zinc-700">
                <flux:modal.close>
                    <flux:button variant="ghost">Fechar</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>
</div>

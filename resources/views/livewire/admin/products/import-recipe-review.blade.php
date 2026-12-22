@php
    $fieldClass = 'mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-sm font-normal text-zinc-900 shadow-xs placeholder:text-zinc-500 focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none dark:border-zinc-600 dark:bg-zinc-800 dark:text-white dark:placeholder:text-zinc-400 dark:focus:ring-brand-400';
    $checkClass = 'size-5 shrink-0 cursor-pointer rounded border-zinc-300 accent-brand-600 text-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-400';
    $kinds = \App\Services\Catalog\MenuRecipeReview::KINDS;
    $units = \App\Services\Catalog\MenuRecipeReview::UNITS;
    $contexts = \App\Services\Catalog\MenuRecipeReview::CONTEXTS;
@endphp

<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/60">
        <div class="space-y-1">
            <p class="text-sm font-medium">
                {{ $selectedRecipeCount }} de {{ count($recipeRows) }} {{ count($recipeRows) === 1 ? 'produto marcado' : 'produtos marcados' }} para salvar ficha técnica.
            </p>
            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                As quantidades são estimativas da IA. Confira unidades e pesos antes de confirmar; o custo médio e o saldo dos insumos continuam zerados até a entrada de estoque.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <flux:button variant="ghost" size="sm" wire:click="markAllRecipes(true)">Marcar todos</flux:button>
            <flux:button variant="ghost" size="sm" wire:click="markAllRecipes(false)">Desmarcar todos</flux:button>
            <flux:button variant="primary" class="max-sm:w-full max-sm:min-h-11"
                wire:click="applyRecipeImport"
                wire:loading.attr="disabled" wire:target="applyRecipeImport"
                :disabled="$selectedRecipeCount === 0">
                <span wire:loading.remove wire:target="applyRecipeImport">Salvar {{ $selectedRecipeCount }} {{ $selectedRecipeCount === 1 ? 'ficha' : 'fichas' }}</span>
                <span wire:loading wire:target="applyRecipeImport">Salvando fichas...</span>
            </flux:button>
        </div>
    </div>

    @foreach ($recipeRows as $pIdx => $productRow)
        @php $pPath = "recipeRows.$pIdx"; @endphp
        <article wire:key="recipe-product-{{ $activeRecipeJob->id }}-{{ $productRow['product_id'] }}"
            class="overflow-hidden rounded-xl border border-zinc-200 bg-white text-sm text-zinc-800 shadow-xs dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100">
            <header class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-200 bg-zinc-50 px-4 py-2.5 dark:border-zinc-700 dark:bg-zinc-800/60">
                <label class="flex min-h-9 cursor-pointer items-center gap-2.5 font-semibold">
                    <input type="checkbox" wire:model.live="{{ $pPath }}.selected" class="{{ $checkClass }}">
                    <span>{{ $productRow['product_name'] }}</span>
                    <span class="rounded-full bg-zinc-200/80 px-2 py-0.5 text-xs font-normal text-zinc-700 dark:bg-zinc-700 dark:text-zinc-200">{{ $productRow['category_name'] }}</span>
                </label>
                <span class="text-xs text-zinc-500 dark:text-zinc-400">
                    {{ count($productRow['lines']) }} {{ count($productRow['lines']) === 1 ? 'insumo' : 'insumos' }}
                </span>
            </header>

            <div class="space-y-3 p-4">
                @if (filled($productRow['description']))
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $productRow['description'] }}</p>
                @endif

                @if ($productRow['lines'] === [])
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">Nenhum insumo sugerido (ex.: produto de revenda). Adicione um insumo manualmente ou mantenha desmarcado.</p>
                @else
                    <div class="space-y-2.5">
                        @foreach ($productRow['lines'] as $lIdx => $line)
                            @php
                                $lPath = "{$pPath}.lines.{$lIdx}";
                                $linkedItem = ! empty($line['stock_item_id']) ? ($stockItems[(int) $line['stock_item_id']] ?? null) : null;
                            @endphp
                            <div wire:key="recipe-line-{{ $activeRecipeJob->id }}-{{ $productRow['product_id'] }}-{{ $lIdx }}"
                                class="grid grid-cols-1 items-end gap-2.5 rounded-lg border border-zinc-200 bg-zinc-50/70 p-3 md:grid-cols-12 dark:border-zinc-700 dark:bg-zinc-800/40">
                                <div class="md:col-span-3">
                                    <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-300">
                                        Insumo cadastrado
                                        <select class="{{ $fieldClass }}" wire:model.live="{{ $lPath }}.stock_item_id">
                                            <option value="">+ Criar novo insumo</option>
                                            @foreach ($stockItems as $item)
                                                <option value="{{ $item['id'] }}">{{ $item['name'] }} ({{ $item['unit'] }})</option>
                                            @endforeach
                                        </select>
                                    </label>
                                </div>

                                @if ($linkedItem)
                                    <div class="md:col-span-4">
                                        <div class="flex min-h-10 items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50/70 px-3 py-1.5 text-xs text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">
                                            <span class="font-medium">Existente:</span>
                                            <span class="truncate">{{ $linkedItem['name'] }}</span>
                                            <span class="ml-auto shrink-0 rounded bg-emerald-100 px-1.5 py-0.5 font-mono dark:bg-emerald-900/60">{{ $linkedItem['unit'] }}</span>
                                        </div>
                                    </div>
                                @else
                                    <div class="md:col-span-2">
                                        <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-300">
                                            Nome do novo insumo
                                            <input type="text" maxlength="150" class="{{ $fieldClass }}" placeholder="Ex.: Pão brioche" wire:model="{{ $lPath }}.name">
                                        </label>
                                    </div>
                                    <div class="md:col-span-1">
                                        <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-300">
                                            Unid.
                                            <select class="{{ $fieldClass }}" wire:model="{{ $lPath }}.unit">
                                                @foreach ($units as $unitKey => $unitLabel)
                                                    <option value="{{ $unitKey }}">{{ $unitLabel }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                    </div>
                                    <div class="md:col-span-1">
                                        <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-300">
                                            Tipo
                                            <select class="{{ $fieldClass }}" wire:model="{{ $lPath }}.kind">
                                                @foreach ($kinds as $kindKey => $kindLabel)
                                                    <option value="{{ $kindKey }}">{{ $kindLabel }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                    </div>
                                @endif

                                <div class="md:col-span-2">
                                    <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-300">
                                        Qtd. ({{ $linkedItem['unit'] ?? $line['unit'] }})
                                        <input type="number" inputmode="decimal" min="0.001" step="0.001" class="{{ $fieldClass }} tabular-nums" placeholder="0,000" wire:model="{{ $lPath }}.quantity">
                                    </label>
                                </div>

                                <div class="md:col-span-2">
                                    <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-300">
                                        Contexto
                                        <select class="{{ $fieldClass }}" wire:model="{{ $lPath }}.context">
                                            @foreach ($contexts as $ctxKey => $ctxLabel)
                                                <option value="{{ $ctxKey }}">{{ $ctxLabel }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                </div>

                                <div class="flex justify-end md:col-span-1">
                                    <flux:button type="button" size="sm" variant="ghost" icon="trash" aria-label="Remover insumo" wire:click="removeRecipeLine({{ $pIdx }}, {{ $lIdx }})" />
                                </div>

                                @if (! $linkedItem && ! empty($line['archived_match']))
                                    <p class="text-xs text-amber-800 md:col-span-12 dark:text-amber-300">
                                        Já existe um insumo arquivado com este nome. Restaure-o em Estoque &gt; Itens ou altere o nome para criar outro.
                                    </p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif

                <div>
                    <flux:button type="button" size="sm" variant="ghost" icon="plus" wire:click="addRecipeLine({{ $pIdx }})">Adicionar insumo</flux:button>
                </div>
            </div>
        </article>
    @endforeach
</div>

<div class="space-y-6">
    <x-admin.unsaved-guard :dirty-on="['applyBulkPrice','applyBulkCategory','applyBulkChannel']" :ignore="['categoryFilter','statusFilter','channelFilter','search','selected']" />
    <x-admin.page-header
        title="Edição em massa de produtos"
        description="Ajuste preços, categorias e canais de vários produtos numa única tabela."
        :back-route="route('admin.products.index')"
        back-label="Voltar para Produtos"
    >
        <x-slot:actions>
            @if($changedCount > 0)
                <span class="inline-flex items-center rounded-full bg-brand-100 px-3 py-1 text-xs font-semibold text-brand-800 num dark:bg-brand-900/40 dark:text-brand-200">
                    {{ $changedCount }} produto(s) alterado(s)
                </span>
            @endif
            <x-admin.button wire:click="save" wire:loading.attr="disabled" :disabled="$changedCount === 0">
                Salvar alterações
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.flash-status />

    @if ($setupStep !== null)
        <div class="flex flex-wrap items-center justify-end gap-2">
            @if($changedCount > 0)
                <span class="inline-flex items-center rounded-full bg-brand-100 px-3 py-1 text-xs font-semibold text-brand-800 num dark:bg-brand-900/40 dark:text-brand-200">
                    {{ $changedCount }} produto(s) alterado(s)
                </span>
            @endif
            <x-admin.button wire:click="save" wire:loading.attr="disabled" :disabled="$changedCount === 0">
                Salvar alterações
            </x-admin.button>
        </div>
    @endif

    @if($sharedChangedCount > 0)
        <div role="status" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-100">
            <strong>Atenção:</strong> {{ $sharedChangedCount }} produto(s) alterado(s) são compartilhados entre várias filiais. Alterações de nome, preço, categoria ou canais valem para todas as filiais vinculadas.
        </div>
    @endif

    {{-- Filtros --}}
    <div data-unsaved-ignore>
        <x-admin.filter-card :count="$products->total()" cols="sm:grid-cols-2 lg:grid-cols-4">
            <flux:input wire:model.live.debounce.300ms="search" label="Buscar produto" placeholder="Nome do produto" icon="magnifying-glass" />
            <flux:select wire:model.live="categoryFilter" label="Categoria">
                <option value="">Todas</option>
                @foreach($categories as $category)
                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="channelFilter" label="Canal">
                <option value="">Todos os canais</option>
                <option value="available_in_delivery">Chat</option>
                @if($pdvEnabled)<option value="available_in_pdv">PDV</option>@endif
                @if($ifoodEnabled)
                    <option value="available_in_ifood">iFood</option>
                    <option value="available_in_99food">99Food</option>
                    <option value="available_in_keeta">Keeta</option>
                @endif
                @if($totemEnabled)<option value="available_in_totem">Totem</option>@endif
            </flux:select>
            <flux:select wire:model.live="statusFilter" label="Situação">
                <option value="">Todos</option>
                <option value="active">Somente ativos</option>
                <option value="inactive">Somente inativos</option>
            </flux:select>
        </x-admin.filter-card>
    </div>

    {{-- Ações em lote --}}
    <section data-unsaved-ignore class="space-y-4 rounded-xl border bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-800" aria-label="Ações em lote">
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <span class="font-medium text-neutral-800 dark:text-neutral-100 num">{{ count($selected) }} selecionado(s)</span>
            <div class="flex flex-wrap gap-2">
                <flux:button size="sm" variant="ghost" wire:click="selectAllOnPage">Selecionar página</flux:button>
                <flux:button size="sm" variant="ghost" wire:click="clearSelection">Limpar seleção</flux:button>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_5.5rem_auto] sm:items-end">
                <flux:select wire:model="priceMode" label="Reajuste de preço">
                    <option value="percent_up">Aumentar %</option>
                    <option value="percent_down">Reduzir %</option>
                    <option value="fixed_up">Somar R$</option>
                    <option value="fixed_down">Subtrair R$</option>
                </flux:select>
                <flux:input wire:model="priceAmount" label="Valor" placeholder="10" />
                <x-admin.button variant="outline" wire:click="applyBulkPrice">Aplicar</x-admin.button>
            </div>

            <div class="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                <flux:select wire:model="bulkCategoryId" label="Mover categoria">
                    <option value="">Escolha</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                    @endforeach
                </flux:select>
                <x-admin.button variant="outline" wire:click="applyBulkCategory">Mover</x-admin.button>
            </div>

            <div class="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_6.5rem_auto] sm:items-end">
                <flux:select wire:model="bulkChannel" label="Canal / status">
                    <option value="active">Ativo</option>
                    <option value="available_in_delivery">Delivery (Chat)</option>
                    @if($pdvEnabled)<option value="available_in_pdv">PDV</option>@endif
                    @if($ifoodEnabled)
                        <option value="available_in_ifood">iFood</option>
                        <option value="available_in_99food">99Food</option>
                        <option value="available_in_keeta">Keeta</option>
                    @endif
                    @if($totemEnabled)<option value="available_in_totem">Totem</option>@endif
                </flux:select>
                <flux:select wire:model="bulkChannelValue" label="Definir">
                    <option value="1">Ligado</option>
                    <option value="0">Desligado</option>
                </flux:select>
                <x-admin.button variant="outline" wire:click="applyBulkChannel">Aplicar</x-admin.button>
            </div>
        </div>
        @error('priceAmount') <p role="alert" class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
    </section>

    {{-- Tabela --}}
    <div class="overflow-x-auto rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
        <table class="table-stack table-stack--chips min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
            <thead>
                <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                    <th class="px-3 py-3 w-10"><span class="sr-only">Selecionar</span></th>
                    <th class="px-3 py-3">Produto</th>
                    <th class="px-3 py-3">Categoria</th>
                    <th class="px-3 py-3 text-right">Preço (R$)</th>
                    <th class="px-3 py-3 text-center">Ativo</th>
                    <th class="px-3 py-3 text-center">Chat</th>
                    @if($pdvEnabled)<th class="px-3 py-3 text-center">PDV</th>@endif
                    @if($ifoodEnabled)
                        <th class="px-3 py-3 text-center">iFood</th>
                        <th class="px-3 py-3 text-center">99</th>
                        <th class="px-3 py-3 text-center">Keeta</th>
                    @endif
                    @if($totemEnabled)<th class="px-3 py-3 text-center">Totem</th>@endif
                </tr>
            </thead>
            <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                @forelse($products as $product)
                    @php $id = $product->id; @endphp
                    @continue(! isset($rows[$id]))
                    <tr wire:key="bulk-row-{{ $id }}" class="hover:bg-neutral-50/70 dark:hover:bg-zinc-700/30">
                        <td data-label="Selecionar" class="px-3 py-2" data-unsaved-ignore>
                            <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                <input type="checkbox" value="{{ $id }}" wire:model.live="selected" aria-label="Selecionar {{ $product->name }}" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400 dark:border-zinc-600" />
                            </label>
                        </td>
                        <td data-label="Produto" class="max-sm:col-span-2 px-3 py-2 font-medium text-neutral-800 dark:text-neutral-100">
                            <input type="text" maxlength="255" wire:model.live.debounce.300ms="rows.{{ $id }}.name" aria-label="Nome de {{ $product->name }}" class="w-full min-w-44 rounded-lg border border-neutral-200 bg-white px-2.5 py-2 text-sm text-neutral-800 focus:border-brand-500 focus:outline-none dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100">
                            @error("rows.{$id}.name") <span role="alert" class="mt-1 block text-xs text-red-600 dark:text-red-400">{{ $message }}</span> @enderror
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                @if($product->is_variant)
                                    <span class="text-xs font-normal text-neutral-600 dark:text-neutral-400">Preço pelas variações</span>
                                @endif
                                @if(($product->branches_count ?? 0) > 1)
                                    <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">
                                        Compartilhado ({{ $product->branches_count }} filiais)
                                    </span>
                                @endif
                            </div>
                        </td>
                        <td data-label="Categoria" class="max-sm:col-span-2 px-3 py-2">
                            <select wire:model.live="rows.{{ $id }}.product_category_id" aria-label="Categoria de {{ $product->name }}" class="w-full rounded-lg border border-neutral-200 bg-white px-2.5 py-2 text-sm text-neutral-800 dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100">
                                @foreach($categories as $category)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @endforeach
                            </select>
                        </td>
                        <td data-label="Preço (R$)" class="px-3 py-2 text-right">
                            @if($product->is_variant)
                                <span class="text-xs text-neutral-600 dark:text-neutral-400">—</span>
                            @else
                                <input type="number" step="0.01" min="0.01" wire:model.live.debounce.300ms="rows.{{ $id }}.price" aria-label="Preço de {{ $product->name }}" class="w-full sm:w-24 rounded-lg border border-neutral-200 bg-white px-2.5 py-2 text-right text-sm text-neutral-800 num dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100" />
                                @error("rows.{$id}.price") <p role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            @endif
                        </td>
                        <td data-label="Ativo" class="px-3 py-2 text-center">
                            <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                <input type="checkbox" wire:model.live="rows.{{ $id }}.active" aria-label="{{ $product->name }} ativo" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                            </label>
                        </td>
                        <td data-label="Chat" class="px-3 py-2 text-center">
                            <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                <input type="checkbox" wire:model.live="rows.{{ $id }}.available_in_delivery" aria-label="{{ $product->name }} no Chat" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                            </label>
                        </td>
                        @if($pdvEnabled)
                            <td data-label="PDV" class="px-3 py-2 text-center">
                                <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                    <input type="checkbox" wire:model.live="rows.{{ $id }}.available_in_pdv" aria-label="{{ $product->name }} no PDV" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                                </label>
                            </td>
                        @endif
                        @if($ifoodEnabled)
                            <td data-label="iFood" class="px-3 py-2 text-center">
                                <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                    <input type="checkbox" wire:model.live="rows.{{ $id }}.available_in_ifood" aria-label="{{ $product->name }} no iFood" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                                </label>
                            </td>
                            <td data-label="99" class="px-3 py-2 text-center">
                                <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                    <input type="checkbox" wire:model.live="rows.{{ $id }}.available_in_99food" aria-label="{{ $product->name }} na 99Food" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                                </label>
                            </td>
                            <td data-label="Keeta" class="px-3 py-2 text-center">
                                <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                    <input type="checkbox" wire:model.live="rows.{{ $id }}.available_in_keeta" aria-label="{{ $product->name }} na Keeta" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                                </label>
                            </td>
                        @endif
                        @if($totemEnabled)
                            <td data-label="Totem" class="px-3 py-2 text-center">
                                <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                    <input type="checkbox" wire:model.live="rows.{{ $id }}.available_in_totem" aria-label="{{ $product->name }} no Totem" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                                </label>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="p-4">
                            <x-admin.empty-state icon="shopping-bag" title="Nenhum produto encontrado">
                                Ajuste os filtros de busca, categoria, canal ou situação para localizar produtos.
                            </x-admin.empty-state>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $products->links() }}</div>
</div>

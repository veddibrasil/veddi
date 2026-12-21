<div class="space-y-4"
    x-data="{}"
    x-init="$watch(() => $wire.deletingId, val => val ? $flux.modal('confirm-delete-product').show() : $flux.modal('confirm-delete-product').close())">
    @php
        $listFilters = array_filter([
            'search' => $search,
            'categoryFilter' => $categoryFilter,
            'activeFilter' => $activeFilter,
            'companyFilter' => $companyFilter,
            'sort' => $sort === 'menu' ? null : $sort,
            'page' => $products->currentPage() > 1 ? $products->currentPage() : null,
        ], fn ($value) => filled($value));
    @endphp
    <x-admin.page-header title="Produtos" description="Itens do cardápio, com preço e disponibilidade.">
        <x-slot:actions>
            @if (auth()->user()?->canPauseProducts(app('current.company')))
                <flux:button :href="route('admin.products.pauses')" wire:navigate variant="outline" icon="pause-circle" class="max-sm:!px-2">
                    <span>Pausar<span class="max-sm:sr-only"> produtos</span></span>
                </flux:button>
            @endif
            @if($reorderMode)
                <x-admin.button wire:click="toggleReorderMode">Concluir reordenação</x-admin.button>
            @else
                @if($canCreate)
                    <x-admin.button icon="plus" class="max-sm:!px-2" :href="route('admin.products.create', $listFilters)">Novo produto</x-admin.button>
                @endif
                @php
                    $canImport = $canCreate && config('ai.menu_import_enabled', true);
                    $emptyCatalog = ! $products->total() && $search === '' && ! $categoryFilter && ! $activeFilter;
                @endphp
                @if ($canImport && $emptyCatalog)
                    <flux:button :href="route('admin.products.import')" wire:navigate icon="sparkles">Importar cardápio</flux:button>
                @endif
                @if ($canUpdate || ($canImport && ! $emptyCatalog))
                    <flux:dropdown align="end">
                        <flux:button variant="ghost" icon="ellipsis-horizontal" aria-label="Mais ações de produtos" title="Mais ações" class="max-sm:!size-11" />
                        <flux:menu>
                            @if ($canUpdate && $canReorder)
                                <flux:menu.item wire:click="toggleReorderMode">Reordenar</flux:menu.item>
                            @endif
                            @if ($canUpdate)
                                <flux:menu.item :href="route('admin.products.bulk-edit')" wire:navigate>Edição em massa</flux:menu.item>
                                @if (\App\Services\Catalog\ProductPriceResolver::enabledForCompany(app('current.company')))
                                    <flux:menu.item :href="route('admin.products.channel-prices')" wire:navigate>Preços por canal</flux:menu.item>
                                @endif
                            @endif
                            @if ($canImport && ! $emptyCatalog)
                                <flux:menu.item :href="route('admin.products.import')" wire:navigate>Importar cardápio</flux:menu.item>
                            @endif
                        </flux:menu>
                    </flux:dropdown>
                @endif
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.menu-guide context="products" />

    @if (! $reorderMode)
        <x-admin.sales-suggestions context="products" :category-id="$categoryFilter ?: null" />
    @endif

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if (session('error'))
        <div role="alert" class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    @if ($reorderMode)
        <div class="bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300">
            Esta é a mesma ordem que o cliente vê no chat. Arraste o cabeçalho <span class="font-bold">⠿</span> pra reordenar categorias, e cada produto pelo ícone pra reordenar dentro da categoria. Também dá pra usar os botões ▲ ▼ (teclado e toque).
        </div>

        <div x-data="productsReorder('{{ $this->getId() }}', @js($canUpdate))" class="space-y-4">
            <div data-reorder-categories class="space-y-4">
            @forelse ($reorderGroups as $group)
                <div wire:key="reorder-group-{{ $group->id }}" data-category-id="{{ $group->id }}" class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                    <div data-category-drag-handle class="flex items-center gap-2 px-4 py-2 border-b bg-neutral-50 dark:bg-zinc-700/50 dark:border-zinc-700 {{ $canUpdate ? 'cursor-grab active:cursor-grabbing' : '' }}">
                        <span class="text-neutral-400 text-lg shrink-0 select-none">⠿</span>
                        <span class="text-sm font-semibold text-neutral-700 dark:text-neutral-200">{{ $group->name }}</span>
                        @if (! $group->active)
                            <span class="text-xs px-2 py-0.5 rounded-full bg-neutral-100 text-neutral-500 dark:bg-zinc-700 dark:text-neutral-400">Inativa</span>
                        @endif
                        @if ($canUpdate)
                            <div class="ml-auto flex items-center gap-0.5">
                                @include('livewire.admin.products.partials.move-buttons', ['method' => 'moveCategory', 'id' => $group->id, 'label' => 'a categoria '.$group->name, 'first' => $loop->first, 'last' => $loop->last])
                            </div>
                        @endif
                    </div>
                    <div data-reorder-group="{{ $group->id }}" class="divide-y dark:divide-zinc-700">
                        @forelse ($group->products as $product)
                            <div wire:key="reorder-product-{{ $product->id }}" data-product-id="{{ $product->id }}"
                                class="flex flex-wrap sm:flex-nowrap items-center gap-x-3 sm:gap-x-4 gap-y-1 px-4 py-3 {{ $canUpdate ? 'cursor-grab active:cursor-grabbing' : '' }}">
                                <span class="text-neutral-400 text-lg shrink-0 select-none">⠿</span>
                                @if ($product->image_path)
                                    <img src="{{ $product->image_url }}" alt="" loading="lazy"
                                        class="w-10 h-10 rounded-lg object-cover shrink-0" />
                                @else
                                    <div class="w-10 h-10 rounded-lg bg-amber-50 flex items-center justify-center shrink-0 text-lg dark:bg-zinc-700">
                                        🥟
                                    </div>
                                @endif
                                {{-- min-w no mobile: o nome nunca fica espremido; preço e botões descem para a linha de baixo. --}}
                                <div class="flex-1 min-w-[9rem] sm:min-w-0">
                                    <p class="font-semibold text-sm text-neutral-800 dark:text-neutral-100 break-words">{{ $product->name }}</p>
                                </div>
                                <div class="flex items-center gap-2 shrink-0 ml-auto">
                                    <p class="font-bold text-sm text-brand-600 dark:text-brand-400">R$ {{ number_format($product->price, 2, ',', '.') }}</p>
                                    @if ($canUpdate)
                                        <div class="flex items-center gap-0.5">
                                            @include('livewire.admin.products.partials.move-buttons', ['method' => 'moveProduct', 'id' => $product->id, 'label' => $product->name, 'first' => $loop->first, 'last' => $loop->last])
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <div class="px-4 py-6 text-center text-sm text-neutral-500 dark:text-neutral-400">Nenhum produto nesta categoria.</div>
                        @endforelse
                    </div>
                </div>
            @empty
                <div class="px-4 py-12 text-center">
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhuma categoria encontrada.</p>
                </div>
            @endforelse
            </div>
        </div>
    @else
    <x-admin.filter-card :clearable="$products->isNotEmpty() && ($activeFilter !== '' || $search !== '' || $categoryFilter !== '' || $sort !== 'menu')" :count="$products->total()" :cols="$isSuperAdmin ? 'sm:grid-cols-2' : 'grid-cols-1'">
        <flux:input wire:model.live.debounce.300ms="search" label="Buscar produto" placeholder="Nome do produto" />
        @if($isSuperAdmin)
            <flux:select wire:model.live="companyFilter" label="Empresa">
                <flux:select.option value="">Todas as empresas</flux:select.option>
                @foreach ($companies as $company)
                    <flux:select.option value="{{ $company->id }}">{{ $company->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
        <details class="col-span-full rounded-lg border border-zinc-200 px-3 dark:border-zinc-700" x-data x-init="$el.open = window.innerWidth >= 768 || @js((bool) ($categoryFilter || $activeFilter || $sort !== 'menu'))">
            @php
                $criteria = collect([
                    $categories->firstWhere('id', $categoryFilter)?->name,
                    ['active' => 'Ativo', 'inactive' => 'Inativo'][$activeFilter] ?? null,
                    ['price_desc' => 'Maior preço', 'price_asc' => 'Menor preço', 'created_desc' => 'Mais recentes'][$sort] ?? null,
                ])->filter(fn ($value) => filled($value));
            @endphp
            <summary class="cursor-pointer py-3 text-sm font-medium">Filtros e ordenação ({{ $criteria->count() }})
                @if ($criteria->isNotEmpty())
                    <span class="break-words font-normal">· {{ $criteria->implode(' · ') }}</span>
                @endif
            </summary>
            <div class="grid gap-3 pb-4 sm:grid-cols-2 lg:grid-cols-3">
                <flux:select wire:model.live="categoryFilter" label="Categoria">
                    <flux:select.option value="">Todas as categorias</flux:select.option>
                    @foreach ($categories as $cat)
                        <flux:select.option value="{{ $cat->id }}">{{ $cat->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="sort" label="Ordenar por">
                    <flux:select.option value="menu">Cardápio</flux:select.option>
                    <flux:select.option value="price_desc">Maior preço</flux:select.option>
                    <flux:select.option value="price_asc">Menor preço</flux:select.option>
                    <flux:select.option value="created_desc">Mais recentes</flux:select.option>
                </flux:select>
                <flux:select wire:model.live="activeFilter" label="Ativação">
                    <option value="">Todos</option>
                    <option value="active">Ativo</option>
                    <option value="inactive">Inativo</option>
                </flux:select>
            </div>
        </details>
    </x-admin.filter-card>

    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        {{-- Cabeçalho de colunas --}}
        <div class="hidden sm:flex items-center gap-4 px-4 py-2 border-b bg-neutral-50 dark:bg-zinc-700/50 dark:border-zinc-700">
            <div class="w-12 shrink-0"></div>
            <span class="flex-1 text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Produto</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide w-24 text-right shrink-0">Preço</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide w-16 text-center shrink-0">Status</span>
            <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400 uppercase tracking-wide w-36 text-right shrink-0">Ações</span>
        </div>
        <div class="divide-y dark:divide-zinc-700">
            @forelse ($products as $product)
                <div class="flex flex-wrap sm:flex-nowrap items-center gap-x-4 gap-y-2 px-4 py-3">
                    @if ($product->image_path)
                        <img src="{{ $product->image_url }}" alt="" loading="lazy"
                            class="w-12 h-12 rounded-lg object-cover shrink-0" />
                    @else
                        <div class="w-12 h-12 rounded-lg bg-amber-50 flex items-center justify-center shrink-0 text-xl dark:bg-zinc-700">
                            🥟
                        </div>
                    @endif
                    <div class="flex-1 min-w-0">
                        <p class="font-semibold text-sm text-neutral-800 dark:text-neutral-100">{{ $product->name }}</p>
                        @if($isSuperAdmin && $product->company)
                            <p class="text-xs font-medium text-brand-600 dark:text-brand-400">{{ $product->company->name }}</p>
                        @endif
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $product->category->name ?? '—' }}</p>
                    </div>
                    {{-- No mobile preço/status/ações vão para uma segunda linha; a partir de sm o wrapper some (contents) e as colunas voltam a alinhar com o cabeçalho. --}}
                    <div class="flex basis-full items-center justify-between gap-3 sm:contents">
                    <div class="sm:w-24 sm:text-right shrink-0">
                        @if ($product->promo_price_enabled && $product->promo_price_value !== null)
                            <p class="text-[11px] text-neutral-500 dark:text-neutral-400 line-through">
                                R$ {{ number_format($product->price, 2, ',', '.') }}
                            </p>
                            <p class="font-bold text-sm text-brand-600 dark:text-brand-400">
                                R$ {{ number_format($product->effective_price, 2, ',', '.') }}
                            </p>
                        @else
                            <p class="font-bold text-sm text-brand-600 dark:text-brand-400">R$ {{ number_format($product->price, 2, ',', '.') }}</p>
                        @endif
                    </div>
                    <div class="sm:w-16 text-center shrink-0">
                        <span class="text-xs px-2 py-0.5 rounded-full
                            {{ $product->active ? 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-400' : 'bg-neutral-100 text-neutral-500 dark:bg-zinc-700 dark:text-neutral-400' }}">
                            {{ $product->active ? 'Ativo' : 'Inativo' }}
                        </span>
                    </div>
                    <div class="sm:w-36 flex items-center justify-end gap-1 shrink-0">
                        @if ($canUpdate)
                            <x-admin.row-action icon="pencil-square" tip="Editar" aria-label="Editar {{ $product->name }}" :href="route('admin.products.edit', [$product, ...$listFilters])" />
                        @endif
                        @if ($canManageRecipe || $canViewStock || $canDelete)
                            <x-admin.row-menu label="Mais ações de {{ $product->name }}">
                                @if ($canManageRecipe)
                                    <flux:menu.item icon="clipboard-document-check" aria-label="Ficha técnica de {{ $product->name }}" :href="route('admin.products.recipe', $product)" wire:navigate>Ficha técnica</flux:menu.item>
                                @endif
                                @if ($canViewStock)
                                    <flux:menu.item icon="cube" aria-label="Estoque de {{ $product->name }}" :href="route($stockRouteName, ['search' => $product->name])" wire:navigate>Estoque</flux:menu.item>
                                @endif
                                @if ($canDelete)
                                    <flux:menu.item icon="trash" variant="danger" aria-label="Excluir {{ $product->name }}" wire:click="confirmDelete({{ $product->id }})">Excluir</flux:menu.item>
                                @endif
                            </x-admin.row-menu>
                        @endif
                    </div>
                    </div>
                </div>
            @empty
                @if ($search !== '' || $categoryFilter || $activeFilter)
                    <x-admin.empty-state icon="magnifying-glass" title="Nenhum produto encontrado">
                        Tente remover os filtros aplicados.
                        <x-slot:action>
                            <flux:button variant="outline" wire:click="clearFilters">Limpar filtros</flux:button>
                        </x-slot:action>
                    </x-admin.empty-state>
                @elseif ($canCreate)
                    <x-admin.empty-state icon="shopping-bag" title="Nenhum produto cadastrado">
                        O cardápio começa por aqui: cadastre o primeiro item com preço.
                        <x-slot:action>
                            <x-admin.button icon="plus" class="max-sm:!px-2" :href="route('admin.products.create')">Cadastrar produto</x-admin.button>
                        </x-slot:action>
                    </x-admin.empty-state>
                @else
                    <x-admin.empty-state icon="shopping-bag" title="Nenhum produto cadastrado">
                        Peça ao administrador da empresa para cadastrar o cardápio.
                    </x-admin.empty-state>
                @endif
            @endforelse
        </div>
    </div>

    {{-- Paginação --}}
    @if ($products->hasPages())
        <div class="mt-2">
            {{ $products->links() }}
        </div>
    @endif
    @endif

    {{-- Modal de confirmação de exclusão --}}
    {{-- @close zera deletingId ao dispensar (Esc/clique fora); sem isso o $watch não dispara no 2º clique em Excluir do mesmo item. --}}
    <flux:modal name="confirm-delete-product" class="max-w-sm" @close="cancelDelete">
        <div class="space-y-5">
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 text-red-600 dark:text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
                    </svg>
                </div>
                <div>
                    <flux:heading size="lg">Excluir produto?</flux:heading>
                    <flux:subheading class="mt-1">Esta ação não pode ser desfeita. <br> Produtos com pedidos vinculados são apenas desativados; os demais são removidos permanentemente.</flux:subheading>
                </div>
            </div>
            <div class="flex justify-end gap-3 pt-1">
                <flux:modal.close>
                    <flux:button wire:click="cancelDelete" variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:modal.close>
                    <flux:button wire:click="delete" variant="danger">Excluir</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>
</div>

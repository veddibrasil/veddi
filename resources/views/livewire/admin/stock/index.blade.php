<div class="space-y-4"
    x-data="{}"
    x-init="$watch(() => $wire.adjustingProductId, val => val ? $flux.modal('adjust-stock').show() : $flux.modal('adjust-stock').close())">

    @php
        $currentCompany = app()->bound('current.company') ? app('current.company') : null;
        $hasSupplyModule = (bool) ($currentCompany && $currentCompany->canUseSupplyStock() && $currentCompany->stock_module_enabled);
        $canActivateSupplyUpsell = (bool) ($currentCompany && $currentCompany->canUseSupplyStock() && ! $currentCompany->stock_module_enabled && auth()->user()?->isCompanyAdmin($currentCompany));
        $supplyIncludedByBundle = (bool) ($currentCompany?->hasStockIncludedByBundle() ?? false);
    @endphp

    <x-admin.page-header
        :title="$hasSupplyModule ? 'Revenda' : 'Estoque'"
        description="Saldo dos produtos vendidos prontos, com alerta de estoque baixo."
    >
        @if ($lowStockCount > 0)
            <x-slot:badge>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300">
                    {{ $lowStockCount }} {{ $lowStockCount === 1 ? 'produto' : 'produtos' }} com estoque baixo
                </span>
            </x-slot:badge>
        @endif
        <x-slot:actions>
            <flux:button variant="ghost" icon="arrow-down-tray" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">
                <span wire:loading.remove wire:target="exportCsv">Exportar CSV</span>
                <span wire:loading wire:target="exportCsv">Exportando...</span>
            </flux:button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.stock-nav current="products" />

    @if ($canActivateSupplyUpsell)
        <div class="rounded-xl border border-purple-200 bg-purple-50/70 px-4 py-3 flex flex-wrap items-center justify-between gap-3 dark:border-purple-800/60 dark:bg-purple-950/30">
            <div class="text-sm text-purple-900 dark:text-purple-100">
                @if ($supplyIncludedByBundle)
                    <strong>Você tem PDV + Nota Fiscal:</strong> ative o <strong>Estoque Geral (insumos, fichas técnicas, NF-e e CMV)</strong> gratuitamente!
                @else
                    Quer controlar insumos, embalagens, fichas técnicas, XML de NF-e e CMV? Conheça o <strong>Módulo Estoque Geral</strong> (R$ {{ number_format(\App\Services\Company\AddonModulePricing::price('stock'), 2, ',', '.') }}/mês · grátis com PDV + Fiscal).
                @endif
            </div>
            <flux:button size="sm" variant="primary" :href="route('admin.billing').'#modulo-stock'">
                {{ $supplyIncludedByBundle ? 'Ativar gratuitamente' : 'Ver em Assinatura' }}
            </flux:button>
        </div>
    @endif

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    <x-admin.flash-error />

    <x-admin.sales-suggestions context="stock" :branch-id="$branchFilter ?: null" />

    <x-admin.barcode-bar placeholder="Bipe ou digite o código de barras do produto..." />

    {{-- Filtros --}}
    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap gap-3 items-end">
            {{-- Filial --}}
            <div class="flex-1 min-w-40">
                <label for="stock-products-branch-filter" class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial</label>
                <flux:select id="stock-products-branch-filter" aria-label="Filial" wire:model.live="branchFilter" placeholder="Todas as filiais">
                    <flux:select.option value="">Todas as filiais</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            {{-- Busca --}}
            <div class="flex-1 min-w-40">
                <label for="stock-products-search" class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Buscar por nome</label>
                <flux:input id="stock-products-search" aria-label="Buscar produto por nome" wire:model.live.debounce.300ms="search" placeholder="Nome do produto..." />
            </div>

            {{-- Apenas estoque baixo --}}
            <div class="flex items-center gap-2 pb-1">
                <flux:checkbox wire:model.live="showLowStockOnly" id="low-stock-filter" aria-label="Apenas estoque baixo" />
                <label for="low-stock-filter" class="text-sm text-neutral-600 dark:text-neutral-400 cursor-pointer">
                    Apenas estoque baixo
                </label>
            </div>
        </div>
    </div>

    {{-- Tabela semântica (WCAG 1.3.1 + table-stack mobile) --}}
    <div wire:loading.class="opacity-60 transition-opacity" wire:target="search,branchFilter,showLowStockOnly" class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($items->isEmpty())
            <div class="px-4 py-10 text-center space-y-2">
                <flux:icon name="archive-box" class="size-8 mx-auto text-neutral-400 dark:text-zinc-500" aria-hidden="true" />
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Nenhum produto encontrado.</p>
                @if ($search !== '' || $branchFilter || $showLowStockOnly)
                    <flux:button size="sm" variant="ghost" wire:click="$set('search', ''); $set('branchFilter', null); $set('showLowStockOnly', false)">
                        Limpar filtros
                    </flux:button>
                @endif
            </div>
        @else
            <table class="table-stack w-full text-sm">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50 border-b dark:border-zinc-700 text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                    <tr>
                        <th scope="col" class="text-left px-4 py-2.5">Produto</th>
                        <th scope="col" class="text-center px-4 py-2.5">Rastrear</th>
                        <th scope="col" class="text-center px-4 py-2.5">Quantidade</th>
                        <th scope="col" class="text-center px-4 py-2.5">Mínimo</th>
                        <th scope="col" class="text-center px-4 py-2.5">Status</th>
                        <th scope="col" class="text-right px-4 py-2.5">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($items as $item)
                        @php
                            $isLow = $item->track_stock && $item->quantity <= $item->min_quantity && $item->quantity > 0;
                            $isEmpty = $item->track_stock && $item->quantity === 0;
                        @endphp
                        <tr id="stock-product-row-{{ $item->product_id }}-{{ $item->branch_id }}"
                            wire:key="stock-product-{{ $item->product_id }}-{{ $item->branch_id }}"
                            class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30 @if($isLow) bg-yellow-50/70 dark:bg-yellow-950/20 @elseif($isEmpty) bg-red-50/80 dark:bg-red-900/10 @endif">
                            <td data-label="Produto" class="px-4 py-3">
                                <p class="font-semibold text-sm text-neutral-800 dark:text-neutral-100">{{ $item->product_name }}</p>
                                <p class="text-xs text-neutral-600 dark:text-neutral-400">{{ $item->category_name }}</p>
                                @if (! $branchFilter)
                                    <p class="text-xs text-brand-600 dark:text-brand-400">{{ $branches->firstWhere('id', $item->branch_id)?->name ?? 'Filial #'.$item->branch_id }}</p>
                                @endif
                            </td>
                            <td data-label="Rastrear" class="px-4 py-3 text-center">
                                @if($canToggle)
                                    <button
                                        type="button"
                                        wire:click="toggleTracking({{ $item->product_id }}, {{ $item->branch_id }})"
                                        role="switch"
                                        aria-checked="{{ $item->track_stock ? 'true' : 'false' }}"
                                        aria-label="Rastrear estoque de {{ $item->product_name }}"
                                        wire:loading.attr="disabled"
                                        wire:target="toggleTracking({{ $item->product_id }}, {{ $item->branch_id }})"
                                        class="inline-flex min-h-10 min-w-11 sm:min-h-7 sm:min-w-9 items-center justify-center rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                    >
                                        <span class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors {{ $item->track_stock ? 'bg-brand-500' : 'bg-neutral-300 dark:bg-zinc-600' }}">
                                            <span class="inline-block h-3.5 w-3.5 rounded-full bg-white shadow transform transition-transform {{ $item->track_stock ? 'translate-x-4.5' : 'translate-x-0.5' }}"></span>
                                        </span>
                                    </button>
                                @else
                                    <span class="text-xs {{ $item->track_stock ? 'text-brand-600 dark:text-brand-400' : 'text-neutral-600 dark:text-neutral-400' }}">
                                        {{ $item->track_stock ? 'Sim' : 'Não' }}
                                    </span>
                                @endif
                            </td>
                            <td data-label="Quantidade" class="px-4 py-3 text-center">
                                @if ($item->track_stock)
                                    <span class="font-bold text-sm @if($isEmpty) text-red-600 dark:text-red-400 @elseif($isLow) text-yellow-800 dark:text-yellow-300 @else text-neutral-800 dark:text-neutral-100 @endif">
                                        {{ $item->quantity }}
                                    </span>
                                @else
                                    <span class="text-xs text-neutral-500 dark:text-neutral-400">—</span>
                                @endif
                            </td>
                            <td data-label="Mínimo" class="px-4 py-3 text-center">
                                @if ($item->track_stock)
                                    <span class="text-sm text-neutral-600 dark:text-neutral-400">{{ $item->min_quantity }}</span>
                                @else
                                    <span class="text-xs text-neutral-500 dark:text-neutral-400">—</span>
                                @endif
                            </td>
                            <td data-label="Status" class="px-4 py-3 text-center">
                                @if (! $item->track_stock)
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">
                                        Sem rastreio
                                    </span>
                                @elseif ($isEmpty)
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-400">
                                        Esgotado
                                    </span>
                                @elseif ($isLow)
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-yellow-100 text-yellow-900 dark:bg-yellow-900/40 dark:text-yellow-200">
                                        Baixo
                                    </span>
                                @else
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-400">
                                        OK
                                    </span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="inline-flex flex-wrap items-center justify-end gap-1">
                                    @if ($item->track_stock)
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            aria-label="Histórico de movimentações de {{ $item->product_name }}"
                                            wire:click="openHistoryModal({{ $item->product_id }}, {{ $item->branch_id }})"
                                        >
                                            Histórico
                                        </flux:button>
                                    @endif
                                    @if ($item->track_stock && $canAdjust)
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            icon="pencil-square"
                                            aria-label="Ajustar estoque de {{ $item->product_name }}"
                                            wire:click="openAdjustModal({{ $item->product_id }}, {{ $item->branch_id }})"
                                        >
                                            Ajustar
                                        </flux:button>
                                    @endif
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        :href="route('admin.products.edit', $item->product_id)"
                                        wire:navigate
                                        aria-label="Editar cadastro de {{ $item->product_name }}"
                                        title="Editar produto / código de barras"
                                    >
                                        Produto
                                    </flux:button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- Paginação --}}
    @if ($items->hasPages())
        <div class="mt-2">
            {{ $items->links() }}
        </div>
    @endif

    {{-- Modal de ajuste de estoque --}}
    <flux:modal name="adjust-stock" class="max-w-md" @close="$wire.set('adjustingProductId', null)">
        <div x-enter-next="$wire.applyAdjustment()" class="space-y-5">
            <div>
                <flux:heading size="lg">Ajustar Estoque</flux:heading>
                <flux:subheading class="mt-1">{{ $adjustProductName }}</flux:subheading>
            </div>

            <div class="bg-neutral-50 dark:bg-zinc-700/50 rounded-lg px-4 py-3 text-center">
                <p class="text-xs text-neutral-500 dark:text-neutral-400 mb-1">Quantidade atual</p>
                <p class="text-3xl font-bold text-neutral-800 dark:text-neutral-100">{{ $currentQuantity }}</p>
            </div>

            <div>
                <label for="adjust-stock-mode" class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Modo de ajuste</label>
                <flux:select id="adjust-stock-mode" wire:model.live="adjustMode">
                    <flux:select.option value="add">Adicionar ao estoque</flux:select.option>
                    <flux:select.option value="subtract">Retirar do estoque</flux:select.option>
                    <flux:select.option value="set">Definir quantidade</flux:select.option>
                </flux:select>
            </div>

            <div>
                <label for="adjust-stock-qty" class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">
                    @if ($adjustMode === 'add') Quantidade a adicionar
                    @elseif ($adjustMode === 'subtract') Quantidade a retirar
                    @else Nova quantidade
                    @endif
                </label>
                <flux:input id="adjust-stock-qty" wire:model="adjustQuantity" type="number" min="0" placeholder="0" />
                @error('adjustQuantity') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="adjust-stock-notes" class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Observação <span class="text-red-500">*</span></label>
                <flux:textarea id="adjust-stock-notes" wire:model="adjustNotes" rows="2" placeholder="Ex: Reposição de estoque, contagem física..." />
                @error('adjustNotes') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>

            <div class="flex justify-end gap-3 pt-1">
                <flux:modal.close>
                    <flux:button variant="ghost">
                        Cancelar
                    </flux:button>
                </flux:modal.close>
                <flux:button
                    variant="primary"
                    wire:click="applyAdjustment"
                    wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="applyAdjustment">Confirmar</span>
                    <span wire:loading wire:target="applyAdjustment">Salvando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Modal de histórico de movimentações de revenda --}}
    <flux:modal wire:model.self="showHistoryModal" @close="closeHistoryModal" class="w-full max-w-2xl">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">Histórico de movimentações</flux:heading>
                <flux:subheading class="mt-1">{{ $historyProductName }} (últimos 30 registros)</flux:subheading>
            </div>

            @if ($historyMovements->isEmpty())
                <p class="text-sm text-neutral-600 dark:text-neutral-400 text-center py-8">
                    Nenhuma movimentação registrada para este produto nesta filial.
                </p>
            @else
                @php
                    $resaleTypeLabels = [
                        \App\Models\StockMovement::TYPE_ORDER_DEDUCTION => 'Venda',
                        \App\Models\StockMovement::TYPE_ORDER_RESTORE => 'Estorno de pedido',
                        \App\Models\StockMovement::TYPE_MANUAL_ADD => 'Entrada / ajuste (+)',
                        \App\Models\StockMovement::TYPE_MANUAL_REMOVE => 'Saída / perda (−)',
                        \App\Models\StockMovement::TYPE_MANUAL_SET => 'Definição manual',
                        \App\Models\StockMovement::TYPE_INITIAL_STOCK => 'Estoque inicial',
                    ];
                @endphp
                <div class="border rounded-xl overflow-x-auto max-h-[60vh] dark:border-zinc-700">
                    <table class="table-stack w-full text-sm">
                        <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-xs uppercase tracking-wide text-neutral-600 dark:text-neutral-300">
                            <tr>
                                <th scope="col" class="text-left px-3 py-2">Data</th>
                                <th scope="col" class="text-left px-3 py-2">Tipo</th>
                                <th scope="col" class="text-right px-3 py-2">Qtd</th>
                                <th scope="col" class="text-right px-3 py-2">Saldo</th>
                                <th scope="col" class="text-left px-3 py-2">Origem / Obs.</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($historyMovements as $hm)
                                <tr wire:key="history-mov-{{ $hm->id }}">
                                    <td data-label="Data" class="px-3 py-2 text-xs text-neutral-600 dark:text-neutral-400 whitespace-nowrap">
                                        {{ $hm->created_at?->format('d/m/Y H:i') }}
                                    </td>
                                    <td data-label="Tipo" class="px-3 py-2 text-xs text-neutral-800 dark:text-neutral-200">
                                        {{ $resaleTypeLabels[$hm->type] ?? $hm->type }}
                                    </td>
                                    <td data-label="Qtd" class="px-3 py-2 text-right font-mono text-xs font-semibold {{ $hm->quantity >= 0 ? 'text-green-700 dark:text-green-400' : 'text-red-600 dark:text-red-400' }}">
                                        {{ $hm->quantity >= 0 ? '+' : '' }}{{ $hm->quantity }} un
                                    </td>
                                    <td data-label="Saldo" class="px-3 py-2 text-right font-mono text-xs text-neutral-700 dark:text-neutral-300">
                                        {{ $hm->quantity_before }} → {{ $hm->quantity_after }}
                                    </td>
                                    <td data-label="Origem / Obs." class="px-3 py-2 text-xs text-neutral-600 dark:text-neutral-400">
                                        @if ($hm->order_id)
                                            <a href="{{ route('admin.orders.show', $hm->order_id) }}" wire:navigate class="text-brand-600 dark:text-brand-400 hover:underline font-medium">
                                                Pedido #{{ $hm->order_id }}
                                            </a>
                                        @elseif ($hm->notes)
                                            {{ $hm->notes }}
                                        @elseif ($hm->user)
                                            {{ $hm->user->name }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="flex justify-end pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="closeHistoryModal">Fechar</flux:button>
            </div>
        </div>
    </flux:modal>
</div>

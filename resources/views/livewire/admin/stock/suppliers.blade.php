<div class="space-y-4">

    <x-admin.page-header title="Fornecedores" description="De quem você compra os insumos.">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2">
                <flux:button variant="ghost" icon="arrow-down-tray" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">
                    <span wire:loading.remove wire:target="exportCsv">Exportar CSV</span>
                    <span wire:loading wire:target="exportCsv">Exportando...</span>
                </flux:button>
                @if ($canManage)
                    <flux:button variant="primary" icon="plus" wire:click="openCreate" data-stock-new-btn>
                        Novo fornecedor
                    </flux:button>
                @endif
            </div>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.stock-nav current="suppliers" />

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="suppliers-filters-title">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 id="suppliers-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar fornecedores</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $suppliers->total() }} {{ $suppliers->total() === 1 ? 'fornecedor encontrado' : 'fornecedores encontrados' }}
                    @if ($showArchived) (arquivados) @endif
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                @if ($canManage)
                    <label for="suppliers-show-archived" class="inline-flex items-center gap-2 text-xs font-medium text-neutral-700 dark:text-neutral-300 cursor-pointer">
                        <flux:checkbox wire:model.live="showArchived" id="suppliers-show-archived" aria-label="Mostrar fornecedores arquivados" />
                        <span>Mostrar arquivados</span>
                    </label>
                @endif
                @if ($search !== '' || $showArchived)
                    <flux:button wire:click="resetFilters" variant="ghost" size="sm" icon="x-mark">
                        Limpar filtros
                    </flux:button>
                @endif
            </div>
        </div>

        <div class="max-w-md">
            <flux:input
                wire:model.live.debounce.300ms="search"
                label="Buscar"
                placeholder="Nome do fornecedor..."
                icon="magnifying-glass"
                clearable
            />
        </div>
    </section>

    <div wire:loading.class="opacity-60 transition-opacity" wire:target="search,showArchived,resetFilters" class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($suppliers->isEmpty())
            <div class="text-center py-14 px-4 text-neutral-600 dark:text-neutral-400 space-y-3">
                <p class="text-sm">Nenhum fornecedor cadastrado.</p>
                @if ($canManage && $search === '')
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Cadastre seus fornecedores para agilizar entradas de compra e enviar pedidos por WhatsApp.</p>
                    <div>
                        <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreate">
                            Novo fornecedor
                        </flux:button>
                    </div>
                @endif
            </div>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th scope="col" class="px-4 py-2.5 text-left">Nome</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Documento</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Telefone</th>
                        <th scope="col" class="px-4 py-2.5 text-left">E-mail</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($suppliers as $sup)
                        <tr wire:key="supplier-{{ $sup->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Nome" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $sup->name }}</td>
                            <td data-label="Documento" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->document ?? '—' }}</td>
                            <td data-label="Telefone" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->phone ?? '—' }}</td>
                            <td data-label="E-mail" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->email ?? '—' }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <div class="flex items-center justify-end gap-1 flex-wrap">
                                    @php
                                        $canReceive = auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermission('supplies.receive', app('current.company'));
                                    @endphp
                                    @if ($canManage && $sup->trashed())
                                        <flux:button size="xs" variant="ghost" icon="arrow-uturn-left"
                                            wire:click="restore({{ $sup->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="restore({{ $sup->id }})">
                                            Restaurar
                                        </flux:button>
                                    @elseif ($canManage)
                                        <x-admin.row-action icon="pencil-square" tip="Editar" aria-label="Editar {{ $sup->name }}" wire:click="edit({{ $sup->id }})" />
                                        <x-admin.row-menu label="Mais ações de {{ $sup->name }}">
                                            <flux:menu.item icon="cube" :href="route('admin.stock.index', ['supplier' => $sup->id])" wire:navigate>Itens</flux:menu.item>
                                            @if ($canReceive)
                                                <flux:menu.item icon="arrow-down-tray" :href="route('admin.stock.entries', ['supplier' => $sup->id, 'new' => 1])" wire:navigate>Nova entrada</flux:menu.item>
                                            @endif
                                            <flux:menu.item icon="archive-box" variant="danger"
                                                wire:click="archive({{ $sup->id }})"
                                                wire:confirm="Arquivar o fornecedor “{{ $sup->name }}”?"
                                                data-confirm-title="Arquivar fornecedor?"
                                                data-confirm-action="Arquivar"
                                                data-confirm-variant="danger">Arquivar</flux:menu.item>
                                        </x-admin.row-menu>
                                    @else
                                        <x-admin.row-action icon="cube" tip="Itens" aria-label="Itens de {{ $sup->name }}" :href="route('admin.stock.index', ['supplier' => $sup->id])" wire:navigate />
                                        @if ($canReceive)
                                            <x-admin.row-action icon="arrow-down-tray" tip="Nova entrada" aria-label="Nova entrada de {{ $sup->name }}" :href="route('admin.stock.entries', ['supplier' => $sup->id, 'new' => 1])" wire:navigate />
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($suppliers->hasPages())
                <div class="px-4 py-3 border-t dark:border-zinc-700">
                    {{ $suppliers->links() }}
                </div>
            @endif
        @endif
    </div>

    @if ($canManage)
        <flux:modal name="supplier-form" class="w-full max-w-lg">
            <div x-enter-next="$wire.save()" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ $editingId ? 'Editar fornecedor' : 'Novo fornecedor' }}</flux:heading>
                    <flux:subheading class="mt-1">Usado nas entradas de compra e no envio da lista de compras via WhatsApp.</flux:subheading>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2">
                        <label for="supplier-form-document" class="block text-sm font-medium text-neutral-800 dark:text-neutral-200 mb-1.5">
                            CNPJ / CPF <span class="text-xs font-normal text-neutral-500 dark:text-neutral-400">(opcional — busca dados automáticos)</span>
                        </label>
                        <div class="flex items-center gap-2">
                            <div class="flex-1">
                                <flux:input id="supplier-form-document" wire:model="form_document" placeholder="00.000.000/0001-00" />
                            </div>
                            <flux:button
                                type="button"
                                size="sm"
                                variant="ghost"
                                icon="magnifying-glass"
                                wire:click="lookupCnpj"
                                wire:loading.attr="disabled"
                                wire:target="lookupCnpj"
                            >
                                <span wire:loading.remove wire:target="lookupCnpj">Buscar CNPJ</span>
                                <span wire:loading wire:target="lookupCnpj">Buscando...</span>
                            </flux:button>
                        </div>
                        @if ($cnpjFeedback)
                            <p class="text-xs text-amber-700 dark:text-amber-300 mt-1">{{ $cnpjFeedback }}</p>
                        @endif
                    </div>
                    <div class="sm:col-span-2">
                        <flux:input wire:model="form_name" label="Nome *" placeholder="Ex: Distribuidora Central" />
                    </div>
                    <div>
                        <flux:input wire:model="form_phone" label="Telefone / WhatsApp" placeholder="(11) 99999-9999" />
                    </div>
                    <div>
                        <flux:input wire:model="form_email" label="E-mail" type="email" />
                    </div>
                    @if ($financeCategories->isNotEmpty())
                        <div>
                            <flux:input wire:model="form_pix_key" label="Chave Pix" description="Para pagar pelo Financeiro." />
                        </div>
                        <div>
                            <flux:select wire:model="form_default_category_id" label="Categoria padrão" description="Usada nas contas a pagar das compras.">
                                <flux:select.option value="">Automática</flux:select.option>
                                @foreach ($financeCategories as $category)
                                    <flux:select.option value="{{ $category->id }}">{{ $category->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    @endif
                    <div class="sm:col-span-2">
                        <flux:textarea wire:model="form_notes" label="Observações" rows="3" placeholder="Dia de entrega, pedido mínimo..." />
                    </div>
                </div>

                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancelar</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">Salvar fornecedor</span>
                        <span wire:loading wire:target="save">Salvando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>

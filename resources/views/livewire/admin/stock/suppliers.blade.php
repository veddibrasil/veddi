<div class="space-y-4">
    <x-admin.stock-nav current="suppliers" />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Fornecedores</h1>
        @if ($canManage)
            <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreate">
                Novo fornecedor
            </flux:button>
        @endif
    </div>

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="suppliers-filters-title">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 id="suppliers-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar fornecedores</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $suppliers->total() }} {{ $suppliers->total() === 1 ? 'fornecedor encontrado' : 'fornecedores encontrados' }}
                </p>
            </div>
            @if ($search !== '')
                <flux:button wire:click="resetFilters" variant="ghost" size="sm" icon="x-mark">
                    Limpar filtros
                </flux:button>
            @endif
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

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($suppliers->isEmpty())
            <div class="text-center py-16 text-neutral-400 dark:text-neutral-500">
                <p class="text-sm">Nenhum fornecedor cadastrado.</p>
            </div>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2.5 text-left">Nome</th>
                        <th class="px-4 py-2.5 text-left">Documento</th>
                        <th class="px-4 py-2.5 text-left">Telefone</th>
                        <th class="px-4 py-2.5 text-left">E-mail</th>
                        @if ($canManage)
                            <th class="px-4 py-2.5 text-right">Ações</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($suppliers as $sup)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Nome" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $sup->name }}</td>
                            <td data-label="Documento" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->document ?? '—' }}</td>
                            <td data-label="Telefone" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->phone ?? '—' }}</td>
                            <td data-label="E-mail" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->email ?? '—' }}</td>
                            @if ($canManage)
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <div class="flex items-center justify-end gap-1">
                                        <flux:button size="sm" variant="ghost" wire:click="edit({{ $sup->id }})">
                                            Editar
                                        </flux:button>
                                        <flux:button size="sm" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                            wire:click="archive({{ $sup->id }})"
                                            wire:confirm="Arquivar fornecedor '{{ addslashes($sup->name) }}'?">
                                            Arquivar
                                        </flux:button>
                                    </div>
                                </td>
                            @endif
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
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ $editingId ? 'Editar fornecedor' : 'Novo fornecedor' }}</flux:heading>
                    <flux:subheading class="mt-1">Usado nas entradas de compra e no envio da lista de compras via WhatsApp.</flux:subheading>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2">
                        <flux:input wire:model="form_name" label="Nome *" placeholder="Ex: Distribuidora Central" />
                    </div>
                    <div>
                        <flux:input wire:model="form_document" label="CNPJ / CPF" />
                    </div>
                    <div>
                        <flux:input wire:model="form_phone" label="Telefone / WhatsApp" placeholder="(11) 99999-9999" />
                    </div>
                    <div class="sm:col-span-2">
                        <flux:input wire:model="form_email" label="E-mail" type="email" />
                    </div>
                    <div class="sm:col-span-2">
                        <flux:textarea wire:model="form_notes" label="Observações" rows="3" placeholder="Dia de entrega, pedido mínimo..." />
                    </div>
                </div>

                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancelar</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">Salvar</span>
                        <span wire:loading wire:target="save">Salvando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>

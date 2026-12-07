<div class="space-y-4">
    <div class="flex items-center justify-between">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Fornecedores</h1>
        @if ($canManage)
            <flux:button size="sm" icon="plus" x-on:click="$wire.openCreate(); $flux.modal('supplier-form').show()">
                Novo fornecedor
            </flux:button>
        @endif
    </div>

    @if (session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="Buscar fornecedor..." />
    </div>

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($suppliers->isEmpty())
            <div class="text-center py-16 text-neutral-400 dark:text-neutral-500">
                <p class="text-sm">Nenhum fornecedor cadastrado.</p>
            </div>
        @else
            <table class="min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2 text-left">Nome</th>
                        <th class="px-4 py-2 text-left">Documento</th>
                        <th class="px-4 py-2 text-left">Telefone</th>
                        <th class="px-4 py-2 text-left">E-mail</th>
                        @if ($canManage)
                            <th class="px-4 py-2 text-right">Ações</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($suppliers as $sup)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $sup->name }}</td>
                            <td class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->document ?? '—' }}</td>
                            <td class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->phone ?? '—' }}</td>
                            <td class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $sup->email ?? '—' }}</td>
                            @if ($canManage)
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <flux:button size="sm" variant="ghost"
                                        x-on:click="$wire.edit({{ $sup->id }}); $flux.modal('supplier-form').show()">
                                        Editar
                                    </flux:button>
                                    <flux:button size="sm" variant="ghost" class="text-red-500"
                                        wire:click="archive({{ $sup->id }})"
                                        wire:confirm="Arquivar fornecedor '{{ addslashes($sup->name) }}'?">
                                        Arquivar
                                    </flux:button>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="px-4 py-3 border-t dark:border-zinc-700">
                {{ $suppliers->links() }}
            </div>
        @endif
    </div>

    @if ($canManage)
        <flux:modal name="supplier-form" class="max-w-lg">
            <div class="space-y-4 p-4">
                <h3 class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">
                    {{ $editingId ? 'Editar fornecedor' : 'Novo fornecedor' }}
                </h3>
                <div class="grid grid-cols-2 gap-3">
                    <div class="col-span-2">
                        <flux:input wire:model="form_name" label="Nome *" />
                        @error('form_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <flux:input wire:model="form_document" label="CNPJ / CPF" />
                    </div>
                    <div>
                        <flux:input wire:model="form_phone" label="Telefone" />
                    </div>
                    <div class="col-span-2">
                        <flux:input wire:model="form_email" label="E-mail" type="email" />
                        @error('form_email') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="col-span-2">
                        <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Observações</label>
                        <textarea wire:model="form_notes" rows="3"
                            class="w-full text-sm border rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-400 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100"></textarea>
                    </div>
                </div>
                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" x-on:click="$flux.modal('supplier-form').close()">Cancelar</flux:button>
                    <flux:button wire:click="save" wire:loading.attr="disabled">
                        <span wire:loading.remove wire:target="save">Salvar</span>
                        <span wire:loading wire:target="save">Salvando...</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>

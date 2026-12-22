<div class="space-y-6"
    x-init="$watch(() => $wire.removingUserId, val => val ? $flux.modal('confirm-remove-user').show() : $flux.modal('confirm-remove-user').close())">

    <x-admin.page-header title="Usuários" description="Quem acessa o painel da sua empresa e o que cada um pode fazer.">
        <x-slot:actions>
            <flux:button variant="outline" wire:click="$set('showLinkForm', true)">Vincular existente</flux:button>
            <x-admin.button icon="plus" wire:click="$set('showCreateForm', true)">Novo usuário</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    @if($setupStep !== null && $canManage)
        <div class="flex flex-wrap items-center justify-end gap-2">
            <flux:button variant="outline" wire:click="$set('showLinkForm', true)">Vincular existente</flux:button>
            <x-admin.button icon="plus" wire:click="$set('showCreateForm', true)">Novo usuário</x-admin.button>
        </div>
    @endif

    @if(session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 text-sm px-4 py-3 rounded-lg dark:bg-green-900/20 dark:border-green-800 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Formulário: Novo usuário --}}
    @if($showCreateForm)
        <div x-reveal x-enter-next="$wire.createUser()" class="bg-white border rounded-xl shadow-sm p-6 dark:bg-zinc-800 dark:border-zinc-700 space-y-4">
            <h2 class="font-medium text-neutral-800 dark:text-neutral-200">Novo Usuário</h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <flux:input wire:model="newName" label="Nome" placeholder="Nome completo" />
                </div>
                <div>
                    <flux:input wire:model="newEmail" label="E-mail" type="email" placeholder="usuario@empresa.com" />
                </div>
                <div>
                    <flux:input wire:model="newPassword" label="Senha" type="password" placeholder="Mínimo 8 caracteres" viewable />
                </div>
                <div>
                    <flux:select wire:model.live="newRole" label="Tipo de usuário">
                        <flux:select.option value="">Selecione...</flux:select.option>
                        @foreach($roles as $role)
                            @php $roleUnavailable = ! $company->waiter_module_enabled && $role->permissions->pluck('name')->contains('pdv.waiter_operate'); @endphp
                            <flux:select.option value="{{ $role->slug }}" :disabled="$roleUnavailable">
                                {{ $role->name }}
                                @if($role->is_system) (padrão) @endif
                                @if($roleUnavailable) — indisponível (módulo Garçom) @endif
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                @if(in_array($newRole, ['branch_manager', 'cozinha', 'caixa', 'bar', 'entrega', 'garcom']))
                    <div>
                        <flux:select wire:model="newBranchId" label="Filial">
                            <flux:select.option value="0">Todas as filiais</flux:select.option>
                            @foreach($branches as $branch)
                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                @endif
            </div>

            <div class="flex items-center gap-3 pt-1">
                <x-admin.button
                    wire:click="createUser"
                    wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="createUser">Criar usuário</span>
                    <span wire:loading wire:target="createUser">Criando...</span>
                </x-admin.button>
                <button wire:click="$set('showCreateForm', false)" class="text-sm text-neutral-500 hover:text-neutral-700 dark:text-neutral-400">
                    Cancelar
                </button>
            </div>
        </div>
    @endif

    {{-- Formulário: Vincular existente --}}
    @if($showLinkForm)
        <div x-reveal x-enter-next="$wire.linkUser()" class="bg-white border rounded-xl shadow-sm p-6 dark:bg-zinc-800 dark:border-zinc-700 space-y-4">
            <h2 class="font-medium text-neutral-800 dark:text-neutral-200">Vincular Usuário Existente</h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <flux:input wire:model="linkEmail" label="E-mail do usuário" type="email" placeholder="usuario@empresa.com" />
                </div>
                <div>
                    <flux:select wire:model.live="linkRole" label="Tipo de usuário">
                        <flux:select.option value="">Selecione...</flux:select.option>
                        @foreach($roles as $role)
                            @php $roleUnavailable = ! $company->waiter_module_enabled && $role->permissions->pluck('name')->contains('pdv.waiter_operate'); @endphp
                            <flux:select.option value="{{ $role->slug }}" :disabled="$roleUnavailable">
                                {{ $role->name }}
                                @if($role->is_system) (padrão) @endif
                                @if($roleUnavailable) — indisponível (módulo PDV) @endif
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                @if(in_array($linkRole, ['branch_manager', 'cozinha', 'caixa', 'bar', 'entrega', 'garcom']))
                    <div>
                        <flux:select wire:model="linkBranchId" label="Filial">
                            <flux:select.option value="0">Todas as filiais</flux:select.option>
                            @foreach($branches as $branch)
                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                @endif
            </div>

            <div class="flex items-center gap-3">
                <x-admin.button
                    wire:click="linkUser"
                    wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="linkUser">Vincular</span>
                    <span wire:loading wire:target="linkUser">Vinculando...</span>
                </x-admin.button>
                <button wire:click="$set('showLinkForm', false)" class="text-sm text-neutral-500 hover:text-neutral-700 dark:text-neutral-400">
                    Cancelar
                </button>
            </div>
        </div>
    @endif

    <x-admin.filter-card :clearable="$roleFilter !== '' || $branchFilter !== '' || $search !== ''" :count="$users->total()" cols="sm:grid-cols-3">
        <flux:input wire:model.live.debounce.300ms="search" label="Buscar usuário" placeholder="Nome ou e-mail" />
        @if ($roles->count() > 1)
            <flux:select label="Tipo de usuário" wire:model.live="roleFilter">
                <option value="">Todos os tipos</option>
                @foreach ($roles as $role)
                    <option value="{{ $role->slug }}">{{ $role->name }}</option>
                @endforeach
            </flux:select>
        @endif
        @if ($branches->count() > 1)
            <flux:select label="Filial atribuída" wire:model.live="branchFilter">
                <option value="">Todas as filiais</option>
                @foreach ($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                @endforeach
            </flux:select>
        @endif
    </x-admin.filter-card>

    {{-- Lista de usuários --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        <table class="table-stack w-full text-sm">
            <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:text-neutral-400">
                <tr>
                    <th class="px-4 py-3 text-left">Usuário</th>
                    <th class="px-4 py-3 text-left">Tipo</th>
                    <th class="px-4 py-3 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y dark:divide-zinc-700">
                @forelse($users as $user)
                    <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/50">
                        <td data-label="Usuário" class="px-4 py-3">
                            <div class="font-medium text-neutral-800 dark:text-neutral-100">{{ $user->name }}</div>
                            <div class="text-neutral-500 text-xs dark:text-neutral-400">{{ $user->email }}</div>
                        </td>
                        <td data-label="Tipo" class="px-4 py-3">
                            @if($editUserId === $user->id)
                                <div class="flex items-center gap-2">
                                    <flux:select wire:model.live="editRole">
                                        @foreach($roles as $role)
                                            @php $roleUnavailable = ! $company->waiter_module_enabled && $role->permissions->pluck('name')->contains('pdv.waiter_operate'); @endphp
                                            <flux:select.option value="{{ $role->slug }}" :disabled="$roleUnavailable">
                                                {{ $role->name }}
                                                @if($roleUnavailable) — indisponível (módulo PDV) @endif
                                            </flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    @error('editRole') <p class="text-red-500 text-xs">{{ $message }}</p> @enderror
                                    @if(in_array($editRole, ['branch_manager', 'cozinha', 'caixa', 'bar', 'entrega', 'garcom']))
                                        <flux:select wire:model="editBranchId">
                                            <flux:select.option value="0">Todas</flux:select.option>
                                            @foreach($branches as $branch)
                                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                    @endif
                                    <button wire:click="saveEditRole" class="min-h-8 text-xs text-brand-600 font-medium hover:text-brand-700">Salvar papel</button>
                                    <button wire:click="cancelEdit" class="text-xs text-neutral-500 dark:text-neutral-400 hover:text-neutral-600">✕</button>
                                </div>
                            @else
                                @php $pivot = $user->companies->first()?->pivot @endphp
                                <span class="text-xs px-2 py-0.5 rounded-full bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">
                                    {{ $roles->firstWhere('slug', $pivot?->role)?->name ?? $pivot?->role ?? '—' }}
                                </span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right">
                            <div class="flex items-center justify-end gap-1">
                                <x-admin.row-action icon="shield-check" tip="Permissões" aria-label="Permissões de {{ $user->name }}" :href="route('admin.users.permissions', $user)" wire:navigate />
                                <x-admin.row-menu label="Mais ações de {{ $user->name }}">
                                    <flux:menu.item icon="tag" wire:click="openEditRole({{ $user->id }})">Alterar tipo</flux:menu.item>
                                    <flux:menu.item icon="user-minus" variant="danger" wire:click="confirmRemove({{ $user->id }})">Remover</flux:menu.item>
                                </x-admin.row-menu>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="px-4 py-8 text-center text-neutral-500 dark:text-neutral-400">
                            Nenhum usuário encontrado.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $users->links() }}

    {{-- Modal: Confirmar remoção --}}
    <flux:modal name="confirm-remove-user" class="max-w-sm">
        <div class="space-y-5">
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center flex-shrink-0">
                    <svg class="w-5 h-5 text-red-600 dark:text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </div>
                <div>
                    <flux:heading size="lg">{{ $deleteAccount ? 'Excluir conta?' : 'Remover acesso?' }}</flux:heading>
                    <flux:subheading>
                        @if ($deleteAccount)
                            A conta de {{ $removing?->name }} será excluída da plataforma e perderá todos os acessos. Esta ação é definitiva.
                        @else
                            {{ $removing?->name }} perderá apenas o acesso a {{ $company->name }}. A conta será mantida.
                        @endif
                    </flux:subheading>
                </div>
            </div>
            <div class="flex justify-end gap-3">
                <flux:modal.close>
                    <flux:button autofocus wire:click="cancelRemove" variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:modal.close>
                    <flux:button wire:click="removeUser" :disabled="! $removing" variant="danger">{{ $deleteAccount ? 'Excluir conta' : 'Remover acesso' }}</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>
</div>

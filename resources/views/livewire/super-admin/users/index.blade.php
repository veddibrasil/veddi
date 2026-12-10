<div class="space-y-6">
    <x-admin.page-header title="Usuários" description="Contas da plataforma e as empresas a que cada uma tem acesso." />

    @if(session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 rounded-lg px-4 py-3 text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 text-red-700 rounded-lg px-4 py-3 text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    <x-admin.filter-card cols="sm:grid-cols-2">
        <flux:input label="Buscar usuário" wire:model.live="search" placeholder="Nome ou e-mail" />
    </x-admin.filter-card>

    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        <table class="table-stack w-full text-sm">
            <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:text-neutral-400">
                <tr>
                    <th class="px-4 py-3 text-left">Usuário</th>
                    <th class="px-4 py-3 text-left">Empresas</th>
                    <th class="px-4 py-3 text-center">Super Admin</th>
                    <th class="px-4 py-3 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                @forelse($users as $user)
                    <tr class="hover:bg-neutral-50 transition dark:hover:bg-zinc-700/50">
                        <td data-label="Usuário" class="px-4 py-3">
                            <div class="font-medium text-neutral-800 dark:text-neutral-100">{{ $user->name }}</div>
                            <div class="text-neutral-500 text-xs dark:text-neutral-400">{{ $user->email }}</div>
                        </td>
                        <td data-label="Empresas" class="px-4 py-3">
                            @forelse($user->companies as $company)
                                <span class="inline-block text-xs px-2 py-0.5 bg-neutral-100 rounded-full mr-1 dark:bg-zinc-700 dark:text-neutral-300">
                                    {{ $company->name }} ({{ $roleNames[$company->id.':'.$company->pivot->role] ?? $roleNames['0:'.$company->pivot->role] ?? $company->pivot->role }})
                                </span>
                            @empty
                                <span class="text-neutral-500 text-xs dark:text-neutral-400">Nenhuma</span>
                            @endforelse
                        </td>
                        <td data-label="Super Admin" class="px-4 py-3 text-center">
                            <button wire:click="confirmToggleSuperAdmin({{ $user->id }})"
                                class="tap-icon px-2 py-0.5 rounded-full text-xs font-medium {{ $user->is_super_admin ? 'bg-purple-100 text-purple-700 dark:bg-purple-900/50 dark:text-purple-400' : 'bg-neutral-100 text-neutral-500 dark:bg-zinc-700 dark:text-neutral-400' }}">
                                {{ $user->is_super_admin ? 'Sim' : 'Não' }}
                            </button>
                        </td>
                        <td class="px-4 py-3 text-right space-x-3">
                            <a href="{{ route('superadmin.users.permissions', $user) }}"
                                class="tap text-blue-600 hover:text-blue-800 text-xs font-medium dark:text-blue-400 dark:hover:text-blue-300"
                                wire:navigate>
                                Permissões
                            </a>
                            <button wire:click="openGrantAll({{ $user->id }})"
                                class="tap text-emerald-700 hover:text-emerald-800 text-xs font-medium dark:text-emerald-400 dark:hover:text-emerald-300">
                                Acesso a todas
                            </button>
                            <button wire:click="openAssign({{ $user->id }})"
                                class="tap text-amber-600 hover:text-amber-800 text-xs font-medium dark:text-amber-400 dark:hover:text-amber-300">
                                Vincular empresa
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="px-4 py-8 text-center text-neutral-500 dark:text-neutral-400">Nenhum usuário encontrado.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $users->links() }}

    {{-- Modal de vinculação --}}
    @if($showModal)
        <div class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center">
            <div x-reveal x-enter-next="$wire.saveAssign()" class="bg-white rounded-xl shadow-xl w-full max-w-md p-6 space-y-4 dark:bg-zinc-800 dark:border dark:border-zinc-700">
                <h3 class="font-bold text-neutral-800 dark:text-neutral-100">Vincular usuário à empresa</h3>

                <div>
                    <flux:select wire:model="assignCompanyId" label="Empresa">
                        <flux:select.option value="0">Selecione...</flux:select.option>
                        @foreach($companies as $company)
                            <flux:select.option value="{{ $company->id }}">{{ $company->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <div>
                    <flux:select wire:model="assignRole" label="Role">
                        <flux:select.option value="company_admin">Administrador da empresa</flux:select.option>
                        <flux:select.option value="branch_manager">Gerente de filial</flux:select.option>
                    </flux:select>
                </div>

                <div class="flex gap-3 pt-2">
                    <x-admin.button wire:click="saveAssign">
                        Salvar vínculo
                    </x-admin.button>
                    <button wire:click="$set('showModal', false)"
                        class="px-4 py-2 text-sm text-neutral-600 hover:text-neutral-800 dark:text-neutral-400 dark:hover:text-neutral-200">
                        Cancelar
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- Confirmação de escalonamento/revogação de privilégio de super admin --}}
    @if($togglingSuperAdminId)
        <div class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center">
            <div class="bg-white rounded-xl shadow-xl w-full max-w-sm p-6 space-y-4 dark:bg-zinc-800 dark:border dark:border-zinc-700">
                <h3 class="font-bold text-neutral-800 dark:text-neutral-100">Alterar privilégio de super admin?</h3>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Essa ação concede ou revoga acesso total à plataforma para este usuário. Fica registrada na trilha de auditoria.</p>
                <div class="flex justify-end gap-3 pt-2">
                    <button wire:click="cancelToggleSuperAdmin"
                        class="px-4 py-2 text-sm text-neutral-600 hover:text-neutral-800 dark:text-neutral-400 dark:hover:text-neutral-200">
                        Cancelar
                    </button>
                    <flux:button wire:click="toggleSuperAdmin" variant="danger">
                        Confirmar
                    </flux:button>
                </div>
            </div>
        </div>
    @endif

    {{-- Acesso de administrador a todas as empresas (suporte) --}}
    @if($grantAllUserId)
        <div class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center">
            <div class="bg-white rounded-xl shadow-xl w-full max-w-sm p-6 space-y-4 dark:bg-zinc-800 dark:border dark:border-zinc-700">
                <h3 class="font-bold text-neutral-800 dark:text-neutral-100">Dar acesso de administrador a todas as empresas?</h3>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">O usuário passa a ver e alterar os dados de todas as empresas da plataforma. Vínculos que ele já tem não mudam. Fica registrado na trilha de auditoria.</p>
                <div class="flex justify-end gap-3 pt-2">
                    <button wire:click="cancelGrantAll"
                        class="px-4 py-2 text-sm text-neutral-600 hover:text-neutral-800 dark:text-neutral-400 dark:hover:text-neutral-200">
                        Cancelar
                    </button>
                    <flux:button wire:click="grantAllCompanies" variant="danger">
                        Confirmar
                    </flux:button>
                </div>
            </div>
        </div>
    @endif
</div>

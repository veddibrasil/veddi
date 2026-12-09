<div class="space-y-6">

    <x-admin.page-header title="Permissões" description="Quais permissões cada tipo de usuário tem por padrão, em todas as empresas." />

    @if(session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 text-sm px-4 py-3 rounded-lg dark:bg-green-900/20 dark:border-green-800 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    <div class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                <tr>
                    <th class="sticky left-0 z-10 bg-neutral-50 dark:bg-zinc-700 text-left px-4 sm:px-6 py-3 font-medium text-neutral-600 dark:text-neutral-300 sm:w-1/2">Permissão</th>
                    @foreach($systemRoles as $role)
                        <th class="text-center px-4 py-3 font-medium text-neutral-600 dark:text-neutral-300">
                            {{ $role->name }}
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y dark:divide-zinc-700">
                @foreach($permissions as $group => $groupPermissions)
                    <tr class="bg-neutral-50/60 dark:bg-zinc-700/20">
                        <td colspan="{{ $systemRoles->count() + 1 }}" class="px-6 py-2">
                            <span class="text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
                                {{ \App\Models\Permission::groupLabel($group) }}
                            </span>
                        </td>
                    </tr>
                    @foreach($groupPermissions as $permission)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                            <td class="sticky left-0 bg-white dark:bg-zinc-800 min-w-36 px-4 sm:px-6 py-3 text-neutral-700 dark:text-neutral-300">
                                {{ $permission->label }}
                            </td>
                            @foreach($systemRoles as $role)
                                <td class="px-4 py-3 text-center">
                                    @php
                                        $hasPermission = in_array($permission->name, $rolePermissions[$role->slug] ?? []);
                                    @endphp
                                    <button
                                        wire:click="toggle('{{ $role->slug }}', '{{ $permission->name }}')"
                                        aria-label="{{ $permission->label }}: {{ $role->name }}"
                                        aria-pressed="{{ $hasPermission ? 'true' : 'false' }}"
                                        wire:loading.attr="disabled"
                                        class="w-6 h-6 max-sm:size-11 rounded flex items-center justify-center mx-auto transition-colors
                                            {{ $hasPermission
                                                ? 'bg-amber-500 text-white hover:bg-amber-600'
                                                : 'bg-neutral-200 text-neutral-400 hover:bg-neutral-300 dark:bg-zinc-600 dark:hover:bg-zinc-500' }}"
                                    >
                                        @if($hasPermission)
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/>
                                            </svg>
                                        @endif
                                    </button>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>
</div>

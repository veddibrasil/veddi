<div class="space-y-4">
    <x-admin.page-header title="Contas financeiras" description="Onde o dinheiro da empresa está: bancos, caixas, maquininhas e plataformas.">
        <x-slot:actions>
            @if ($canManage)
                <x-admin.button icon="plus" wire:click="openCreate">Nova conta</x-admin.button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.finance-nav current="accounts" />

    @if ($setupStep !== null && $canManage)
        <div class="flex flex-wrap items-center justify-end gap-2">
            <x-admin.button icon="plus" wire:click="openCreate">Nova conta</x-admin.button>
        </div>
    @endif

    <x-admin.flash-status />
    <x-admin.flash-error />

    <x-admin.stat-card label="Saldo total das contas ativas" :value="$total" class="sm:max-w-xs" />

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        <table aria-label="Contas financeiras" class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
            <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                    <th scope="col" class="px-4 py-2.5 text-left">Conta</th>
                    <th scope="col" class="px-4 py-2.5 text-left">Tipo</th>
                    <th scope="col" class="px-4 py-2.5 text-left">Filial</th>
                    <th scope="col" class="px-4 py-2.5 text-right">Saldo</th>
                    <th scope="col" class="px-4 py-2.5 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                @foreach ($accounts as $account)
                    <tr wire:key="account-{{ $account->id }}" class="{{ $account->active ? '' : 'opacity-60' }}">
                        <td data-label="Conta" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">
                            {{ $account->name }}
                            @unless ($account->active) <flux:badge size="sm" color="zinc">Inativa</flux:badge> @endunless
                        </td>
                        <td data-label="Tipo" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ \App\Models\FinanceAccount::TYPES[$account->type] ?? $account->type }}</td>
                        <td data-label="Filial" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $account->branch?->name ?? 'Empresa' }}</td>
                        <td data-label="Saldo" class="px-4 py-3 text-sm text-right whitespace-nowrap {{ $account->balance_cents < 0 ? 'text-red-600 dark:text-red-400' : '' }}">{{ \App\Support\Money::format($account->balance_cents) }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if ($canManage)
                                <div class="flex items-center justify-end gap-1">
                                    <x-admin.row-action icon="pencil-square" tip="Editar" aria-label="Editar {{ $account->name }}" wire:click="edit({{ $account->id }})" />
                                    @unless ($account->system_key && $account->active)
                                        <x-admin.row-action :icon="$account->active ? 'archive-box' : 'arrow-uturn-left'" :tip="$account->active ? 'Desativar' : 'Reativar'" aria-label="{{ $account->active ? 'Desativar' : 'Reativar' }} {{ $account->name }}" wire:click="toggleActive({{ $account->id }})" />
                                    @endunless
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($canManage)
        <flux:modal name="account-form" class="w-full max-w-lg">
            <div x-enter-next="$wire.save()" class="space-y-5">
                <flux:heading size="lg">{{ $editingId ? 'Editar conta' : 'Nova conta' }}</flux:heading>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2"><flux:input wire:model="form_name" label="Nome *" placeholder="Ex: Itaú PJ" /></div>
                    <flux:select wire:model="form_type" label="Tipo" :disabled="(bool) $editingId">
                        @foreach (\App\Livewire\Admin\Finance\Accounts::MANUAL_TYPES as $type)
                            <flux:select.option value="{{ $type }}">{{ \App\Models\FinanceAccount::TYPES[$type] }}</flux:select.option>
                        @endforeach
                        @if ($editingId && in_array($form_type, ['vindi', 'marketplace'], true))
                            <flux:select.option value="{{ $form_type }}">{{ \App\Models\FinanceAccount::TYPES[$form_type] }}</flux:select.option>
                        @endif
                    </flux:select>
                    @if ($branches->isNotEmpty())
                        <flux:select wire:model="form_branch_id" label="Filial" :disabled="$systemAccount">
                            <flux:select.option value="">Empresa toda</flux:select.option>
                            @foreach ($branches as $branch)
                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    <flux:input wire:model="form_bank_code" label="Banco" placeholder="341" />
                    <flux:input wire:model="form_agency" label="Agência" />
                    <flux:input wire:model="form_account_number" label="Conta" />
                    <flux:input wire:model="form_opening_balance" label="Saldo inicial" inputmode="decimal" placeholder="0,00" />
                    <flux:input wire:model="form_opening_date" type="date" label="Data do saldo inicial" />
                </div>
                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                    <x-admin.button wire:click="save" wire:loading.attr="disabled" wire:target="save">Salvar conta</x-admin.button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>

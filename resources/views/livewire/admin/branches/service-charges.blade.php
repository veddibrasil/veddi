<div class="w-full space-y-6">
    <x-admin.unsaved-guard />

    <x-admin.page-header
        :title="'Taxa de serviço e couvert — '.$branch->name" description="Somadas a todo pedido do PDV (balcão e mesa) desta filial. Não afetam o cardápio público." />

    <x-admin.branch-nav :branch="$branch" current="service-charges" />

    <x-admin.flash-status />


    <fieldset @disabled(! $canSave) class="min-w-0 space-y-6" x-enter-next="$wire.save()">
    <legend class="sr-only">Taxa de serviço e couvert</legend>

    <x-admin.form-card title="Taxa de Serviço">
        <div class="flex items-center">
            <flux:checkbox wire:model="service_fee_enabled" label="Cobrar taxa de serviço" />
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="block text-sm font-medium text-neutral-700 dark:text-neutral-300 mb-1">Tipo</label>
                <flux:select aria-label="Tipo da taxa de serviço" wire:model="service_fee_type">
                    <option value="percent">Percentual (%)</option>
                    <option value="fixed">Valor fixo (R$)</option>
                </flux:select>
                @error('service_fee_type') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <flux:input wire:model="service_fee_value" type="number" step="0.01" min="0"
                    label="{{ $service_fee_type === 'percent' ? 'Percentual (%)' : 'Valor (R$)' }}"
                    placeholder="{{ $service_fee_type === 'percent' ? 'Ex: 10' : 'Ex: 5,00' }}" />
            </div>
        </div>
    </x-admin.form-card>

    <x-admin.form-card title="Couvert Artístico">
        <div class="flex items-center">
            <flux:checkbox wire:model="couvert_enabled" label="Cobrar couvert artístico" />
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="block text-sm font-medium text-neutral-700 dark:text-neutral-300 mb-1">Tipo</label>
                <flux:select aria-label="Tipo do couvert" wire:model="couvert_type">
                    <option value="fixed">Valor fixo (R$)</option>
                    <option value="percent">Percentual (%)</option>
                </flux:select>
                @error('couvert_type') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <flux:input wire:model="couvert_value" type="number" step="0.01" min="0"
                    label="{{ $couvert_type === 'percent' ? 'Percentual (%)' : 'Valor (R$)' }}"
                    placeholder="{{ $couvert_type === 'percent' ? 'Ex: 10' : 'Ex: 5,00' }}" />
            </div>
        </div>
    </x-admin.form-card>

    </fieldset>

    @if (config('pdv.service_charge_split_enabled', true))
        <p class="text-sm text-neutral-600 dark:text-neutral-400">
            Para repartir a taxa de serviço entre a equipe, use o <a href="{{ route('admin.pdv.service-charges', ['branch' => $branch->id]) }}" wire:navigate class="font-medium text-brand-700 underline underline-offset-2 dark:text-brand-300">rateio de gorjetas</a>.
        </p>
    @endif

    <x-admin.form-actions
        save-label="Salvar configurações"
        :cancel-route="route('admin.branches.index')"
        cancel-label="Voltar à lista"
        :can-save="$canSave"
    />
</div>

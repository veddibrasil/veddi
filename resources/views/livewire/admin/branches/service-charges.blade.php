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
                <flux:select label="Tipo" aria-label="Tipo da taxa de serviço" wire:model.live="service_fee_type">
                    <option value="percent">Percentual (%)</option>
                    <option value="fixed">Valor fixo (R$)</option>
                </flux:select>
            </div>
            <div>
                <flux:input wire:model="service_fee_value" type="number" step="0.01" min="0"
                    :max="$service_fee_type === 'percent' ? 100 : 100000"
                    label="{{ $service_fee_type === 'percent' ? 'Percentual (%)' : 'Valor (R$)' }}"
                    aria-label="{{ $service_fee_type === 'percent' ? 'Percentual da taxa de serviço' : 'Valor da taxa de serviço em reais' }}"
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
                <flux:select label="Tipo" aria-label="Tipo do couvert" wire:model.live="couvert_type">
                    <option value="fixed">Valor fixo (R$)</option>
                    <option value="percent">Percentual (%)</option>
                </flux:select>
            </div>
            <div>
                <flux:input wire:model="couvert_value" type="number" step="0.01" min="0"
                    :max="$couvert_type === 'percent' ? 100 : 100000"
                    label="{{ $couvert_type === 'percent' ? 'Percentual (%)' : 'Valor (R$)' }}"
                    aria-label="{{ $couvert_type === 'percent' ? 'Percentual do couvert artístico' : 'Valor do couvert artístico em reais' }}"
                    placeholder="{{ $couvert_type === 'percent' ? 'Ex: 10' : 'Ex: 5,00' }}" />
            </div>
        </div>
    </x-admin.form-card>

    </fieldset>

    @if (config('pdv.service_charge_split_enabled', true))
        <p class="text-sm text-neutral-600 dark:text-neutral-400">
            O rateio da taxa de serviço entre a equipe fica em PDV › Taxa de serviço e gorjetas (requer permissão de PDV ou Financeiro). Couvert artístico não entra no rateio.
        </p>
    @endif

    <x-admin.form-actions
        save-label="Salvar configurações"
        :cancel-route="route('admin.branches.index')"
        cancel-label="Voltar à lista"
        :can-save="$canSave"
    />
</div>

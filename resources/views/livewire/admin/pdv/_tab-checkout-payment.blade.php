<div class="space-y-4">
    @if ($this->cartTotalAfterDiscount > 0 && ! $this->pendingTabPayment)
        <p class="text-sm text-neutral-600 dark:text-neutral-300">Uma pessoa por vez. Receba esta parte e mantenha a comanda aberta, ou quite o saldo para fechar aqui.</p>
        <flux:input wire:model="tabPaymentAmount" data-pdv-current-amount data-pdv-field="current-amount" label="{{ $tabPaymentMode === 'items' ? 'Total dos produtos selecionados' : 'Valor que esta pessoa paga agora' }}"
            type="number" step="0.01" min="0.01" :readonly="$tabPaymentMode === 'items'" />
        <flux:radio.group wire:model.live="tabPaymentMethod" variant="segmented" class="w-full flex-wrap" aria-label="Forma deste pagamento">
            @if (in_array('cash', $this->availablePaymentMethods, true)) <flux:radio value="cash" data-pdv-method="cash">Dinheiro <x-pdv.kbd>F7</x-pdv.kbd></flux:radio> @endif
            @if (in_array('pix', $this->availablePaymentMethods, true)) <flux:radio value="pix" data-pdv-method="pix">Pix <x-pdv.kbd>F8</x-pdv.kbd></flux:radio> @endif
            @if (in_array('credit_card', $this->availablePaymentMethods, true)) <flux:radio value="credit_card" data-pdv-method="credit_card">Cartão <x-pdv.kbd>F9</x-pdv.kbd></flux:radio> @endif
        </flux:radio.group>
        @if ($tabPaymentMethod === 'cash')
            <flux:input wire:model="tabPaymentCashReceived" data-pdv-field="cash-received" label="Valor recebido (troco)" type="number" step="0.01" min="0" />
        @else
            @if ($this->selectedIntegratedTerminal())
                <flux:radio.group wire:model.live="{{ $tabPaymentMethod === 'pix' ? 'pixChannel' : 'cardChannel' }}" variant="segmented" aria-label="Como cobrar">
                    <flux:radio value="integrated" data-pdv-cycle="channel">Maquininha integrada <x-pdv.kbd>Alt+M</x-pdv.kbd></flux:radio>
                    <flux:radio value="manual" data-pdv-cycle="channel">Registrar manualmente <x-pdv.kbd>Alt+M</x-pdv.kbd></flux:radio>
                </flux:radio.group>
                @if ($this->integratedTerminals->count() > 1)
                    <flux:select wire:model.live="cardTerminalId" label="Maquininha">
                        @foreach ($this->integratedTerminals as $terminal)
                            <flux:select.option :value="$terminal->id">{{ $terminal->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
            @endif
            @if ($tabPaymentMethod === 'credit_card')
                @include('livewire.admin.pdv._card-details-fields', ['model' => 'cardDetails', 'card' => $cardDetails, 'basic' => $cardChannel === 'integrated'])
            @endif
        @endif
    @elseif (! $this->pendingTabPayment)
        <p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm font-semibold text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100">Saldo quitado. Confira os dados e conclua a comanda nesta tela.</p>
    @endif
</div>

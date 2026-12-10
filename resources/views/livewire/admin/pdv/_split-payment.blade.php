<div class="space-y-1.5">
    @php
        $availableMethods = $this->availablePaymentMethods;
        $methodLabels = \App\Support\BranchPaymentMethods::LABELS['pdv'];
        // Teclas: resources/js/admin/pdv-shortcuts.js. F9 já escolhe Cartão no crédito.
        $methodKeys = ['cash' => 'F7', 'pix' => 'F8', 'credit_card' => 'F9', 'staff' => 'F3'];
    @endphp
    <div class="flex items-center justify-between gap-3">
        <flux:label class="text-xs font-semibold">Método de pagamento</flux:label>

        @if ($this->canSplitPayment && ! ($hideSplitToggle ?? false))
            <label class="flex items-center gap-2 text-xs font-medium text-neutral-500 dark:text-neutral-400 cursor-pointer">
                <span>Dividir pagamento <x-pdv.kbd>Alt+V</x-pdv.kbd></span>
                <flux:switch data-pdv-toggle="split" wire:model.live="isSplitPayment" aria-label="Dividir pagamento" :disabled="$this->hasApprovedSplitParts()" />
            </label>
        @endif
    </div>

    @if (! $isSplitPayment)
        <flux:radio.group wire:model.live="paymentMethod" variant="segmented" class="w-full">
            @foreach (['cash', 'pix', 'credit_card', 'staff'] as $method)
                {{-- Pedido do totem não vira consumo de funcionário (preço e dono fixos no servidor). --}}
                @if (in_array($method, $availableMethods, true) && ! ($method === 'staff' && ($hideStaff ?? false)))
                    <flux:radio :value="$method" data-pdv-method="{{ $method }}">{{ $methodLabels[$method] }} <x-pdv.kbd>{{ $methodKeys[$method] }}</x-pdv.kbd></flux:radio>
                @endif
            @endforeach
        </flux:radio.group>

        @if (in_array($paymentMethod, ['credit_card', 'pix'], true))
            @php
                $isPix = $paymentMethod === 'pix';
                $channelProperty = $isPix ? 'pixChannel' : 'cardChannel';
                $canUseTerminal = $this->supportsIntegratedCharge()
                    && ! ($this instanceof \App\Livewire\Admin\Pdv\TabTerminal && $this->closingTableId)
                    && $this->integratedTerminals->isNotEmpty();
            @endphp
            <div class="pt-3 space-y-3">
                @if ($canUseTerminal)
                    <flux:radio.group wire:key="channel-{{ $paymentMethod }}" wire:model.live="{{ $channelProperty }}" variant="segmented" class="w-full" aria-label="{{ $isPix ? 'Como receber o Pix' : 'Como cobrar o cartão' }}">
                        <flux:radio value="integrated" data-pdv-cycle="channel">Maquininha integrada <x-pdv.kbd>Alt+M</x-pdv.kbd></flux:radio>
                        <flux:radio value="manual" data-pdv-cycle="channel">{{ $isPix ? 'Já recebi o Pix' : 'Registrar manualmente' }} <x-pdv.kbd>Alt+M</x-pdv.kbd></flux:radio>
                    </flux:radio.group>

                    @if ($this->{$channelProperty} === 'integrated')
                        @if ($this->integratedTerminals->count() > 1)
                            <flux:select wire:model.live="cardTerminalId" size="sm" aria-label="Maquininha">
                                @foreach ($this->integratedTerminals as $terminal)
                                    <flux:select.option :value="$terminal->id">{{ $terminal->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                            {{ $isPix ? 'O valor vai para a maquininha e o cliente paga o Pix nela.' : 'O valor vai direto para a maquininha.' }}
                            O pedido fecha quando ela aprovar a cobrança.
                        </p>
                    @endif
                @endif

                @if ($failedCharge = $this->failedTerminalCharge)
                    @php
                        $notSent = $failedCharge->terminal_status === 'send_failed';
                        $uncertainSend = $notSent && str_contains(mb_strtolower((string) $failedCharge->terminal_message), 'conexão');
                    @endphp
                    <div class="space-y-2 rounded-xl border border-red-200 bg-red-50 p-3 dark:border-red-500/40 dark:bg-red-500/10" role="alert">
                        <p class="text-sm font-semibold text-red-700 dark:text-red-400">
                            @if ($uncertainSend)
                                {{ $failedCharge->terminal_message }}
                            @elseif ($notSent)
                                {{ $failedCharge->terminal_message ?? 'A cobrança não chegou à maquininha.' }} Nada foi cobrado.
                            @elseif ($failedCharge->terminal_status === 'declined')
                                Pagamento recusado na maquininha: {{ $failedCharge->terminal_message ?? 'sem motivo informado' }}
                            @else
                                {{ $failedCharge->terminal_message ?? 'Cobrança não concluída na maquininha.' }}
                            @endif
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <flux:button size="sm" variant="primary" wire:click="processOrder" wire:loading.attr="disabled">Tentar na maquininha</flux:button>
                            @if ($notSent)
                                <flux:button size="sm" wire:click="registerTerminalChargeManually" wire:loading.attr="disabled">Registrar manualmente</flux:button>
                            @endif
                        </div>
                        @unless ($notSent)
                            <p class="text-xs text-neutral-600 dark:text-neutral-400">Para receber de outro jeito, escolha a forma de pagamento e confirme.</p>
                        @endunless
                    </div>
                @endif

                @unless ($isPix)
                    @include('livewire.admin.pdv._card-details-fields', [
                        'model' => 'cardDetails',
                        'card' => $cardDetails,
                        'basic' => $cardChannel === 'integrated' && $this->isIntegratedCardCharge(),
                    ])
                @endunless
            </div>
        @endif

        @if ($paymentMethod === 'staff')
            <div class="pt-3 space-y-1.5" id="pdv-staff-consumption">
                <flux:label class="text-xs font-semibold">Funcionário</flux:label>
                <flux:select wire:model.live="staffUserId" id="pdv-staff-select">
                    <flux:select.option value="">Selecione o funcionário</flux:select.option>
                    @foreach ($this->staffMembers as $member)
                        <flux:select.option :value="$member->id">{{ $member->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <p class="text-xs text-neutral-500 dark:text-neutral-400">
                    O valor fica como débito deste funcionário. Não entra no faturamento, no caixa nem na nota fiscal.
                </p>
            </div>
        @endif

        @if ($paymentMethod === 'cash')
            <div class="pt-3 space-y-1.5">
                <flux:label class="text-xs font-semibold">Valor recebido <x-pdv.kbd>F7</x-pdv.kbd></flux:label>
                <flux:input
                    id="pdv-cash-received-input"
                    aria-label="Valor recebido"
                    data-pdv-field="cash-received"
                    wire:model.live.debounce.300ms="cashReceivedInput"
                    placeholder="Em branco = valor exato"
                    type="number"
                    step="0.01"
                    min="{{ $this->cartTotalAfterDiscount }}"
                />
                @if (filled($cashReceivedInput))
                    @php $cashReceivedValue = \App\Support\MoneyInput::toFloat($cashReceivedInput); @endphp
                    @if ($cashReceivedValue >= $this->cartTotalAfterDiscount)
                        <div class="bg-amber-50 border border-amber-200 rounded-xl px-3 py-2 dark:bg-amber-400/10 dark:border-amber-400/40">
                            <p class="text-base text-amber-700 dark:text-amber-300 font-bold">
                                Troco: R$ {{ number_format($cashReceivedValue - $this->cartTotalAfterDiscount, 2, ',', '.') }}
                            </p>
                        </div>
                    @else
                        <p class="text-xs font-semibold text-red-600 dark:text-red-400" role="alert">
                            Valor recebido menor que o total (R$ {{ number_format($this->cartTotalAfterDiscount, 2, ',', '.') }}).
                        </p>
                    @endif
                @endif
            </div>
        @endif
    @elseif ($sequentialTabSplit ?? false)
        <div class="mt-3 space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-3 dark:border-amber-800 dark:bg-amber-900/20"
             @if ($this->pendingTabPayment?->status === 'pending') wire:poll.2s="pollTabPayment" @endif>
            <p class="text-sm font-semibold">Uma pessoa por vez</p>
            <p class="text-xs">Escolha só o valor e a forma de quem paga agora. O próximo pagamento pode usar outra forma.</p>
            @if ($pending = $this->pendingTabPayment)
                <p role="status" class="text-sm font-semibold">
                    {{ $pending->status === 'pending' ? 'Aguardando maquininha' : 'Cobrança não concluída' }}:
                    R$ {{ number_format($pending->amount, 2, ',', '.') }}
                </p>
                @if ($pending->status === 'pending')
                    <div class="flex gap-2">
                        <flux:button size="sm" wire:click="cancelPendingTabPayment" variant="outline">Cancelar na máquina</flux:button>
                        <flux:button size="sm" wire:click="confirmTabPaymentNotPaid" variant="ghost">Conferi: não pagou</flux:button>
                    </div>
                @endif
            @elseif ($this->cartTotalAfterDiscount > 0)
                <flux:input wire:model="tabPaymentAmount" data-pdv-current-amount data-pdv-field="current-amount" label="Valor que esta pessoa paga agora" type="number" min="0.01" step="0.01" />
                <flux:radio.group wire:model.live="tabPaymentMethod" variant="segmented" aria-label="Forma deste pagamento">
                    @if (in_array('cash', $availableMethods, true)) <flux:radio value="cash" data-pdv-method="cash">Dinheiro <x-pdv.kbd>F7</x-pdv.kbd></flux:radio> @endif
                    @if (in_array('pix', $availableMethods, true)) <flux:radio value="pix" data-pdv-method="pix">Pix <x-pdv.kbd>F8</x-pdv.kbd></flux:radio> @endif
                    @if (in_array('credit_card', $availableMethods, true)) <flux:radio value="credit_card" data-pdv-method="credit_card">Cartão <x-pdv.kbd>F9</x-pdv.kbd></flux:radio> @endif
                </flux:radio.group>
                @if ($tabPaymentMethod === 'cash')
                    <flux:input wire:model="tabPaymentCashReceived" data-pdv-field="cash-received" label="Valor recebido (troco)" type="number" min="0" step="0.01" />
                @elseif ($tabPaymentMethod === 'pix' || $tabPaymentMethod === 'credit_card')
                    @if ($this->selectedIntegratedTerminal())
                        <flux:radio.group wire:model.live="{{ $tabPaymentMethod === 'pix' ? 'pixChannel' : 'cardChannel' }}"
                            variant="segmented" aria-label="Como cobrar">
                            <flux:radio value="integrated" data-pdv-cycle="channel">Maquininha integrada <x-pdv.kbd>Alt+M</x-pdv.kbd></flux:radio>
                            <flux:radio value="manual" data-pdv-cycle="channel">Registrar manualmente <x-pdv.kbd>Alt+M</x-pdv.kbd></flux:radio>
                        </flux:radio.group>
                    @endif
                    @if ($tabPaymentMethod === 'credit_card')
                        @include('livewire.admin.pdv._card-details-fields', ['model' => 'cardDetails', 'card' => $cardDetails, 'basic' => $cardChannel === 'integrated'])
                    @endif
                @endif
                @error('tab_payment') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
            @else
                <p class="text-sm font-semibold text-emerald-700">Saldo quitado. Conclua a comanda.</p>
            @endif
            @if ($this->tabPaymentHistory->isNotEmpty())
                <div class="space-y-1 border-t pt-2 text-xs">
                    @foreach ($this->tabPaymentHistory as $receipt)
                        <p>R$ {{ number_format($receipt->amount, 2, ',', '.') }} · {{ $receipt->card_type === 'pix' ? 'Pix' : ($receipt->payment_gateway === 'cash' ? 'Dinheiro' : 'Cartão') }} · {{ match ($receipt->status) { 'paid' => in_array($receipt->terminal_status, ['amount_mismatch', 'needs_review'], true) ? 'conciliação necessária' : 'recebido', 'failed' => 'não concluído', 'cancelled' => 'cancelado', 'refunded' => 'estornado', default => 'pendente' } }}</p>
                    @endforeach
                </div>
            @endif
        </div>
    @else
        @include('livewire.admin.pdv._split-parts')
    @endif
</div>

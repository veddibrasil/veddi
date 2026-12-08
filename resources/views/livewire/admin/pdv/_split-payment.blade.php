<div class="space-y-1.5">
    @php
        $availableMethods = $this->availablePaymentMethods;
        $methodLabels = \App\Support\BranchPaymentMethods::LABELS['pdv'];
    @endphp
    <div class="flex items-center justify-between gap-3">
        <flux:label class="text-xs font-semibold">Método de pagamento</flux:label>

        @if ($this->canSplitPayment)
            <label class="flex items-center gap-2 text-xs font-medium text-neutral-500 dark:text-neutral-400 cursor-pointer">
                Dividir pagamento
                <flux:switch data-pdv-toggle="split" wire:model.live="isSplitPayment" aria-label="Dividir pagamento" :disabled="$this->hasApprovedSplitParts()" />
            </label>
        @endif
    </div>

    @if (! $isSplitPayment)
        <flux:radio.group wire:model.live="paymentMethod" variant="segmented" class="w-full">
            @foreach (['cash', 'pix', 'credit_card', 'staff'] as $method)
                {{-- Pedido do totem não vira consumo de funcionário (preço e dono fixos no servidor). --}}
                @if (in_array($method, $availableMethods, true) && ! ($method === 'staff' && ($hideStaff ?? false)))
                    <flux:radio :value="$method" :label="$methodLabels[$method]" data-pdv-method="{{ $method }}" />
                @endif
            @endforeach
        </flux:radio.group>
        <p class="flex flex-wrap gap-x-3 text-xs text-neutral-500 dark:text-neutral-400 [@media(pointer:coarse)]:hidden">
            @foreach (['cash' => 'F7', 'pix' => 'F8', 'credit_card' => 'F9'] as $method => $shortcutKey)
                @if (in_array($method, $availableMethods, true))
                    <span><x-pdv.kbd>{{ $shortcutKey }}</x-pdv.kbd> {{ $methodLabels[$method] }}</span>
                @endif
            @endforeach
        </p>

        @if (in_array($paymentMethod, ['credit_card', 'pix'], true))
            @php
                $isPix = $paymentMethod === 'pix';
                $channelProperty = $isPix ? 'pixChannel' : 'cardChannel';
                $canUseTerminal = $this->supportsIntegratedCharge() && $this->integratedTerminals->isNotEmpty();
            @endphp
            <div class="pt-3 space-y-3">
                @if ($canUseTerminal)
                    <flux:radio.group wire:key="channel-{{ $paymentMethod }}" wire:model.live="{{ $channelProperty }}" variant="segmented" class="w-full" aria-label="{{ $isPix ? 'Como receber o Pix' : 'Como cobrar o cartão' }}">
                        <flux:radio value="integrated" label="Maquininha integrada" />
                        <flux:radio value="manual" label="{{ $isPix ? 'Já recebi o Pix' : 'Registrar manualmente' }}" />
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
                <flux:label class="text-xs font-semibold">Valor recebido</flux:label>
                <flux:input
                    id="pdv-cash-received-input"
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
    @else
        @include('livewire.admin.pdv._split-parts')
    @endif
</div>

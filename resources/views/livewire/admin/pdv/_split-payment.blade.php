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
                <flux:switch wire:model.live="isSplitPayment" aria-label="Dividir pagamento" />
            </label>
        @endif
    </div>

    @if (! $isSplitPayment)
        <flux:radio.group wire:model.live="paymentMethod" variant="segmented" class="w-full">
            @foreach (['cash', 'pix', 'credit_card', 'staff'] as $method)
                {{-- Pedido do totem não vira consumo de funcionário (preço e dono fixos no servidor). --}}
                @if (in_array($method, $availableMethods, true) && ! ($method === 'staff' && ($hideStaff ?? false)))
                    <flux:radio :value="$method" :label="$methodLabels[$method]" />
                @endif
            @endforeach
        </flux:radio.group>

        @if ($paymentMethod === 'credit_card')
            <div class="pt-3 space-y-3">
                @if ($this->supportsIntegratedCharge() && $this->integratedTerminals->isNotEmpty())
                    <flux:radio.group wire:model.live="cardChannel" variant="segmented" class="w-full" aria-label="Como cobrar o cartão">
                        <flux:radio value="integrated" label="Maquininha integrada" />
                        <flux:radio value="manual" label="Registrar manualmente" />
                    </flux:radio.group>

                    @if ($cardChannel === 'integrated')
                        @if ($this->integratedTerminals->count() > 1)
                            <flux:select wire:model.live="cardTerminalId" size="sm" aria-label="Maquininha">
                                @foreach ($this->integratedTerminals as $terminal)
                                    <flux:select.option :value="$terminal->id">{{ $terminal->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                            O valor vai direto para a maquininha. O pedido fecha quando ela aprovar a cobrança.
                        </p>
                    @endif
                @endif

                @if ($failedCharge = $this->failedTerminalCharge)
                    @php $notSent = $failedCharge->terminal_status === 'send_failed'; @endphp
                    <div class="space-y-2 rounded-xl border border-red-200 bg-red-50 p-3 dark:border-red-500/40 dark:bg-red-500/10" role="alert">
                        <p class="text-sm font-semibold text-red-700 dark:text-red-400">
                            @if ($notSent)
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

                @include('livewire.admin.pdv._card-details-fields', [
                    'model' => 'cardDetails',
                    'card' => $cardDetails,
                    'basic' => $cardChannel === 'integrated' && $this->isIntegratedCardCharge(),
                ])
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
        <div class="space-y-2">
            @foreach ($splitPayments as $index => $part)
                <div wire:key="split-part-{{ $index }}" class="flex flex-wrap items-center gap-2 rounded-xl border border-neutral-200 p-2 dark:border-zinc-700">
                    <flux:select wire:model.live="splitPayments.{{ $index }}.method" size="sm" class="w-32 shrink-0">
                        @foreach (['cash', 'pix', 'credit_card'] as $method)
                            @if (in_array($method, $availableMethods, true))
                                <flux:select.option :value="$method">{{ $methodLabels[$method] }}</flux:select.option>
                            @endif
                        @endforeach
                    </flux:select>

                    <flux:input
                        wire:model.live.debounce.300ms="splitPayments.{{ $index }}.amount"
                        type="number"
                        step="0.01"
                        min="0"
                        placeholder="Valor"
                        class="min-w-[7rem] flex-1"
                    />

                    @if ($part['method'] === 'cash')
                        <flux:input
                            wire:model.live.debounce.300ms="splitPayments.{{ $index }}.cash_received"
                            type="number"
                            step="0.01"
                            min="0"
                            placeholder="Recebido"
                            class="w-28 shrink-0"
                        />
                    @endif

                    <label class="flex shrink-0 items-center gap-1.5 text-xs font-medium text-neutral-500 dark:text-neutral-400 cursor-pointer">
                        <flux:checkbox wire:model.live="splitPayments.{{ $index }}.paid" />
                        Pago
                    </label>

                    @if (count($splitPayments) > 2)
                        <button
                            type="button"
                            wire:click="removeSplitPart({{ $index }})"
                            title="Remover parte"
                            aria-label="Remover parte {{ $index + 1 }} do pagamento"
                            class="shrink-0 text-neutral-400 hover:text-red-600 dark:hover:text-red-400"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    @endif

                    @if ($part['method'] === 'credit_card')
                        <div class="w-full">
                            @include('livewire.admin.pdv._card-details-fields', ['model' => 'splitPayments.'.$index.'.card', 'card' => $part['card'] ?? []])
                        </div>
                    @endif

                    @if ($part['method'] === 'cash' && filled($part['cash_received'] ?? null))
                        @php
                            $partAmount = \App\Support\MoneyInput::toFloat($part['amount']);
                            $partReceived = \App\Support\MoneyInput::toFloat($part['cash_received']);
                        @endphp
                        @if ($partReceived >= $partAmount)
                            <div class="w-full bg-amber-50 border border-amber-200 rounded-xl px-3 py-1.5 dark:bg-amber-400/10 dark:border-amber-400/40">
                                <p class="text-xs text-amber-700 dark:text-amber-300 font-semibold">
                                    Troco: R$ {{ number_format($partReceived - $partAmount, 2, ',', '.') }}
                                </p>
                            </div>
                        @else
                            <p class="w-full text-xs font-semibold text-red-600 dark:text-red-400" role="alert">
                                Recebido menor que a parte em dinheiro.
                            </p>
                        @endif
                    @endif
                </div>
            @endforeach

            <button type="button" wire:click="addSplitPart" class="text-xs font-semibold text-neutral-500 hover:text-neutral-700 dark:text-neutral-400 dark:hover:text-neutral-200">
                + Adicionar parte
            </button>

            <div class="rounded-xl border border-neutral-200 bg-white p-2 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex justify-between text-neutral-500 dark:text-neutral-400">
                    <span>Total das partes</span>
                    <span class="font-semibold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($this->splitPaymentsTotal, 2, ',', '.') }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-neutral-500 dark:text-neutral-400">Falta</span>
                    <span class="font-semibold {{ abs($this->splitPaymentsRemaining) < 0.01 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400' }}">
                        R$ {{ number_format($this->splitPaymentsRemaining, 2, ',', '.') }}
                    </span>
                </div>
                <div class="mt-1 flex justify-between border-t border-neutral-100 pt-1 dark:border-zinc-800">
                    <span class="text-neutral-500 dark:text-neutral-400">Recebido (marcado como pago)</span>
                    <span class="font-semibold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($this->splitPaymentsPaidAmount, 2, ',', '.') }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-neutral-500 dark:text-neutral-400">Falta receber</span>
                    <span class="font-semibold {{ $this->splitPaymentsRemainingToCollect <= 0.01 ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400' }}">
                        R$ {{ number_format(max(0, $this->splitPaymentsRemainingToCollect), 2, ',', '.') }}
                    </span>
                </div>
            </div>
        </div>
    @endif
</div>

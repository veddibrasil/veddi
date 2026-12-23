{{-- Formulário de cartão da ativação (trait PaysActivationByCard).
     Número, validade e CVV ficam só no Alpine (card) e vão como parâmetro de submitCard(). --}}
@props(['total', 'monthly' => 0, 'delayDays' => 0, 'billingDate' => null, 'cardSuccess' => false, 'cardError' => null, 'cardProcessing' => false])

<div
        x-data="{
            card: { number: '', expiry: '', cvv: '' },
            maskCardNumber(e) {
                let v = e.target.value.replace(/\D/g, '').substring(0, 16);
                v = v.replace(/(\d{4})(?=\d)/g, '$1 ');
                e.target.value = v;
                this.card.number = v;
            },
            maskExpiry(e) {
                let v = e.target.value.replace(/\D/g, '').substring(0, 4);
                if (v.length >= 3) v = v.substring(0, 2) + '/' + v.substring(2);
                e.target.value = v;
                this.card.expiry = v;
            },
            maskCvv(e) {
                let v = e.target.value.replace(/\D/g, '').substring(0, 4);
                e.target.value = v;
                this.card.cvv = v;
            },
            maskCpfCnpj(e) {
                let v = e.target.value.replace(/\D/g, '');
                if (v.length <= 11) {
                    v = v.substring(0, 11)
                         .replace(/(\d{3})(\d)/, '$1.$2')
                         .replace(/(\d{3})(\d)/, '$1.$2')
                         .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
                } else {
                    v = v.substring(0, 14)
                         .replace(/(\d{2})(\d)/, '$1.$2')
                         .replace(/(\d{3})(\d)/, '$1.$2')
                         .replace(/(\d{3})(\d)/, '$1/$2')
                         .replace(/(\d{4})(\d{1,2})$/, '$1-$2');
                }
                e.target.value = v;
                $wire.set('cardCpfCnpj', v);
            },
            maskCep(e) {
                let v = e.target.value.replace(/\D/g, '').substring(0, 8);
                if (v.length > 5) v = v.substring(0, 5) + '-' + v.substring(5);
                e.target.value = v;
                $wire.set('cardPostalCode', v);
            },
        }"
        {{ $attributes->class('space-y-5') }}
        data-advance-scope
    >
            @if($cardSuccess)
                <div class="flex flex-col items-center gap-3 py-8 text-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-green-100">
                        <svg class="h-7 w-7 text-green-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                        </svg>
                    </div>
                    <p class="font-semibold text-zinc-800 dark:text-zinc-100">{{ $delayDays > 0 ? 'Conta ativada!' : 'Pagamento confirmado!' }}</p>
                    <p class="text-sm text-zinc-500">Entrando no seu painel...</p>
                </div>
            @else

                {{-- Erro --}}
                @if($cardError)
                    <div class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
                        <svg class="h-5 w-5 shrink-0 mt-0.5 text-red-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                        </svg>
                        <span>{{ $cardError }}</span>
                    </div>
                @endif

                {{-- Número do cartão --}}
                <div>
                    <flux:input
                        name="cardNumber"
                        x-on:input="maskCardNumber($event)"
                        x-advance-at.card
                        label="Número do cartão"
                        placeholder="0000 0000 0000 0000"
                        maxlength="19"
                        inputmode="numeric"
                        autocomplete="cc-number"
                    />
                </div>

                {{-- Validade e CVV --}}
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <flux:input
                            name="cardExpiry"
                            x-on:input="maskExpiry($event)"
                            x-advance-at="4"
                            label="Validade"
                            placeholder="MM/AA"
                            maxlength="5"
                            inputmode="numeric"
                            autocomplete="cc-exp"
                        />
                    </div>
                    <div>
                        <flux:input
                            name="cardCvv"
                            x-on:input="maskCvv($event)"
                            label="CVV"
                            placeholder="123"
                            maxlength="4"
                            inputmode="numeric"
                            autocomplete="cc-csc"
                            type="password"
                            viewable
                        />
                    </div>
                </div>

                {{-- Nome no cartão --}}
                <div>
                    <flux:input
                        wire:model="cardHolderName"
                        x-on:input="$wire.set('cardHolderName', $event.target.value.toUpperCase()); $event.target.value = $event.target.value.toUpperCase()"
                        label="Nome conforme no cartão"
                        placeholder="NOME SOBRENOME"
                        autocomplete="cc-name"
                    />
                </div>

                <hr class="border-zinc-100">
                <p class="text-xs text-zinc-400 -mt-2">Dados do titular para cobrança</p>

                {{-- CPF/CNPJ --}}
                <div>
                    <flux:input
                        wire:model="cardCpfCnpj"
                        x-on:input="maskCpfCnpj($event)"
                        label="CPF ou CNPJ do titular"
                        placeholder="000.000.000-00"
                        maxlength="18"
                        inputmode="numeric"
                    />
                </div>

                {{-- CEP e Número --}}
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <flux:input
                            wire:model="cardPostalCode"
                            x-on:input="maskCep($event)"
                            x-advance-at="8"
                            label="CEP"
                            placeholder="00000-000"
                            maxlength="9"
                            inputmode="numeric"
                        />
                    </div>
                    <div>
                        <flux:input
                            wire:model="cardAddressNumber"
                            label="Número"
                            placeholder="123"
                        />
                    </div>
                </div>

                {{-- Botão pagar --}}
                <button
                    type="button"
                    x-on:click="$wire.submitCard({ number: card.number, expiry: card.expiry, cvv: card.cvv })"
                    wire:target="submitCard"
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-75 cursor-not-allowed"
                    @if($cardProcessing) disabled @endif
                    class="w-full flex items-center justify-center gap-2 rounded-xl px-6 py-3 text-sm font-bold text-white shadow-sm transition-all duration-200 disabled:opacity-75"
                    style="background: linear-gradient(135deg, #5c0079, #7A00A3);"
                >
                    <span wire:loading.remove wire:target="submitCard">
                        <svg class="h-4 w-4 inline mr-1" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z" />
                        </svg>
                        @if ($delayDays > 0)
                            Ativar agora (R$ 0,00 hoje)
                        @else
                            Pagar R$ {{ number_format($total, 2, ',', '.') }}
                        @endif
                    </span>
                    <span wire:loading wire:target="submitCard" class="flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4z"/>
                        </svg>
                        Processando...
                    </span>
                </button>

                @if($delayDays > 0 && $billingDate)
                    <p class="text-center text-xs text-zinc-500 dark:text-zinc-400">
                        Cobrança em {{ $delayDays }} dias ({{ $billingDate }}): R$ {{ number_format($total, 2, ',', '.') }}. Depois, R$ {{ number_format($monthly, 2, ',', '.') }}/mês.
                    </p>
                @elseif($monthly > 0)
                    <p class="text-center text-xs text-zinc-500 dark:text-zinc-400">
                        A partir do 2º mês: R$ {{ number_format($monthly, 2, ',', '.') }}/mês
                    </p>
                @endif

                <p class="text-center text-xs text-zinc-400 flex items-center justify-center gap-1">
                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                    </svg>
                    Pagamento processado com segurança via Asaas
                </p>

            @endif
</div>

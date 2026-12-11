{{-- Pagamento dividido: uma ficha curta por pagamento. Abre ao meio; digitando um valor, os outros se ajustam.
     Cartão e Pix na maquininha integrada é cobrado em sequência pelo botão principal. Incluída por _split-payment. --}}
@php
    $brl = fn (float $value) => 'R$ '.number_format($value, 2, ',', '.');
    $isTab = $this instanceof \App\Livewire\Admin\Pdv\TabTerminal;
    $hasApproved = $this->hasApprovedSplitParts();
    $terminals = $this->splitChargeAvailable() ? $this->integratedTerminals : collect();
    $remaining = $this->splitPaymentsRemaining;
@endphp

{{-- Ao ligar a divisão: leva o bloco para a tela e seleciona o 1º valor, é só digitar.
     activePart = ficha destacada (última com foco): F7/F8/F9/F4 e Alt+R valem para ela (pdv-app.js). --}}
<div class="space-y-2" data-test="split-payment"
     x-data="{ activePart: null }" x-init="$nextTick(() => { $el.parentElement.scrollIntoView({ block: 'start' }); const first = $el.querySelector('input[data-split-amount]'); first?.focus({ preventScroll: true }); first?.select(); })">
    @if (! $isTab && $terminals->isNotEmpty())
        <div class="space-y-1 rounded-lg bg-amber-50 p-3 dark:bg-amber-900/20">
            <flux:checkbox wire:model.live="confirmEachSplitCharge" label="Confirmar cada pessoa antes da próxima cobrança" />
            <p class="text-xs text-neutral-600 dark:text-neutral-300">Após a aprovação, escolha a forma da próxima pessoa e aperte F10. Valores manuais serão registrados ao concluir.</p>
        </div>
    @endif
    @if ($hasApproved)
        <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-400/10 dark:text-amber-300" role="status">
            Parte já aprovada: receba o restante sem mudar itens ou desconto.
        </p>
    @endif

    @foreach ($splitPayments as $index => $part)
        @php
            $charge = $this->splitPartCharge($part);
            $approved = $charge?->status === 'paid';
            $integrated = $this->splitPartIsIntegrated($part);
            $failed = $integrated && $charge?->status === 'failed';
            $partAmount = \App\Support\MoneyInput::toFloat($part['amount']);
            $isCard = $part['method'] === 'credit_card';
        @endphp
        <div wire:key="split-part-{{ $part['key'] ?? $index }}"
             @if (! $approved)
                 data-pdv-split-part
                 x-on:focusin="activePart = {{ $index }}"
                 x-bind:data-split-active="activePart === {{ $index }} ? '' : null"
                 x-bind:class="{ 'ring-2 ring-amber-400 dark:ring-amber-500': activePart === {{ $index }} }"
             @endif
             @class([
            'rounded-xl border p-2 space-y-2',
            'border-green-300 bg-green-50 dark:border-green-700/60 dark:bg-green-900/20' => $approved,
            'border-red-300 dark:border-red-500/50' => $failed,
            'border-neutral-200 dark:border-zinc-700' => ! $approved && ! $failed,
        ])>
            @if ($approved)
                <p class="flex flex-wrap items-center justify-between gap-2 px-1 text-sm">
                    <span class="font-bold text-green-700 dark:text-green-400">✓ Aprovado na maquininha</span>
                    <span class="font-semibold text-neutral-800 dark:text-neutral-100">
                        {{ match ($charge->card_type) { 'debit' => 'Débito', 'pix' => 'Pix', default => 'Crédito'.((int) $charge->installments > 1 ? ' '.$charge->installments.'x' : '') } }} · {{ $brl((float) $charge->amount) }}
                    </span>
                </p>
            @else
                <div class="flex flex-wrap items-center gap-2">
                    <flux:radio.group wire:model.live="splitPayments.{{ $index }}.method" variant="segmented" class="min-w-[15rem] flex-1" aria-label="Forma do pagamento {{ $index + 1 }}">
                        @foreach (['cash', 'pix', 'credit_card'] as $method)
                            @if (in_array($method, $availableMethods, true))
                                <flux:radio :value="$method" data-pdv-method="{{ $method }}">{{ $methodLabels[$method] }} <x-pdv.kbd>{{ $methodKeys[$method] }}</x-pdv.kbd></flux:radio>
                            @endif
                        @endforeach
                    </flux:radio.group>

                    <div class="flex min-w-[9rem] flex-1 items-center gap-1">
                        <span class="text-sm font-semibold text-neutral-500 dark:text-neutral-400" aria-hidden="true">R$</span>
                        <flux:input wire:model.live.debounce.300ms="splitPayments.{{ $index }}.amount" type="number" step="0.01" min="0" inputmode="decimal"
                                    placeholder="0,00" aria-label="Valor do pagamento {{ $index + 1 }}" data-split-amount x-on:focus="$el.select()" />
                        {{-- Valor desigual: um toque joga a diferença na parte de quem vai completar. --}}
                        @if (abs($remaining) >= 0.005 && round($partAmount, 2) + $remaining > 0.004)
                            <flux:button size="sm" wire:click="fillSplitRemaining({{ $index }})" data-pdv-press="split-fill" aria-label="{{ $remaining > 0 ? 'Somar o que falta' : 'Tirar o que passou' }} no pagamento {{ $index + 1 }}">
                                {{ $remaining > 0 ? '+' : '−' }} {{ number_format(abs($remaining), 2, ',', '.') }} <x-pdv.kbd>Alt+R</x-pdv.kbd>
                            </flux:button>
                        @endif
                        @if (count($splitPayments) > 2)
                            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeSplitPart({{ $index }})" aria-label="Remover pagamento {{ $index + 1 }}" />
                        @endif
                    </div>
                </div>

                @if ($part['method'] === 'cash')
                    @php
                        $given = filled($part['cash_received'] ?? null) ? \App\Support\MoneyInput::toFloat($part['cash_received']) : null;
                    @endphp
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:input wire:model.live.debounce.300ms="splitPayments.{{ $index }}.cash_received" type="number" step="0.01" min="0" inputmode="decimal"
                                    placeholder="Valor entregue (troco) · F7" aria-label="Valor recebido em dinheiro" class="max-w-[14rem]" data-split-cash />
                        @if ($given !== null && $given - $partAmount > 0.009)
                            <span class="text-base font-bold text-amber-700 dark:text-amber-300">Troco: {{ $brl($given - $partAmount) }}</span>
                        @elseif ($given !== null && $given < $partAmount - 0.009)
                            <span class="text-xs font-semibold text-red-600 dark:text-red-400" role="alert">Menor que o valor em dinheiro.</span>
                        @endif
                    </div>
                @endif

                @if ($failed)
                    <p class="rounded-lg bg-red-50 px-3 py-2 text-sm font-semibold text-red-700 dark:bg-red-500/10 dark:text-red-400" role="alert">
                        {{ $charge->terminal_status === 'declined' ? 'Recusado: '.($charge->terminal_message ?? 'sem motivo informado') : ($charge->terminal_message ?? 'Cobrança não concluída.') }}
                    </p>
                @endif

                @if ($part['method'] === 'pix' && $terminals->isNotEmpty())
                    <label class="flex cursor-pointer items-center gap-2 px-1 text-xs text-neutral-500 dark:text-neutral-400">
                        <input type="checkbox" class="size-4 rounded border-neutral-300 dark:border-zinc-600 dark:bg-zinc-800"
                               @checked(($part['pix_channel'] ?? 'manual') === 'manual')
                               x-on:change="$wire.set('splitPayments.{{ $index }}.pix_channel', $event.target.checked ? 'manual' : 'integrated')">
                        Já recebi o Pix (não enviar à maquininha)
                    </label>
                @endif

                @if ($isCard)
                    @include('livewire.admin.pdv._card-details-fields', ['model' => 'splitPayments.'.$index.'.card', 'card' => $part['card'] ?? [], 'basic' => $integrated, 'compact' => true])

                    @if ($terminals->isNotEmpty())
                        <label class="flex cursor-pointer items-center gap-2 px-1 text-xs text-neutral-500 dark:text-neutral-400">
                            <input type="checkbox" class="size-4 rounded border-neutral-300 dark:border-zinc-600 dark:bg-zinc-800"
                                   @checked(($part['channel'] ?? 'integrated') === 'manual')
                                   x-on:change="$wire.set('splitPayments.{{ $index }}.channel', $event.target.checked ? 'manual' : 'integrated')">
                            Já passei por fora (não enviar à maquininha)
                        </label>
                    @endif
                @endif

                {{-- Mesa: cada pessoa paga a sua; a marcação só ajuda a acompanhar. --}}
                @if ($isTab)
                    <flux:checkbox wire:model.live="splitPayments.{{ $index }}.paid" label="Recebido" />
                @endif
            @endif
        </div>
    @endforeach

    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:button size="sm" variant="ghost" icon="plus" wire:click="addSplitPart" data-pdv-press="split-add">Pessoa / forma <x-pdv.kbd>Alt+=</x-pdv.kbd></flux:button>

        @if ($terminals->count() > 1)
            <flux:select wire:model.live="cardTerminalId" size="sm" class="max-w-[12rem]" aria-label="Maquininha">
                @foreach ($terminals as $terminal)
                    <flux:select.option :value="$terminal->id">{{ $terminal->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif

        @unless ($hasApproved)
            <div class="flex items-center gap-1" role="group" aria-label="Dividir igualmente">
                <span class="text-xs text-neutral-500 dark:text-neutral-400">Partes iguais</span>
                @foreach ([2, 3, 4] as $people)
                    <flux:button size="sm" wire:click="splitEqually({{ $people }})" data-pdv-split-equal="{{ $people }}" aria-label="Dividir igualmente em {{ $people }}">
                        {{-- Venda direta: Alt+2/3 são tipo do pedido, só Alt+4 divide. --}}
                        {{ $people }}@if ($isTab || $people === 4) <x-pdv.kbd>Alt+{{ $people }}</x-pdv.kbd>@endif
                    </flux:button>
                @endforeach
            </div>
        @endunless
    </div>

    {{-- Só aparece quando há o que corrigir: fechando o total, o botão principal já diz o próximo passo. --}}
    @if (abs($remaining) >= 0.005)
        <p class="rounded-lg bg-red-50 px-3 py-2 text-sm font-semibold text-red-700 dark:bg-red-500/10 dark:text-red-400" role="status" aria-live="polite">
            @if ($remaining > 0)
                Falta {{ $brl($remaining) }}
            @else
                Passou {{ $brl(abs($remaining)) }} do total
            @endif
        </p>
    @endif

    @if ($isTab)
        @php $received = (float) collect($splitPayments)->where('paid', true)->sum(fn ($part) => \App\Support\MoneyInput::toFloat($part['amount'])); @endphp
        @if ($received > 0)
            <p class="text-xs font-medium text-neutral-600 dark:text-neutral-300">
                Recebido {{ $brl($received) }} · falta {{ $brl(max(0, $this->cartTotalAfterDiscount - $received)) }}
            </p>
        @endif
    @endif
</div>

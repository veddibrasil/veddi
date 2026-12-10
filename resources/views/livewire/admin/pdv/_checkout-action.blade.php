{{-- Botão principal do checkout. O rótulo diz o que vai acontecer no split com maquininha. $action = chamada Livewire. --}}
@php
    $label = $actionLabel ?? 'Confirmar';

    if ($isSplitPayment) {
        $charges = collect($splitPayments)->filter(fn ($part) => $this->splitPartIsIntegrated($part) && ! $this->splitPartIsApproved($part));
        if ($this->confirmEachSplitCharge ?? false) {
            $charges = $charges->take(1);
        }
        $total = (float) $charges->sum(fn ($part) => \App\Support\MoneyInput::toFloat($part['amount']));

        if ($total > 0) {
            $label = 'Cobrar R$ '.number_format($total, 2, ',', '.').($charges->count() > 1 ? ' em '.$charges->count().($charges->contains('method', 'pix') ? ' cobranças' : ' cartões') : ' na maquininha');
        } elseif ($this->hasApprovedSplitParts()) {
            $label = 'Concluir venda';
        }
    }
@endphp
<flux:button
    id="pdv-confirm-order-btn"
    x-on:click="$wire.{{ $action }}(document.getElementById('pdv-cash-received-input')?.value ?? null)"
    variant="primary"
    size="base"
    class="!h-auto min-h-10 !whitespace-normal py-2"
    wire:loading.attr="disabled"
    :disabled="$isSplitPayment && abs($this->splitPaymentsRemaining) >= 0.005"
>
    <span wire:loading.remove>{{ $label }} <x-pdv.kbd>F10</x-pdv.kbd></span>
    <span wire:loading>Processando...</span>
</flux:button>

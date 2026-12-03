{{-- Dados do cartão registrados na maquininha. $model = caminho do array no Livewire (ex.: cardDetails ou splitPayments.0.card). --}}
@php
    // Maquininha integrada: a máquina devolve NSU e autorização, então o PDV só pede tipo e parcelas.
    $mode = ! empty($basic) ? \App\DTOs\CardPaymentDetails::MODE_BASIC : $this->cardDetailsMode;
    $isDebit = ($card['type'] ?? 'credit') === 'debit';
    $brands = \App\DTOs\CardPaymentDetails::BRANDS;
    $maxInstallments = \App\DTOs\CardPaymentDetails::MAX_INSTALLMENTS;
    $idPrefix = str_replace(['.', '[', ']'], '-', $model);
@endphp

@php $compact = ! empty($compact); @endphp
<div @class([
    'rounded-xl border border-neutral-200 bg-neutral-50/60 p-2 dark:border-zinc-700 dark:bg-zinc-900/40' => ! $compact,
    'space-y-2',
]) id="{{ $idPrefix }}-card">
    <div @class(['flex flex-wrap items-center gap-2' => $compact, 'space-y-2' => ! $compact])>
    <flux:radio.group wire:model.live="{{ $model }}.type" variant="segmented" size="sm" :class="$compact ? 'min-w-[11rem] flex-1' : 'w-full'" aria-label="Tipo de cartão">
        <flux:radio value="credit" label="Crédito" />
        <flux:radio value="debit" label="Débito" />
    </flux:radio.group>

    @if (! $isDebit)
        {{-- Respiro entre Crédito/Débito e as parcelas, para não tocar a opção errada. --}}
        <div @class(['pt-4' => ! $compact, 'min-w-[8rem] flex-1' => $compact])>
            <flux:select wire:model="{{ $model }}.installments" size="sm" aria-label="Parcelas" id="{{ $idPrefix }}-installments">
                @for ($i = 1; $i <= $maxInstallments; $i++)
                    <flux:select.option :value="$i">{{ $i }}x{{ $i === 1 ? ' à vista' : '' }}</flux:select.option>
                @endfor
            </flux:select>
        </div>
    @endif
    </div>

    @if (in_array($mode, [\App\DTOs\CardPaymentDetails::MODE_BRAND, \App\DTOs\CardPaymentDetails::MODE_FULL], true))
        <flux:select wire:model="{{ $model }}.brand" size="sm" aria-label="Bandeira" id="{{ $idPrefix }}-brand">
            <flux:select.option value="">Bandeira</flux:select.option>
            @foreach ($brands as $code => $label)
                <flux:select.option :value="$code">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>
    @endif

    @if ($mode === \App\DTOs\CardPaymentDetails::MODE_FULL)
        <div class="grid grid-cols-2 gap-2">
            <flux:input wire:model="{{ $model }}.nsu" size="sm" placeholder="NSU" maxlength="35" aria-label="NSU" id="{{ $idPrefix }}-nsu" />
            <flux:input wire:model="{{ $model }}.auth_code" size="sm" placeholder="Autorização" maxlength="64" aria-label="Código de autorização" id="{{ $idPrefix }}-auth" />
        </div>
        @php $nsuWarning = $this->cardNsuDuplicateWarning($card); @endphp
        @if ($nsuWarning)
            <p class="text-xs font-semibold text-amber-700 dark:text-amber-400" role="status">{{ $nsuWarning }}</p>
        @endif
    @endif
</div>

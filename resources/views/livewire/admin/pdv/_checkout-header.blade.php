{{-- Cabeçalho comum da venda direta e do fechamento de mesas/comandas. --}}
<div class="shrink-0 border-b border-neutral-100 px-4 py-3 dark:border-zinc-800">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div @class(['flex min-w-0 flex-1 items-center gap-3', 'basis-full sm:basis-0' => $checkoutCompact ?? false])>
            <flux:button wire:click="backToCatalog" variant="ghost" icon="arrow-left" size="sm" class="shrink-0" aria-label="Voltar para o catálogo" />
            <div class="min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-wider text-neutral-500 dark:text-neutral-400">Checkout</p>
                <h2 id="pdv-checkout-title" class="break-words text-lg font-black text-neutral-900 dark:text-neutral-100">{{ $checkoutTitle }}</h2>
            </div>
        </div>
        @include('livewire.admin.pdv._shortcuts-help', [
            'context' => $checkoutContext ?? 'checkout',
            'orderType' => $checkoutOrderType ?? false,
            'hideStaff' => $checkoutHideStaff ?? false,
        ])
        <div class="shrink-0 text-right">
            @if (($checkoutPaid ?? 0) > 0)
                <p class="text-[11px] text-neutral-500">Total R$ {{ number_format($this->cartTotalAfterDiscount + $checkoutPaid, 2, ',', '.') }} · Pago R$ {{ number_format($checkoutPaid, 2, ',', '.') }}</p>
                <p class="text-[11px] font-semibold uppercase tracking-wider text-amber-700 dark:text-amber-300">Saldo</p>
            @else
                <p class="text-[11px] font-semibold uppercase tracking-wider text-neutral-500 dark:text-neutral-400">Total</p>
            @endif
            <p class="text-xl font-black text-neutral-900 dark:text-neutral-100">R$ {{ number_format($this->cartTotalAfterDiscount, 2, ',', '.') }}</p>
        </div>
    </div>
    <div data-pdv-focus-guide class="mt-2 rounded-lg border border-purple-200 bg-purple-50 px-3 py-2 text-purple-950 dark:border-purple-700 dark:bg-purple-950 dark:text-purple-100">
        <div class="flex items-center justify-between gap-3">
            <p class="min-w-0 break-words text-xs"><span class="font-bold">Em foco:</span> <span x-text="checkoutFocusLabel"></span></p>
            <button type="button" x-on:click="advanceCheckoutFocus($el.closest('[data-pdv-modal]'))" class="min-h-9 shrink-0 rounded-md border border-purple-400 px-2 text-xs font-bold dark:border-purple-500">Próximo campo</button>
        </div>
        <p class="mt-1 text-xs">Tab ou Enter nos campos avança. Para receber, use o botão de confirmação ou F10.</p>
    </div>
</div>

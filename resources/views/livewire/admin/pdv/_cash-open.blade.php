{{-- Tela de abertura de caixa (step = open_cash): troco inicial e nome do terminal. Incluída por terminal.blade.php (mesmo escopo de variáveis e $this do componente). --}}
<div data-pdv-cash-form class="pdv-cash-form flex-1 flex items-center justify-center p-8"
     x-init="$nextTick(() => { if (window.matchMedia('(pointer: fine)').matches) $el.querySelector('[data-pdv-cash-amount]')?.focus() })">
    <div class="w-full max-w-sm space-y-5">
        <div class="text-center">
            <div class="mx-auto size-16 rounded-full bg-amber-100 flex items-center justify-center dark:bg-amber-900/40 mb-4">
                <flux:icon.banknotes class="size-8 text-amber-500 dark:text-amber-400" />
            </div>
            <h2 class="text-xl font-bold text-neutral-800 dark:text-neutral-100">Abrir caixa</h2>
            <p class="text-sm text-neutral-500 dark:text-neutral-400 mt-1">Informe o troco inicial e identifique este terminal.</p>
        </div>

        <div class="space-y-3">
            <div class="space-y-2">
                <flux:label>Nome do terminal (opcional)</flux:label>
                <flux:input
                    aria-label="Nome do terminal" wire:model="terminalName"
                    x-on:keydown.enter.prevent="$el.closest('[data-pdv-cash-form]').querySelector('[data-pdv-cash-amount]')?.focus()"
                    placeholder="Ex: Caixa 1, PDV Balcão..."
                />
                <p class="text-xs text-neutral-500 dark:text-neutral-400">Útil quando há múltiplos caixas na mesma filial.</p>
            </div>

            <div class="space-y-2">
                <flux:label>Valor de abertura (troco inicial)</flux:label>
                <flux:input
                    aria-label="Valor de abertura" wire:model="openingAmountInput"
                    data-pdv-cash-amount
                    x-on:keydown.enter.prevent="if ($el.reportValidity()) $el.closest('[data-pdv-cash-form]').querySelector('[data-pdv-cash-confirm]')?.focus()"
                    placeholder="R$ 0,00"
                    type="number"
                    step="0.01"
                    min="0"
                />
                @error('openingAmountInput')
                    <p class="text-xs text-red-600 dark:text-red-400" role="alert">{{ $message }}</p>
                @enderror
                <p class="text-xs text-neutral-500 dark:text-neutral-400">Deixe em branco se o caixa começa sem troco.</p>
            </div>
        </div>

        <p class="text-xs text-neutral-600 dark:text-neutral-300">Tab muda de campo. Enter no valor leva ao botão; confirme nele para abrir o caixa.</p>
        <flux:button data-pdv-cash-confirm wire:click="openCashSession" wire:loading.attr="disabled" wire:target="openCashSession" variant="primary" size="base" class="w-full">
            Abrir caixa e começar
        </flux:button>
    </div>
</div>

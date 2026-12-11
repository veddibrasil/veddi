<div class="space-y-4">
    @if ($this->tabPaymentSiblings->count() > 1)
        <nav aria-label="Comandas desta mesa" class="space-y-2">
            <p class="text-sm font-bold">Recebendo nesta comanda</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" wire:click="switchTabCheckoutToTable" data-pdv-press="checkout-table" aria-keyshortcuts="Alt+0" wire:loading.attr="disabled"
                    @disabled($this->pendingTabPayment?->status === 'pending')
                    class="min-h-11 rounded-lg border border-neutral-300 px-3 py-2 text-sm font-bold focus-visible:outline focus-visible:outline-2 dark:border-neutral-600">Mesa inteira <x-pdv.kbd>Alt+0</x-pdv.kbd></button>
                @foreach ($this->tabPaymentSiblings as $sibling)
                    <button type="button" data-pdv-scope-tab wire:key="receipt-tab-{{ $sibling->id }}"
                        wire:click="switchTabPaymentOrder({{ $sibling->id }})" wire:loading.attr="disabled"
                        aria-pressed="{{ $tabPaymentOrderId === $sibling->id ? 'true' : 'false' }}"
                        @disabled($this->pendingTabPayment?->status === 'pending')
                        class="min-h-11 rounded-lg border px-3 py-2 text-left text-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-700 {{ $tabPaymentOrderId === $sibling->id ? 'border-purple-700 bg-purple-50 text-purple-900 dark:bg-purple-950 dark:text-purple-100' : 'border-neutral-300 dark:border-neutral-600' }}">
                        <span class="block font-bold">{{ $sibling->table_label }}</span>
                        <span>Saldo R$ {{ number_format($sibling->tabBalance(), 2, ',', '.') }}</span>
                    </button>
                @endforeach
            </div>
            <p class="text-xs text-neutral-600 dark:text-neutral-300"><span class="font-semibold">Alt+← / Alt+→: trocar comanda.</span> Trocar de comanda limpa a seleção ainda não recebida. Os pagamentos confirmados permanecem.</p>
        </nav>
    @endif

    @if ($tabPaymentFeedback)
        <p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm font-semibold text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100">{{ $tabPaymentFeedback }}</p>
    @endif

    @if (! $this->pendingTabPayment)
        <flux:radio.group wire:model.live="tabPaymentMode" variant="segmented" label="Como receber?" class="w-full flex-wrap">
            <flux:radio value="all" data-pdv-press="checkout-all" aria-keyshortcuts="Alt+Q">Quitar comanda <x-pdv.kbd>Alt+Q</x-pdv.kbd></flux:radio>
            <flux:radio value="items" data-pdv-press="checkout-items" aria-keyshortcuts="Alt+I">Escolher produtos <x-pdv.kbd>Alt+I</x-pdv.kbd></flux:radio>
            <flux:radio value="value" data-pdv-press="checkout-value" aria-keyshortcuts="Alt+G">Informar valor <x-pdv.kbd>Alt+G</x-pdv.kbd></flux:radio>
        </flux:radio.group>
        @if ($tabPaymentMode === 'items')
            <p id="tab-items-help" class="text-sm text-neutral-600 dark:text-neutral-300">Marque o que esta pessoa consumiu. Para compartilhar um produto, informe entre quantas pessoas dividir.</p>
            <p class="text-xs text-neutral-600 dark:text-neutral-300">Os valores incluem o rateio de taxas e descontos. Pagamentos anteriores por valor abatem o saldo proporcionalmente.</p>
            <div class="space-y-2" aria-describedby="tab-items-help">
                @forelse ($this->tabPaymentItems as $item)
                    <fieldset wire:key="receipt-item-{{ $item['id'] }}" class="rounded-lg border border-neutral-300 p-3 dark:border-neutral-600" @disabled($item['remaining_cents'] <= 0)>
                        <legend class="px-1 text-sm font-bold">{{ $item['name'] }} · {{ $item['quantity'] }} un.</legend>
                        @if ($item['remaining_cents'] > 0)
                            <label class="flex min-h-11 cursor-pointer items-center gap-3">
                                <input type="checkbox" wire:model.live="tabItemSelections.{{ $item['id'] }}.selected" class="size-5 accent-purple-800" />
                                <span class="text-sm">Selecionar {{ $item['name'] }} · disponível R$ {{ number_format($item['remaining_cents'] / 100, 2, ',', '.') }}</span>
                            </label>
                            @if ($tabItemSelections[$item['id']]['selected'] ?? false)
                                <div class="mt-2 grid grid-cols-2 gap-3">
                                    <flux:input wire:model.live.blur="tabItemSelections.{{ $item['id'] }}.quantity" label="Quantidade" type="number" min="1" max="{{ $item['quantity'] }}" step="1" />
                                    <flux:input wire:model.live.blur="tabItemSelections.{{ $item['id'] }}.people" label="Dividir entre pessoas" type="number" min="1" max="99" step="1" />
                                </div>
                            @endif
                        @else
                            <p class="text-sm text-neutral-600 dark:text-neutral-300">Sem saldo disponível para receber.</p>
                        @endif
                    </fieldset>
                @empty
                    <p class="text-sm">Esta comanda não tem produtos. Use Informar valor quando houver saldo de taxas.</p>
                @endforelse
            </div>
        @endif
        @if ($tabPaymentMode !== 'all' && $this->cartTotalAfterDiscount > 0)
            <flux:input wire:model="tabPayerName" label="Quem está pagando? (opcional)" maxlength="80" placeholder="Nome para identificar no histórico" />
        @endif
    @endif
</div>

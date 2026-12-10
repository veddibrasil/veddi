<div class="space-y-3">
    <flux:radio.group wire:model.live="tablePaymentMode" variant="segmented" label="Como receber esta pessoa?" class="w-full flex-wrap">
        <flux:radio value="value" data-pdv-press="checkout-value" aria-keyshortcuts="Alt+G">Informar valor <x-pdv.kbd>Alt+G</x-pdv.kbd></flux:radio>
        <flux:radio value="items" data-pdv-press="checkout-items" aria-keyshortcuts="Alt+I">Escolher produtos <x-pdv.kbd>Alt+I</x-pdv.kbd></flux:radio>
    </flux:radio.group>
    @if ($tablePaymentMode === 'items')
        <p id="table-items-help" class="text-sm text-neutral-700 dark:text-neutral-200">Marque produtos de qualquer comanda desta mesa. Todos serão recebidos em uma única cobrança, com o registro separado por comanda.</p>
        <p class="text-xs text-neutral-600 dark:text-neutral-300">Os valores incluem taxas, descontos e recebimentos anteriores. Para compartilhar um produto, informe entre quantas pessoas dividir. Só as comandas quitadas serão fechadas.</p>
        <div class="space-y-4" aria-describedby="table-items-help">
            @foreach ($this->tableItemGroups as $group)
                <section wire:key="table-receipt-tab-{{ $group['id'] }}" aria-labelledby="table-receipt-tab-{{ $group['id'] }}" class="space-y-2 rounded-xl border border-neutral-300 p-3 dark:border-neutral-600">
                    <h3 id="table-receipt-tab-{{ $group['id'] }}" class="text-sm font-black">{{ $group['label'] }}</h3>
                    @forelse ($group['items'] as $item)
                        <fieldset data-pdv-table-item="{{ $item['id'] }}" wire:key="table-receipt-item-{{ $item['id'] }}" class="rounded-lg border border-neutral-200 p-2 dark:border-neutral-700" @disabled($item['remaining_cents'] <= 0)>
                            <legend class="px-1 text-sm font-semibold">{{ $item['name'] }} · {{ $item['quantity'] }} un.</legend>
                            @if ($item['remaining_cents'] > 0)
                                <label class="flex min-h-11 cursor-pointer items-center gap-3">
                                    <input type="checkbox" wire:model.live="tableItemSelections.{{ $group['id'] }}.{{ $item['id'] }}.selected" class="size-5 accent-purple-800" />
                                    <span class="text-sm">Selecionar {{ $item['name'] }} · disponível R$ {{ number_format($item['remaining_cents'] / 100, 2, ',', '.') }}</span>
                                </label>
                                @if ($tableItemSelections[$group['id']][$item['id']]['selected'] ?? false)
                                    <div class="mt-2 grid grid-cols-2 gap-3">
                                        <flux:input wire:model.live.blur="tableItemSelections.{{ $group['id'] }}.{{ $item['id'] }}.quantity" label="Quantidade" type="number" min="1" max="{{ $item['quantity'] }}" step="1" />
                                        <flux:input wire:model.live.blur="tableItemSelections.{{ $group['id'] }}.{{ $item['id'] }}.people" label="Dividir entre pessoas" type="number" min="1" max="99" step="1" />
                                    </div>
                                @endif
                            @else
                                <p class="text-sm text-neutral-600 dark:text-neutral-300">Sem saldo disponível para receber.</p>
                            @endif
                        </fieldset>
                    @empty
                        <p class="text-sm">Sem produtos. Use Informar valor para receber saldo de taxas.</p>
                    @endforelse
                </section>
            @endforeach
        </div>
        <flux:input wire:model="tablePayerName" label="Quem está pagando? (opcional)" maxlength="80" placeholder="Nome para identificar no histórico" />
    @endif
</div>

<div class="mx-auto max-w-2xl px-4 py-8 space-y-6">
    <div>
        <p role="heading" aria-level="1" class="text-2xl font-bold">{{ $invite->quote->title }}</p>
        <p class="text-sm text-zinc-500">Fornecedor: <strong>{{ $invite->supplier?->name }}</strong> · Unidade: {{ $invite->quote->branch?->name }}</p>
    </div>

    @if ($submitted)
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">
            Proposta enviada com sucesso! Obrigado pelo retorno.
        </div>
    @endif

    <form wire:submit="submit" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
        <table class="table-stack w-full text-left text-sm">
            <thead class="border-b text-xs uppercase text-zinc-500 dark:border-zinc-700">
                <tr>
                    <th class="py-2">Item</th>
                    <th class="py-2">Qtd</th>
                    <th class="py-2">Preço unitário (R$)</th>
                    <th class="py-2">Disponível</th>
                </tr>
            </thead>
            <tbody class="divide-y dark:divide-zinc-800">
                @foreach ($invite->quote->items as $item)
                    <tr wire:key="pqi-{{ $item->id }}">
                        <td class="py-2 font-medium" data-label="Item">{{ $item->stockItem?->name }}</td>
                        <td class="py-2 num" data-label="Qtd">{{ number_format((float) $item->quantity, 2, ',', '.') }} {{ $item->unit_name }}</td>
                        <td class="py-2" data-label="Preço unitário">
                            <flux:input wire:model="prices.{{ $item->id }}" type="number" step="0.01" min="0" placeholder="0,00" />
                        </td>
                        <td class="py-2" data-label="Disponível">
                            <input type="checkbox" wire:model="available.{{ $item->id }}" class="rounded border-zinc-300 text-brand-600" />
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="grid gap-3 sm:grid-cols-2">
            <flux:input wire:model="freight" type="number" step="0.01" min="0" label="Frete (R$)" />
            <flux:input wire:model="deliveryDays" type="number" min="0" max="90" label="Prazo de entrega (dias)" />
        </div>

        <flux:textarea wire:model="notes" label="Observações (marca, validade, condição de pagamento)" rows="2" />

        <flux:button type="submit" variant="primary" class="w-full">Enviar proposta</flux:button>
    </form>
</div>

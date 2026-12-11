@if ($this->tabPaymentHistory->isNotEmpty())
    <div class="mt-5 space-y-2 border-t pt-4 dark:border-zinc-800">
        <h3 class="text-sm font-bold">Recebimentos</h3>
        <flux:input wire:model="tabPaymentVoidReason" size="sm" placeholder="Motivo para desfazer pagamento manual" />
        @foreach ($this->tabPaymentHistory as $receipt)
            <div class="flex items-center justify-between gap-3 rounded-lg border px-3 py-2 text-sm dark:border-zinc-700">
                <div class="min-w-0">
                    <strong>R$ {{ number_format($receipt->amount, 2, ',', '.') }}</strong>
                    <span class="ml-2 text-neutral-500">{{ $receipt->payment_gateway }} · {{ $receipt->receiver?->name }} · {{ $receipt->status }}</span>
                    @if ($receipt->tab_payer_name)<p class="font-semibold">{{ $receipt->tab_payer_name }}</p>@endif
                    @foreach ($receipt->tab_item_allocations ?? [] as $allocation)
                        <p class="text-xs text-neutral-600 dark:text-neutral-300">{{ $allocation['quantity'] }} × {{ $allocation['name'] }}{{ $allocation['people'] > 1 ? ' / '.$allocation['people'].' pessoas' : '' }} · R$ {{ number_format($allocation['amount_cents'] / 100, 2, ',', '.') }}</p>
                    @endforeach
                </div>
                @if ($receipt->status === 'paid' && in_array($receipt->payment_gateway, ['cash', 'pix_manual', 'card_machine'], true))<flux:button wire:click="voidTabPayment({{ $receipt->id }})" size="sm" variant="ghost">Desfazer</flux:button>@endif
            </div>
        @endforeach
    </div>
@endif

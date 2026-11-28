<div class="w-full max-w-5xl space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Conciliar cobranças da maquininha</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            Cobranças sem retorno da maquininha. Confira o comprovante ou a tela da máquina: informe o NSU para conciliar,
            ou descarte quando a máquina não cobrou nada. Nada é recobrado automaticamente.
        </p>
    </div>

    @if ($flash)
        <div class="rounded-xl border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-700/50 dark:bg-green-900/20 dark:text-green-400" role="status">{{ $flash }}</div>
    @endif

    @if ($this->approvedAfterCancel->isNotEmpty())
        <div class="rounded-xl border border-red-200 bg-red-50 p-5 space-y-3 dark:border-red-900/50 dark:bg-red-950/30">
            <div>
                <h2 class="font-semibold text-red-800 dark:text-red-300">Aprovadas depois do cancelamento</h2>
                <p class="mt-1 text-sm text-red-700 dark:text-red-300/90">
                    A maquininha aprovou cobranças que o PDV já tinha dado por canceladas. O cliente pagou:
                    estorne na maquininha ou acerte com o cliente, depois marque como resolvida.
                </p>
            </div>
            <ul class="divide-y divide-red-200/70 dark:divide-red-900/50">
                @foreach ($this->approvedAfterCancel as $paid)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="paid-{{ $paid->id }}">
                        <div class="min-w-0">
                            <a href="{{ route('admin.orders.show', $paid->order_id) }}" wire:navigate
                               class="font-mono text-sm font-semibold text-red-800 hover:underline dark:text-red-300">{{ $paid->order->order_number }}</a>
                            <p class="text-xs text-red-700/80 dark:text-red-300/70">
                                {{ $paid->terminal?->name ?? 'Maquininha' }}
                                · aprovada {{ $paid->paid_at?->format('d/m H:i') ?? '—' }}
                                @if ($paid->acquirer_transaction_id) · NSU {{ $paid->acquirer_transaction_id }} @endif
                            </p>
                        </div>
                        <div class="flex items-center gap-4">
                            <span class="font-bold text-red-800 dark:text-red-200">R$ {{ number_format((float) $paid->amount, 2, ',', '.') }}</span>
                            <flux:button size="sm" wire:click="markReviewed({{ $paid->id }})">Marcar como resolvida</flux:button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($this->charges->isEmpty())
        <div class="rounded-xl border bg-white p-6 text-sm text-neutral-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-neutral-400">
            Nenhuma cobrança aguardando conciliação.
        </div>
    @endif

    @foreach ($this->charges as $charge)
        <div class="rounded-xl border bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-800" wire:key="charge-{{ $charge->id }}">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p class="font-mono text-sm font-semibold text-amber-600 dark:text-amber-400">{{ $charge->order->order_number }}</p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                        {{ $charge->terminal?->name ?? 'Maquininha' }}
                        · {{ $charge->card_type === 'debit' ? 'débito' : 'crédito' }}{{ $charge->card_type === 'credit' && (int) $charge->installments > 1 ? ' '.$charge->installments.'x' : '' }}
                        · solicitada {{ $charge->terminal_requested_at?->format('d/m H:i') ?? '—' }}
                        · {{ $charge->terminal_status === 'needs_review' ? 'em revisão' : 'sem retorno' }}
                    </p>
                </div>
                <p class="text-lg font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format((float) $charge->amount, 2, ',', '.') }}</p>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <flux:select wire:model="forms.{{ $charge->id }}.card_type" aria-label="Tipo de cartão">
                    <flux:select.option value="credit">Crédito</flux:select.option>
                    <flux:select.option value="debit">Débito</flux:select.option>
                </flux:select>
                <flux:input wire:model="forms.{{ $charge->id }}.nsu" placeholder="NSU do comprovante" maxlength="35" aria-label="NSU" />
                <flux:input wire:model="forms.{{ $charge->id }}.authorization" placeholder="Autorização (opcional)" maxlength="64" aria-label="Autorização" />
                <flux:button wire:click="reconcile({{ $charge->id }})" variant="primary">Conciliar</flux:button>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3">
                @error("charge-{$charge->id}")
                    <p class="text-sm text-red-600 dark:text-red-400" role="alert">{{ $message }}</p>
                @else
                    <span></span>
                @enderror
                <button wire:click="discard({{ $charge->id }})" wire:confirm="Confirma que a maquininha NÃO cobrou esta venda? O pedido será cancelado e o estoque devolvido."
                        type="button" class="text-sm text-neutral-600 hover:text-red-600 dark:text-neutral-400">
                    A máquina não cobrou: descartar cobrança
                </button>
            </div>
        </div>
    @endforeach
</div>

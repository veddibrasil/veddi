<div class="w-full max-w-5xl space-y-6">
    <x-admin.page-header title="Conciliar maquininha" description="Cobranças sem retorno da maquininha. Confira o comprovante ou a tela da máquina: informe o NSU para conciliar, ou descarte quando a máquina não cobrou nada. Nada é recobrado automaticamente." />

    @if ($flash)
        <div class="rounded-xl border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-700/50 dark:bg-green-900/20 dark:text-green-400" role="status">{{ $flash }}</div>
    @endif

    @if ($this->tableChargesToReview->isNotEmpty())
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-5 space-y-3 dark:border-amber-900/50 dark:bg-amber-950/30">
            <h2 class="font-semibold text-amber-900 dark:text-amber-300">Cobranças conjuntas com divergência</h2>
            <p class="text-sm text-amber-800 dark:text-amber-300">Nenhuma comanda foi quitada. Confira o comprovante e devolva todo o valor cobrado na própria maquininha antes de liberar a mesa.</p>
            @foreach ($this->tableChargesToReview as $charge)
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-amber-200 pt-3 dark:border-amber-900" wire:key="table-review-{{ $charge->id }}">
                    <div class="text-sm text-amber-900 dark:text-amber-200">
                        <strong>{{ $charge->order?->order_number }}</strong> · {{ $charge->terminal?->name ?? 'Maquininha' }}
                        · R$ {{ number_format((float) $charge->amount, 2, ',', '.') }}
                    </div>
                    <flux:button size="sm" wire:click="markTableChargeRefundedOutside({{ $charge->id }})"
                        wire:confirm="Confirme somente depois de devolver todo o valor na maquininha. O sistema não faz o estorno por este botão.">
                        Já devolvi: liberar mesa
                    </flux:button>
                </div>
            @endforeach
        </div>
    @endif

    @if ($this->allocatedTableCharges->isNotEmpty())
        <div class="rounded-xl border bg-white p-5 space-y-3 dark:border-zinc-700 dark:bg-zinc-800">
            <h2 class="font-semibold">Cobranças conjuntas pagas</h2>
            <p class="text-sm text-neutral-600 dark:text-neutral-300">O estorno devolve o valor integral da cobrança e marca todas as comandas da mesa como estornadas.</p>
            @foreach ($this->allocatedTableCharges as $charge)
                <div class="flex flex-wrap items-center justify-between gap-3 border-t pt-3 dark:border-zinc-700" wire:key="table-allocated-{{ $charge->id }}">
                    <div class="text-sm"><strong>{{ $charge->order?->order_number }}</strong> · {{ $charge->terminal?->name ?? 'Maquininha' }} · R$ {{ number_format((float) $charge->amount, 2, ',', '.') }}</div>
                    <flux:button size="sm" variant="danger" wire:click="refundTableCharge({{ $charge->id }})"
                        wire:confirm="Estornar o valor integral desta cobrança na maquininha? Todas as comandas ligadas a ela serão estornadas após confirmação.">
                        Estornar cobrança inteira
                    </flux:button>
                </div>
            @endforeach
        </div>
    @endif

    @if ($this->amountMismatches->isNotEmpty())
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-5 space-y-3 dark:border-amber-900/50 dark:bg-amber-950/30">
            <div>
                <h2 class="font-semibold text-amber-900 dark:text-amber-300">Valor aprovado diferente do cobrado</h2>
                <p class="mt-1 text-sm text-amber-800 dark:text-amber-300/90">
                    O pedido está segurado: nada vai para a produção. Confira o comprovante. Para entregar, acerte a diferença
                    com o cliente e libere. Para desistir, estorne pela página do pedido ou, se já devolveu o valor, cancele aqui.
                    A nota fiscal não sai sozinha.
                </p>
            </div>
            <ul class="divide-y divide-amber-200 dark:divide-amber-900/50">
                @foreach ($this->amountMismatches as $held)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="held-{{ $held->id }}">
                        <div class="min-w-0">
                            <a href="{{ route('admin.orders.show', $held->order_id) }}" wire:navigate
                               class="font-mono text-sm font-semibold text-amber-900 hover:underline dark:text-amber-300">{{ $held->order->order_number }}</a>
                            <p class="text-sm text-amber-900 dark:text-amber-200">{{ $held->terminal_message }}</p>
                            <p class="text-xs text-amber-800/80 dark:text-amber-300/70">
                                {{ $held->terminal?->name ?? 'Maquininha' }}
                                · aprovada {{ $held->paid_at?->format('d/m H:i') ?? '—' }}
                                @if ($held->acquirer_transaction_id) · NSU {{ $held->acquirer_transaction_id }} @endif
                            </p>
                            @error("held-{$held->id}")
                                <p class="text-sm text-red-600 dark:text-red-400" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($held->order->status === 'awaiting_payment')
                                <flux:button size="sm" variant="primary" wire:click="releaseHeld({{ $held->id }})"
                                             wire:confirm="Confirme que a diferença foi acertada com o cliente."
                                             data-confirm-title="Liberar pedido para a produção?"
                                             data-confirm-action="Liberar pedido"
                                             data-confirm-variant="primary">Liberar pedido</flux:button>
                                <flux:button size="sm" variant="danger" wire:click="cancelHeld({{ $held->id }})"
                                             wire:confirm="Você JÁ devolveu o valor ao cliente? O pedido será cancelado e o sistema não estorna nada na máquina."
                                             data-confirm-title="Cancelar pedido?"
                                             data-confirm-action="Já devolvi: cancelar"
                                             data-confirm-variant="danger">Já devolvi: cancelar</flux:button>
                            @else
                                <span class="text-xs text-amber-800 dark:text-amber-300">Pedido {{ $held->order->status === 'cancelled' ? 'cancelado' : 'encerrado' }}: devolva o valor.</span>
                                <flux:button size="sm" wire:click="markReviewed({{ $held->id }})">Marcar como resolvida</flux:button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($this->incompleteSplits->isNotEmpty())
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-5 space-y-3 dark:border-amber-900/50 dark:bg-amber-950/30">
            <div>
                <h2 class="font-semibold text-amber-900 dark:text-amber-300">Pagamento dividido incompleto</h2>
                <p class="mt-1 text-sm text-amber-800 dark:text-amber-300/90">
                    Uma parte foi aprovada na maquininha e o restante não foi registrado. Se o cliente já pagou o resto,
                    informe como. Para desistir, estorne a parte aprovada pela página do pedido.
                </p>
            </div>
            <ul class="divide-y divide-amber-200 dark:divide-amber-900/50">
                @foreach ($this->incompleteSplits as $partial)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="split-{{ $partial->id }}">
                        <div class="min-w-0">
                            <a href="{{ route('admin.orders.show', $partial->id) }}" wire:navigate
                               class="font-mono text-sm font-semibold text-amber-900 hover:underline dark:text-amber-300">{{ $partial->order_number }}</a>
                            <p class="text-sm text-amber-900 dark:text-amber-200">
                                Total R$ {{ number_format((float) $partial->total, 2, ',', '.') }}
                                · recebido R$ {{ number_format((float) $partial->paid_sum, 2, ',', '.') }}
                                · <strong>falta R$ {{ number_format((float) $partial->total - (float) $partial->paid_sum, 2, ',', '.') }}</strong>
                            </p>
                            @error("split-{$partial->id}")
                                <p class="text-sm text-red-600 dark:text-red-400" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <flux:select wire:model="remainderMethods.{{ $partial->id }}" size="sm" class="w-44" aria-label="Como o restante foi recebido">
                                <flux:select.option value="">Como recebeu?</flux:select.option>
                                <flux:select.option value="cash">Dinheiro</flux:select.option>
                                <flux:select.option value="pix">PIX</flux:select.option>
                                <flux:select.option value="credit_card">Cartão (manual)</flux:select.option>
                            </flux:select>
                            <flux:button size="sm" variant="primary" wire:click="receiveRemainder({{ $partial->id }})"
                                         wire:confirm="Confirma que o restante JÁ foi recebido do cliente?"
                                         data-confirm-title="Registrar pagamento do restante?"
                                         data-confirm-action="Registrar restante"
                                         data-confirm-variant="primary">Registrar restante</flux:button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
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

    @if ($this->charges->isEmpty() && $this->tableChargesToReview->isEmpty() && $this->amountMismatches->isEmpty() && $this->incompleteSplits->isEmpty())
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
                        · {{ match ($charge->card_type) { 'debit' => 'débito', 'pix' => 'Pix', default => 'crédito' } }}{{ $charge->card_type === 'credit' && (int) $charge->installments > 1 ? ' '.$charge->installments.'x' : '' }}
                        · solicitada {{ $charge->terminal_requested_at?->format('d/m H:i') ?? '—' }}
                        · {{ match ($charge->terminal_status) { 'needs_review' => 'em revisão', 'cancel_requested' => 'cancelamento pedido', default => 'sem retorno' } }}
                    </p>
                </div>
                <p class="text-lg font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format((float) $charge->amount, 2, ',', '.') }}</p>
            </div>

            @if (in_array($charge->terminal_message, [\App\Models\Payment::TERMINAL_REMOVAL_REQUESTED, \App\Models\Payment::TERMINAL_REMOVAL_FAILED], true))
                <p class="text-sm text-amber-700 dark:text-amber-300">{{ $charge->terminal_message }}</p>
            @endif

            <div class="grid gap-3 md:grid-cols-4">
                <flux:select wire:model="forms.{{ $charge->id }}.card_type" aria-label="Forma de pagamento">
                    @if ($charge->card_type === 'pix')
                        <flux:select.option value="pix">Pix</flux:select.option>
                    @else
                        <flux:select.option value="credit">Crédito</flux:select.option>
                        <flux:select.option value="debit">Débito</flux:select.option>
                    @endif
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
                <button wire:click="discard({{ $charge->id }})"
                        wire:confirm="Confirma que a maquininha NÃO cobrou esta venda? O pedido será cancelado e o estoque devolvido."
                        data-confirm-title="Descartar cobrança?"
                        data-confirm-action="Descartar cobrança"
                        data-confirm-variant="danger"
                        type="button" class="text-sm text-neutral-600 hover:text-red-600 dark:text-neutral-400">
                    A máquina não cobrou: descartar cobrança
                </button>
            </div>
        </div>
    @endforeach
</div>

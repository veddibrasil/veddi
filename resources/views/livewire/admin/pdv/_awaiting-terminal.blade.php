{{-- Fase A/B da maquininha integrada: o pedido aguarda o resultado. Polling leve; quando o webhook aprova,
     checkTerminalPayment fecha a venda e esta tela sai sozinha. Incluída por terminal.blade.php. --}}
@php $charge = $this->terminalCharge; @endphp
<div class="fixed inset-0 z-30 flex items-center justify-center bg-amber-950/70 p-3" wire:poll.3s="checkTerminalPayment">
    <div class="w-full max-w-md rounded-xl border border-neutral-200 bg-white p-6 text-center shadow-2xl dark:border-zinc-800 dark:bg-zinc-900" role="status" aria-live="polite">
        <p class="text-[11px] font-bold uppercase tracking-wider text-neutral-500 dark:text-neutral-400">Aguardando maquininha</p>
        <p class="mt-2 text-3xl font-black text-neutral-900 dark:text-neutral-100">
            R$ {{ number_format((float) ($charge?->amount ?? 0), 2, ',', '.') }}
        </p>
        @if ($charge?->terminal)
            <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-400">{{ $charge->terminal->name }}</p>
        @endif
        <p class="mt-4 text-sm text-neutral-700 dark:text-neutral-300">
            Conclua o pagamento na maquininha. A venda fecha sozinha quando ela aprovar.
        </p>

        @if ($this->terminalWaitedLongEnough())
            <div class="mt-4 rounded-lg bg-amber-50 p-3 text-left text-sm text-amber-800 dark:bg-amber-400/10 dark:text-amber-300">
                Sem retorno da maquininha há alguns minutos. Confira a tela e o comprovante da máquina antes de qualquer ação.
                O sistema continua aguardando o retorno do ConnectTEF e não cobra de novo sozinho.
            </div>
        @endif
    </div>
</div>

{{-- Fase A/B da maquininha integrada: o pedido aguarda o resultado. Polling leve; quando o webhook aprova,
     checkTerminalPayment fecha a venda e esta tela sai sozinha. Cancelar só vale depois de o operador
     conferir a máquina; sem retorno, a cobrança pode ir para a conciliação do gerente. Incluída por terminal.blade.php. --}}
@php
    $charge = $this->terminalCharge;
    $chargeLabel = match ($charge?->card_type) {
        'debit' => 'Débito',
        'pix' => 'Pix',
        'credit' => 'Crédito'.((int) $charge->installments > 1 ? ' em '.$charge->installments.'x' : ' à vista'),
        default => null,
    };
    $receivedByPos = $charge?->terminal_status === \App\Models\Payment::TERMINAL_RECEIVED;
    $elapsedSeconds = max(0, (int) ($charge?->terminal_requested_at?->diffInSeconds(now()) ?? 0));
@endphp
<div class="fixed inset-0 z-30 flex items-center justify-center bg-amber-950/70 p-3 outline-none" wire:poll.3s="checkTerminalPayment"
     data-pdv-modal x-trap.noautofocus="true" x-init="$el.focus()" tabindex="-1" role="dialog" aria-modal="true" aria-label="Aguardando maquininha">
    <div class="w-full max-w-md rounded-xl border border-neutral-200 bg-white p-6 text-center shadow-2xl dark:border-zinc-800 dark:bg-zinc-900" role="status" aria-live="polite"
         x-data="{
             sec: {{ $elapsedSeconds }},
             timer: null,
             init() { this.timer = setInterval(() => { this.sec += 1; }, 1000); },
             destroy() { clearInterval(this.timer); },
             clock() {
                 const m = String(Math.floor(this.sec / 60)).padStart(2, '0');
                 const s = String(this.sec % 60).padStart(2, '0');
                 return m + ':' + s;
             }
         }">
        <div class="flex items-center justify-between text-[11px] font-bold uppercase tracking-wider text-neutral-500 dark:text-neutral-400">
            <span>Aguardando maquininha</span>
            <span class="font-mono tabular-nums" x-text="clock()">00:00</span>
        </div>
        <p class="mt-2 text-3xl font-black text-neutral-900 dark:text-neutral-100">
            R$ {{ number_format((float) ($charge?->amount ?? 0), 2, ',', '.') }}
        </p>
        <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-400">
            {{ collect([$chargeLabel, $charge?->terminal?->name])->filter()->implode(' · ') }}
        </p>
        @include('livewire.admin.pdv._shortcuts-help', ['context' => 'awaiting-terminal'])

        {{-- Etapas visuais: ajuda o caixa a diferenciar "na fila" de "já apareceu na tela da máquina". --}}
        <div class="mt-3 flex items-center justify-center gap-2 text-xs">
            <span class="inline-flex items-center gap-1 rounded-full bg-green-100 px-2.5 py-0.5 font-semibold text-green-700 dark:bg-green-900/40 dark:text-green-400">1. Enviado</span>
            <span class="text-neutral-300 dark:text-zinc-600">→</span>
            <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 font-semibold {{ $receivedByPos ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-400' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' }}">
                {{ $receivedByPos ? '2. Na maquininha ✓' : '2. Aguardando máquina' }}
            </span>
        </div>

        @if ($isSplitPayment && $charge)
            @php
                $brl = fn (float $value) => 'R$ '.number_format($value, 2, ',', '.');
                $queued = collect($splitPayments)->filter(fn ($part) => $this->splitPartIsIntegrated($part) && ! $this->splitPartCharge($part));
                $byHand = collect($splitPayments)->reject(fn ($part) => $this->splitPartIsIntegrated($part));
            @endphp
            <div class="mt-3 space-y-1 rounded-lg bg-neutral-100 px-3 py-2 text-left text-sm text-neutral-700 dark:bg-zinc-800 dark:text-neutral-300">
                <p>Pagamento dividido · total {{ $brl((float) $charge->order->total) }}</p>
                @foreach ($queued as $part)
                    <p>{{ ($confirmEachSplitCharge ?? false) ? 'Depois, escolha a próxima forma:' : 'Depois, na maquininha:' }} <strong>{{ $brl(\App\Support\MoneyInput::toFloat($part['amount'])) }}</strong></p>
                @endforeach
                @foreach ($byHand as $part)
                    @php
                        $value = \App\Support\MoneyInput::toFloat($part['amount']);
                        $given = $part['method'] === 'cash' ? \App\Support\MoneyInput::parse($part['cash_received'] ?? null) : null;
                    @endphp
                    <p>
                        Receba também: <strong>{{ \App\Support\BranchPaymentMethods::LABELS['pdv'][$part['method']] ?? $part['method'] }} {{ $brl($value) }}</strong>
                        @if ($given !== null && $given > $value) · troco {{ $brl($given - $value) }} @endif
                    </p>
                @endforeach
            </div>
        @endif

        @if ($terminalCancelRequested && ! in_array($charge?->terminal_status, ['cancel_requested', 'needs_review'], true))
            <div class="mt-5 rounded-lg border border-red-200 bg-red-50 p-4 text-left dark:border-red-900/50 dark:bg-red-950/30" wire:key="terminal-cancel-on-device"
                 x-data="{ late: false }" x-init="setTimeout(() => late = true, 20000)">
                <p class="text-sm font-semibold text-red-800 dark:text-red-300">Cancele na maquininha</p>
                <p class="mt-1 text-sm text-red-700 dark:text-red-300/90">
                    Aperte cancelar ou voltar na própria máquina. Esta tela fecha sozinha quando ela avisar.
                </p>
                <div class="mt-3 flex flex-col gap-2">
                    <flux:button size="sm" class="w-full" data-pdv-press="terminal-wait" aria-keyshortcuts="Alt+J" wire:click="keepWaitingTerminal" wire:loading.attr="disabled">Voltar a aguardar <x-pdv.kbd>Alt+J</x-pdv.kbd></flux:button>
                    <div x-show="late" x-cloak>
                        <flux:button size="sm" variant="danger" class="w-full" data-pdv-press="terminal-cancel" aria-keyshortcuts="Alt+K" wire:click="forceTerminalCancel" wire:loading.attr="disabled">
                            A maquininha não respondeu <x-pdv.kbd>Alt+K</x-pdv.kbd>
                        </flux:button>
                    </div>
                </div>
            </div>
        @elseif ($terminalCancelRequested)
            <div class="mt-5 rounded-lg border border-red-200 bg-red-50 p-4 text-left dark:border-red-900/50 dark:bg-red-950/30">
                <p class="text-sm font-semibold text-red-800 dark:text-red-300">Cancele também na maquininha</p>
                @if ($charge?->terminal_message === \App\Models\Payment::TERMINAL_REMOVAL_FAILED)
                    <p class="mt-1 text-sm font-semibold text-red-800 dark:text-red-300" role="alert">{{ $charge->terminal_message }}</p>
                @endif
                <p class="mt-1 text-sm text-red-700 dark:text-red-300/90">
                    Aperte cancelar ou voltar na própria máquina: o pedido de remoção não garante que ela parou
                    nem que o cliente não pagou. Só confirme abaixo se a cobrança sumiu da tela e nenhum
                    comprovante foi impresso.
                </p>
                <div class="mt-3 flex flex-col gap-2 sm:flex-row">
                    <flux:button size="sm" variant="danger" class="flex-1" data-pdv-press="terminal-not-paid" aria-keyshortcuts="Alt+B" wire:click="confirmTerminalChargeNotPaid" wire:loading.attr="disabled">
                        Cliente não pagou: cancelar <x-pdv.kbd>Alt+B</x-pdv.kbd>
                    </flux:button>
                    <flux:button size="sm" class="flex-1" data-pdv-press="terminal-wait" aria-keyshortcuts="Alt+J" wire:click="keepWaitingTerminal" wire:loading.attr="disabled">Voltar a aguardar <x-pdv.kbd>Alt+J</x-pdv.kbd></flux:button>
                </div>
            </div>
        @else
            <p class="mt-4 text-sm text-neutral-700 dark:text-neutral-300">
                @if ($receivedByPos)
                    {{ $charge?->card_type === 'pix' ? 'Cobrança na tela da maquininha — peça ao cliente para pagar o Pix.' : 'Cobrança na tela da maquininha — peça ao cliente para aproximar ou inserir o cartão.' }}
                @else
                    {{ $charge?->card_type === 'pix' ? 'Peça ao cliente para pagar o Pix na maquininha.' : 'Conclua o pagamento na maquininha.' }} A venda fecha sozinha quando ela aprovar.
                @endif
            </p>
            @if (! $receivedByPos)
                <p class="mt-1.5 text-xs text-amber-700 dark:text-amber-300" x-show="sec >= 15" x-cloak>
                    A maquininha ainda não confirmou o recebimento. Verifique se ela está ligada e conectada à internet.
                </p>
            @endif
            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
                Se a máquina pedir, envie ou descarte o comprovante na tela final para o resultado chegar.
            </p>

            @if ($this->terminalWaitedLongEnough())
                <div class="mt-4 rounded-lg bg-amber-50 p-3 text-left text-sm text-amber-800 dark:bg-amber-400/10 dark:text-amber-300">
                    <p>
                        Sem retorno da maquininha há alguns minutos. Confira a tela e o comprovante da máquina.
                        O sistema não cobra de novo sozinho.
                    </p>
                    <p class="mt-1">Aprovada na máquina? Deixe para o gerente conciliar e siga vendendo.</p>
                    <flux:button size="sm" class="mt-3 w-full" data-pdv-press="terminal-review" aria-keyshortcuts="Alt+D" wire:click="leaveTerminalChargeForReview" wire:loading.attr="disabled">
                        Deixar para conciliação e seguir <x-pdv.kbd>Alt+D</x-pdv.kbd>
                    </flux:button>
                </div>
            @endif

            <button type="button" data-pdv-press="terminal-cancel" aria-keyshortcuts="Alt+K" wire:click="cancelTerminalCharge" wire:loading.attr="disabled"
                    class="mt-5 text-sm font-medium text-neutral-600 underline-offset-2 hover:text-red-600 hover:underline disabled:opacity-50 dark:text-neutral-400 dark:hover:text-red-400">
                Cancelar cobrança <x-pdv.kbd>Alt+K</x-pdv.kbd>
            </button>
        @endif
    </div>
</div>

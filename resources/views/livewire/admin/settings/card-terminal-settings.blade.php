<div class="w-full max-w-4xl space-y-6" @if($pendingTerminalId) wire:poll.4s="checkLinking" @endif>
    <div>
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Maquininhas integradas</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            Vincule cada maquininha ao PDV. A venda no cartão vai direto para a máquina e o pedido fecha quando ela aprovar.
        </p>
    </div>

    @if (! app('current.company')->card_terminal_module_enabled)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-400/40 dark:bg-amber-400/10 dark:text-amber-300">
            O módulo Maquininha Integrada não está ativo. Ative em Configurações &gt; Assinatura.
        </div>
    @else
        <div class="rounded-xl border bg-white p-4 text-sm dark:border-zinc-700 dark:bg-zinc-800">
            Licenças em uso: <span class="font-semibold">{{ $this->licensesInUse }}</span>
            de <span class="font-semibold">{{ max(1, app('current.company')->card_terminal_licenses) }}</span>
        </div>
    @endif

    @if ($flash)
        <div class="rounded-xl border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-700/50 dark:bg-green-900/20 dark:text-green-400" role="status">{{ $flash }}</div>
    @endif

    @if ($qrCode)
        <div class="rounded-xl border bg-white p-6 space-y-4 text-center dark:border-zinc-700 dark:bg-zinc-800">
            <p class="font-semibold text-neutral-800 dark:text-neutral-100">Leia este QR no app ConnectTEF da Smart POS</p>
            {{-- wire:ignore: o polling do vínculo re-renderiza a tela e o morph apagaria o desenho do canvas. --}}
            <div class="flex justify-center"
                 wire:ignore
                 wire:key="link-qr-{{ md5($qrCode) }}"
                 x-data
                 x-init="$nextTick(() => window.QRCode && QRCode.toCanvas($refs.qr, @js($qrCode), { width: 220, margin: 1 }))">
                <canvas x-ref="qr" aria-label="QR de vínculo da maquininha"></canvas>
            </div>
            <p class="text-xs text-neutral-500 dark:text-neutral-400">Aguardando a confirmação da maquininha. Esta tela atualiza sozinha.</p>
            <button wire:click="cancelLinking" type="button" class="text-sm text-neutral-600 hover:text-red-600 dark:text-neutral-400">Cancelar vínculo</button>
        </div>
    @endif

    {{-- Um vínculo por vez: outro QR deixaria o terminal pendente anterior segurando uma licença. --}}
    @unless ($qrCode)
    <div class="rounded-xl border bg-white p-6 space-y-4 dark:border-zinc-700 dark:bg-zinc-800">
        <h2 class="font-semibold text-sm uppercase tracking-wide text-neutral-700 dark:text-neutral-300">Adicionar maquininha</h2>
        <form wire:submit="startLinking" class="flex flex-wrap items-start gap-3">
            <div class="min-w-[14rem] flex-1">
                <flux:input wire:model="name" label="Nome no PDV" placeholder="Ex.: Caixa 1" maxlength="60" />
            </div>
            <div class="pt-6">
                <flux:button type="submit" variant="primary" :disabled="! app('current.company')->card_terminal_module_enabled">Gerar QR de vínculo</flux:button>
            </div>
        </form>
    </div>
    @endunless

    <div class="rounded-xl border bg-white p-6 dark:border-zinc-700 dark:bg-zinc-800">
        <h2 class="mb-3 font-semibold text-sm uppercase tracking-wide text-neutral-700 dark:text-neutral-300">Maquininhas</h2>
        @if ($this->terminals->isEmpty())
            <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhuma maquininha vinculada ainda.</p>
        @else
            <ul class="divide-y divide-neutral-100 dark:divide-zinc-700">
                @foreach ($this->terminals as $terminal)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="terminal-{{ $terminal->id }}">
                        <div>
                            <p class="font-medium text-neutral-800 dark:text-neutral-100">{{ $terminal->name }}</p>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                {{ $terminal->acquirer_name ?? 'Credenciadora não identificada' }}
                                @if ($terminal->serial_number) · série {{ $terminal->serial_number }} @endif
                            </p>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $terminal->status === 'active' ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-400' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-400' }}">
                                {{ $terminal->status === 'active' ? 'Ativa' : 'Aguardando vínculo' }}
                            </span>
                            <button wire:click="deactivate({{ $terminal->id }})" wire:confirm="Inativar esta maquininha? Ela sai do PDV e a licença fica livre."
                                    type="button" class="text-sm text-neutral-600 hover:text-red-600 dark:text-neutral-400">Inativar</button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>

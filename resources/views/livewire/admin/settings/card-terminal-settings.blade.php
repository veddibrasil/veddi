<div class="w-full min-w-0 space-y-6" @if($pendingTerminalId) wire:poll.4s="checkLinking" @endif>
    <x-admin.page-header :title="'Maquininhas — ' . $branch->name" />
    <x-admin.branch-nav :branch="$branch" current="card-terminals" />

    <div class="max-w-4xl space-y-6">
        <p class="text-sm text-neutral-600 dark:text-neutral-400">
            Vincule as maquininhas usadas em {{ $branch->name }}. Ao cobrar no cartão, o PDV envia o valor para a máquina e recebe a confirmação do pagamento.
        </p>

        @if ($flash)
            <div class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-700/50 dark:bg-green-900/20 dark:text-green-400" role="status">{{ $flash }}</div>
        @endif

        @if (! app('current.company')->pdv_module_enabled || ! app('current.company')->card_terminal_module_enabled)
            <x-admin.form-card title="1. Ative os módulos">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Para vincular uma maquininha, ative o PDV e o módulo Maquininha Integrada na assinatura da empresa.</p>
                <flux:button variant="primary" :href="route('admin.billing') . '#maquininha-integrada'">Ir para assinatura</flux:button>
            </x-admin.form-card>
        @else
            <div class="flex flex-col gap-3 rounded-xl border border-neutral-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700 dark:bg-zinc-800">
                <div>
                    <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $this->licensesInUse }} de {{ max(1, app('current.company')->card_terminal_licenses) }} licenças em uso</p>
                    <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-400">As licenças são compartilhadas entre todas as filiais da empresa.</p>
                </div>
                <flux:button :href="route('admin.billing') . '#maquininha-integrada'" size="sm">Gerenciar licenças</flux:button>
            </div>

            <x-admin.form-card title="1. Prepare a maquininha">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Abra o aplicativo ConnectTEF na Smart POS. Se ele pedir o código de ativação, use o código abaixo antes de ler o QR de vínculo.</p>
                @if ($this->customer?->activation_code)
                    <div class="space-y-1 rounded-lg bg-neutral-50 p-4 dark:bg-zinc-900">
                        <p class="text-sm font-medium text-neutral-700 dark:text-neutral-300">Código de ativação</p>
                        <p class="break-all font-mono text-lg font-semibold text-neutral-900 dark:text-neutral-100">{{ $this->customer->activation_code }}</p>
                    </div>
                @else
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">Se o aplicativo solicitar um código e ele ainda não estiver disponível aqui, fale com o suporte para concluir a ativação.</p>
                @endif
            </x-admin.form-card>

            @if ($qrCode)
                <x-admin.form-card title="2. Leia o QR na maquininha">
                    <div class="space-y-4 text-center">
                        <p class="text-sm text-neutral-600 dark:text-neutral-400">No ConnectTEF da Smart POS, leia este QR para vincular a máquina a {{ $branch->name }}.</p>
                        {{-- O polling não deve apagar o desenho do canvas. Fundo branco mantém o QR legível no tema escuro. --}}
                        <div class="mx-auto w-fit max-w-full rounded-xl bg-white p-3"
                             wire:ignore
                             wire:key="link-qr-{{ md5($qrCode) }}"
                             x-data
                             x-init="$nextTick(() => window.QRCode && QRCode.toCanvas($refs.qr, @js($qrCode), { width: 220, margin: 1 }))">
                            <canvas x-ref="qr" role="img" aria-label="QR de vínculo da maquininha" class="max-w-full"></canvas>
                        </div>
                        <p class="text-sm text-neutral-600 dark:text-neutral-400" role="status">Aguardando confirmação. Esta tela atualiza sozinha.</p>
                        <flux:button wire:click="cancelLinking" wire:loading.attr="disabled">Cancelar vínculo</flux:button>
                    </div>
                </x-admin.form-card>
            @else
                <x-admin.form-card title="2. Adicione a maquininha">
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">Dê um nome para identificar a máquina no PDV desta filial. Depois, leia o QR pelo aplicativo da maquininha.</p>
                    <form wire:submit="startLinking" class="flex flex-col items-stretch gap-4 sm:flex-row sm:items-end">
                        <div class="min-w-0 flex-1">
                            <flux:input wire:model="name" label="Nome no PDV" placeholder="Ex.: Caixa 1" maxlength="60" required />
                        </div>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="startLinking" :disabled="$this->licensesInUse >= max(1, app('current.company')->card_terminal_licenses)">
                            <span wire:loading.remove wire:target="startLinking">Gerar QR de vínculo</span>
                            <span wire:loading wire:target="startLinking">Gerando QR…</span>
                        </flux:button>
                    </form>
                    @if ($this->licensesInUse >= max(1, app('current.company')->card_terminal_licenses))
                        <p class="text-sm text-amber-800 dark:text-amber-300" role="status">Todas as licenças estão em uso. Inative uma maquininha ou aumente as licenças em Gerenciar licenças.</p>
                    @endif
                </x-admin.form-card>
            @endif
        @endif

        @if ($this->unassignedTerminals->isNotEmpty())
            <x-admin.form-card title="Maquininhas sem filial">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Estas maquininhas já foram cadastradas. Escolha quais serão usadas nesta filial, sem ocupar uma nova licença.</p>
                <ul class="space-y-3">
                    @foreach ($this->unassignedTerminals as $terminal)
                        <li class="flex min-w-0 flex-col gap-3 sm:flex-row sm:items-center sm:justify-between" wire:key="unassigned-terminal-{{ $terminal->id }}">
                            <span class="min-w-0 break-words text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $terminal->name }}</span>
                            <flux:button size="sm" wire:click="assignToBranch({{ $terminal->id }})" wire:confirm="Usar esta maquininha somente em {{ $branch->name }}?" wire:loading.attr="disabled">Usar nesta filial</flux:button>
                        </li>
                    @endforeach
                </ul>
            </x-admin.form-card>
        @endif

        <x-admin.form-card title="Maquininhas desta filial">
            @if ($this->terminals->isEmpty())
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Nenhuma maquininha vinculada a esta filial ainda.</p>
            @else
                <ul class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($this->terminals as $terminal)
                        <li class="flex min-w-0 flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between" wire:key="terminal-{{ $terminal->id }}">
                            <div class="min-w-0 space-y-1">
                                <p class="break-words font-medium text-neutral-800 dark:text-neutral-100">{{ $terminal->name }}</p>
                                <p class="break-all text-sm text-neutral-600 dark:text-neutral-400">
                                    {{ $terminal->acquirer_name ?? 'Credenciadora não identificada' }}
                                    @if ($terminal->serial_number) · série {{ $terminal->serial_number }} @endif
                                </p>
                            </div>
                            <div class="flex shrink-0 flex-wrap items-center gap-2">
                                <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $terminal->status === 'active' ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-400' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' }}">
                                    {{ $terminal->status === 'active' ? 'Ativa' : 'Aguardando vínculo' }}
                                </span>
                                @if ($terminal->status === 'pending_identification' && ! $pendingTerminalId && app('current.company')->pdv_module_enabled && app('current.company')->card_terminal_module_enabled)
                                    <flux:button size="sm" wire:click="restartLinking({{ $terminal->id }})" wire:loading.attr="disabled">Gerar novo QR</flux:button>
                                @endif
                                <flux:button size="sm" wire:click="deactivate({{ $terminal->id }})" wire:loading.attr="disabled" wire:confirm="Inativar esta maquininha? Ela sai do PDV desta filial e a licença fica livre.">Inativar</flux:button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-admin.form-card>

        <x-admin.form-card title="3. Use no PDV">
            <p class="text-sm text-neutral-600 dark:text-neutral-400">Quando a maquininha aparecer como Ativa, abra o PDV, selecione esta filial e escolha Cartão para enviar a cobrança. Confira também se cartão está habilitado nas formas de pagamento da filial.</p>
            <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                <flux:button :href="route('admin.branches.payments', $branch)">Configurar pagamentos</flux:button>
                @if (app('current.company')->pdv_module_enabled)
                    <flux:button :href="route('admin.pdv')" variant="primary">Abrir PDV</flux:button>
                @endif
            </div>
        </x-admin.form-card>
    </div>
</div>

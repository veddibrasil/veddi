<div class="w-full min-w-0 space-y-6" @if($pendingTerminalId) wire:poll.4s="checkLinking" @endif>
    <x-admin.page-header :title="'Maquininhas — ' . $branch->name" :description="'O PDV envia o valor do cartão para a máquina de '.$branch->name.' e recebe a confirmação do pagamento.'" />
    <x-admin.branch-nav :branch="$branch" current="card-terminals" />

    <div class="max-w-4xl space-y-6">
        @if ($flash)
            <div class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-700/50 dark:bg-green-900/20 dark:text-green-400" role="status">{{ $flash }}</div>
        @endif

        @php $price = 'R$ '.number_format(\App\Services\Company\AddonModulePricing::terminalPrice(), 2, ',', '.'); @endphp

        @if (! $branch->hasModule('pdv'))
            <x-admin.form-card title="1. Ative o PDV">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">A maquininha integrada custa {{ $price }} por mês cada e fica disponível assim que o módulo PDV estiver ativo nesta filial.</p>
                <flux:button variant="primary" :href="route('admin.billing', $setupStep !== null ? ['origem' => 'guia', 'volta' => $setupStep] : [])">Ativar PDV</flux:button>
            </x-admin.form-card>
        @else
            <div class="flex flex-col gap-3 rounded-xl border border-neutral-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700 dark:bg-zinc-800">
                <div>
                    <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $this->linkedTerminalsCount }} {{ $this->linkedTerminalsCount === 1 ? 'maquininha vinculada' : 'maquininhas vinculadas' }}</p>
                    <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-400">
                        {{ $price }} por maquininha por mês, na mesma fatura do plano.
                        @if ($this->billedCount > 0)
                            Nesta filial: {{ $this->billedCount }} na fatura.
                        @endif
                    </p>
                </div>
                <a href="{{ route('admin.billing', $setupStep !== null ? ['origem' => 'guia', 'volta' => $setupStep] : []) }}" class="inline-flex min-h-8 w-fit items-center text-sm font-semibold text-brand-600 hover:underline max-sm:min-h-11 dark:text-brand-400">Ver assinatura →</a>
            </div>

            @if ($this->awaitingActivation)
                <x-admin.alert variant="warning" role="status">Assine o plano para vincular maquininhas.</x-admin.alert>
            @endif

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

            @if ($this->needsBranchDocument || $editingDocument)
                <x-admin.form-card x-reveal="editingDocument" :title="$this->needsBranchDocument ? '2. Cadastre o CPF ou CNPJ da filial' : 'CPF ou CNPJ da filial'">
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">
                        @if ($this->needsBranchDocument)
                            Para vincular uma maquininha, cadastre o CPF ou CNPJ de {{ $branch->name }}. Use o documento do titular das maquininhas.
                        @else
                            O novo documento vale para as próximas maquininhas. As já vinculadas continuam como estão.
                        @endif
                    </p>
                    <form wire:submit="saveDocument" x-enter-next class="space-y-4">
                        <flux:input wire:model="branchDocument" label="CPF ou CNPJ" placeholder="Somente números ou com pontuação" maxlength="18" inputmode="numeric" autocomplete="off" required />
                        <div class="flex flex-col gap-3 sm:flex-row">
                            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveDocument">Salvar CPF/CNPJ</flux:button>
                            @if ($editingDocument)
                                <flux:button type="button" wire:click="cancelDocumentEdit">Cancelar</flux:button>
                            @endif
                        </div>
                    </form>
                </x-admin.form-card>
            @elseif ($this->branchDocumentInUse)
                <div class="flex flex-col gap-3 rounded-xl border border-neutral-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700 dark:bg-zinc-800">
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">CPF/CNPJ usado nas maquininhas desta filial: <span class="font-medium text-neutral-800 dark:text-neutral-100">{{ $this->branchDocumentInUse }}</span></p>
                    <flux:button size="sm" wire:click="editDocument">Alterar</flux:button>
                </div>
            @endif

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
                        <flux:button wire:click="cancelLinking" wire:loading.attr="disabled"
                            wire:confirm="Se a maquininha estiver na fatura, ela sai a partir do próximo vencimento, sem estorno do período já cobrado."
                            data-confirm-title="Cancelar vínculo?"
                            data-confirm-action="Cancelar vínculo"
                            data-confirm-variant="danger">Cancelar vínculo</flux:button>
                    </div>
                </x-admin.form-card>
            @elseif (! $this->needsBranchDocument && ! $this->awaitingActivation)
                <x-admin.form-card title="2. Adicione a maquininha">
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">Dê um nome para identificar a máquina no PDV desta filial. Depois, leia o QR pelo aplicativo da maquininha.</p>
                    <form wire:submit="startLinking" x-enter-next class="flex flex-col items-stretch gap-4 sm:flex-row sm:items-end">
                        <div class="min-w-0 flex-1">
                            <flux:input wire:model="name" label="Nome no PDV" placeholder="Ex.: Caixa 1" maxlength="60" required />
                        </div>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="startLinking">
                            <span wire:loading.remove wire:target="startLinking">Gerar QR de vínculo</span>
                            <span wire:loading wire:target="startLinking">Gerando QR…</span>
                        </flux:button>
                    </form>

                    @if ($linkQuote)
                        <x-admin.alert variant="warning" heading="Maquininha cobrada na assinatura" role="alert">
                            <p>
                                Cobrado agora no cartão salvo: <strong>R$ {{ number_format($linkQuote['charge_now'], 2, ',', '.') }}</strong>
                                (proporcional até {{ $linkQuote['next_due_date'] }}). A mensalidade passa a ser
                                <strong>R$ {{ number_format($linkQuote['monthly_total'], 2, ',', '.') }}</strong>.
                            </p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <flux:button type="button" variant="primary" wire:click="confirmLinking" wire:loading.attr="disabled">Confirmar e gerar QR</flux:button>
                                <flux:button type="button" variant="ghost" wire:click="cancelQuote">Cancelar</flux:button>
                            </div>
                        </x-admin.alert>
                    @endif
                </x-admin.form-card>
            @endif
        @endif

        @if ($this->unassignedTerminals->isNotEmpty())
            <x-admin.form-card title="Maquininhas sem filial">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Estas maquininhas já foram cadastradas. Escolha quais serão usadas nesta filial.</p>
                <ul class="space-y-3">
                    @foreach ($this->unassignedTerminals as $terminal)
                        <li class="flex min-w-0 flex-col gap-3 sm:flex-row sm:items-center sm:justify-between" wire:key="unassigned-terminal-{{ $terminal->id }}">
                            <span class="min-w-0 break-words text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $terminal->name }}</span>
                            <flux:button size="sm" wire:click="assignToBranch({{ $terminal->id }})"
                                wire:confirm="Usar esta maquininha somente em {{ $branch->name }}?"
                                data-confirm-title="Vincular maquininha à filial?"
                                data-confirm-action="Usar nesta filial"
                                data-confirm-variant="primary"
                                wire:loading.attr="disabled">Usar nesta filial</flux:button>
                        </li>
                    @endforeach
                </ul>
            </x-admin.form-card>
        @endif

        <x-admin.form-card title="Maquininhas desta filial">
            @error('testPrint')
                <div class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-400" role="alert">{{ $message }}</div>
            @enderror
            @if ($this->terminals->isEmpty())
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Nenhuma maquininha vinculada a esta filial ainda.</p>
            @else
                <ul class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($this->terminals as $terminal)
                        @php
                            $failures24h = $this->recentSendFailures[$terminal->id] ?? 0;
                            $kioskName = $this->terminalKioskUsage[$terminal->id] ?? null;
                        @endphp
                        <li class="flex min-w-0 flex-col gap-3 py-4" wire:key="terminal-{{ $terminal->id }}">
                            <div class="flex min-w-0 flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div class="min-w-0 space-y-1">
                                    <p class="break-words font-medium text-neutral-800 dark:text-neutral-100">{{ $terminal->name }}</p>
                                    <p class="break-all text-sm text-neutral-600 dark:text-neutral-400">
                                        {{ $terminal->acquirer_name ?? 'Credenciadora não identificada' }}
                                        @if ($terminal->serial_number) · série {{ $terminal->serial_number }} @endif
                                    </p>
                                    @if ($kioskName)
                                        <p class="text-xs font-medium text-blue-600 dark:text-blue-400">Totem: {{ $kioskName }}</p>
                                    @endif
                                    @if ($terminal->status === 'active' && $terminal->external_terminal_id && config('pdv.pix_nfc_enabled', true))
                                        <p class="text-xs text-neutral-600 dark:text-neutral-400">Pix por aproximação exige adquirente e Smart POS compatíveis.</p>
                                    @endif
                                    @if ($terminal->status === 'active')
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                            {{ $terminal->last_operation_at ? 'Última operação: '.$terminal->last_operation_at->format('d/m H:i') : 'Nenhuma operação registrada ainda' }}
                                            @if ($failures24h > 0)
                                                · <span class="font-semibold text-amber-700 dark:text-amber-300">{{ $failures24h }} {{ $failures24h === 1 ? 'falha de envio' : 'falhas de envio' }} nas últimas 24h</span>
                                            @endif
                                        </p>
                                    @endif
                                </div>
                                <div class="flex shrink-0 flex-wrap items-center gap-2">
                                    <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $terminal->status === 'active' ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-400' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' }}">
                                        {{ $terminal->status === 'active' ? 'Ativa' : 'Aguardando vínculo' }}
                                    </span>
                                    @if ($terminal->status === 'active' && $terminal->external_terminal_id)
                                        <flux:button size="sm" wire:click="testPrint({{ $terminal->id }})" wire:loading.attr="disabled" wire:target="testPrint({{ $terminal->id }})">Testar impressão</flux:button>
                                        @if (config('pdv.pix_nfc_enabled', true))
                                            <button type="button" role="switch" aria-checked="{{ $terminal->pix_nfc_enabled ? 'true' : 'false' }}"
                                                wire:click="togglePixNfc({{ $terminal->id }})" wire:loading.attr="disabled" wire:target="togglePixNfc({{ $terminal->id }})"
                                                aria-describedby="nfc-hint-{{ $terminal->id }}"
                                                class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-neutral-300 px-3 text-sm font-medium text-neutral-800 hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 sm:min-h-8 dark:border-zinc-600 dark:text-neutral-100 dark:hover:bg-zinc-800">
                                                <span class="relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors {{ $terminal->pix_nfc_enabled ? 'bg-emerald-600' : 'bg-neutral-400 dark:bg-zinc-600' }}" aria-hidden="true">
                                                    <span class="absolute left-0.5 size-4 rounded-full bg-white transition-transform {{ $terminal->pix_nfc_enabled ? 'translate-x-4' : '' }}"></span>
                                                </span>
                                                Pix por aproximação (NFC)
                                            </button>
                                            <span id="nfc-hint-{{ $terminal->id }}" class="sr-only">Requer adquirente e maquininha Smart POS compatíveis. Se o terminal não suportar, o Pix segue pelo QR Code.</span>
                                        @endif
                                    @endif
                                    @if ($kioskName)
                                        <flux:button size="sm" wire:click="releaseFromKiosk({{ $terminal->id }})" wire:loading.attr="disabled"
                                            wire:confirm="Liberar maquininha {{ $terminal->name }} do totem {{ $kioskName }}? Ela continuará disponível no PDV desta filial."
                                            data-confirm-title="Liberar do totem?"
                                            data-confirm-action="Liberar"
                                            data-confirm-variant="primary">Liberar do totem</flux:button>
                                    @endif
                                    @if ($terminal->status === 'active' && $this->allBranches->count() > 1 && $terminalToMove !== $terminal->id)
                                        <flux:button size="sm" wire:click="openMove({{ $terminal->id }})" wire:loading.attr="disabled">Mover para filial</flux:button>
                                    @endif
                                    @if ($terminal->status === 'pending_identification' && ! $pendingTerminalId && $branch->hasModule('pdv') && ! $this->needsBranchDocument && ! $this->awaitingActivation)
                                        <flux:button size="sm" :variant="$terminal->identification_reference ? null : 'primary'" wire:click="restartLinking({{ $terminal->id }})" wire:loading.attr="disabled">
                                            {{ $terminal->identification_reference ? 'Gerar novo QR' : 'Gerar QR de vínculo' }}
                                        </flux:button>
                                    @endif
                                    <flux:button size="sm" wire:click="deactivate({{ $terminal->id }})" wire:loading.attr="disabled"
                                        wire:confirm="Ela sairá do PDV desta filial. Se estiver na fatura, a mensalidade cai no próximo vencimento, sem estorno."
                                        data-confirm-title="Inativar maquininha?"
                                        data-confirm-action="Inativar"
                                        data-confirm-variant="danger">Inativar</flux:button>
                                </div>
                            </div>
                            {{-- Painel inline de mover para outra filial --}}
                            @if ($terminalToMove === $terminal->id)
                                <div class="rounded-lg border border-neutral-200 bg-neutral-50 p-4 dark:border-zinc-600 dark:bg-zinc-900/50">
                                    <p class="mb-3 text-sm font-medium text-neutral-700 dark:text-neutral-300">Mover <strong>{{ $terminal->name }}</strong> para outra filial</p>
                                    <p class="mb-3 text-xs text-neutral-500 dark:text-neutral-400">A maquininha será liberada de qualquer totem e ficará disponível no PDV da filial de destino.</p>
                                    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                                        <div class="min-w-0 flex-1">
                                            <flux:select wire:model="targetBranchId" label="Filial de destino" size="sm">
                                                <flux:select.option value="">Escolha a filial...</flux:select.option>
                                                @foreach ($this->allBranches as $b)
                                                    @if ($b->id !== $branch->id)
                                                        <flux:select.option :value="$b->id">{{ $b->name }}</flux:select.option>
                                                    @endif
                                                @endforeach
                                            </flux:select>
                                        </div>
                                        <flux:button size="sm" variant="primary" wire:click="moveToBranch" wire:loading.attr="disabled" wire:target="moveToBranch">Mover</flux:button>
                                        <flux:button size="sm" wire:click="cancelMove">Cancelar</flux:button>
                                    </div>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-admin.form-card>

        <x-admin.form-card title="3. Use no PDV">
            <p class="text-sm text-neutral-600 dark:text-neutral-400">Quando a maquininha aparecer como Ativa, abra o PDV, selecione esta filial e escolha Cartão para enviar a cobrança. Confira também se cartão está habilitado nas formas de pagamento da filial.</p>
            <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                <flux:button :href="$setupStep !== null ? route('admin.setup', ['passo' => 'pagamentos', 'filial' => $branch->id]) : route('admin.branches.payments', $branch)">Configurar pagamentos</flux:button>
                @if ($branch->hasModule('pdv'))
                    <flux:button :href="route('admin.pdv', $setupStep !== null ? ['origem' => 'guia', 'passo' => $setupStep, 'filial' => $branch->id] : [])" variant="primary">Abrir PDV</flux:button>
                @endif
            </div>
        </x-admin.form-card>
    </div>
</div>

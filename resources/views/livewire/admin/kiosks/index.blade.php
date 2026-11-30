<div class="w-full min-w-0 space-y-6">
    <x-admin.page-header title="Totens de autoatendimento">
        @if ($this->company->canUseKiosk())
            <x-slot:actions>
                <flux:button variant="primary" wire:click="create">Novo totem</flux:button>
            </x-slot:actions>
        @endif
    </x-admin.page-header>

    @if ($flash)
        <div class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-700/50 dark:bg-green-900/20 dark:text-green-400" role="status">{{ $flash }}</div>
    @endif

    @if (! $this->company->canUseKiosk())
        <x-admin.form-card title="Módulo Totem">
            <p class="text-sm text-neutral-600 dark:text-neutral-400">
                O totem de autoatendimento é um módulo adicional ({{ 'R$ '.number_format((float) config('kiosk.addon_monthly_price'), 2, ',', '.') }}/mês por empresa). Fale com o suporte para ativar.
            </p>
        </x-admin.form-card>
    @endif

    {{-- Código de pareamento: aparece uma vez --}}
    @if ($issuedCode)
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-5 dark:border-amber-700 dark:bg-amber-900/20" role="alert">
            <p class="text-sm font-medium text-amber-900 dark:text-amber-200">Digite este código no totem, em <strong>/totem/parear</strong>. Ele vale {{ config('kiosk.pairing.ttl_minutes') }} minutos, serve uma vez e não será mostrado de novo.</p>
            <p class="mt-3 font-mono text-4xl font-bold tracking-[0.3em] text-amber-950 dark:text-amber-100">{{ $issuedCode }}</p>
            <flux:button class="mt-4" wire:click="dismissCode">Já digitei</flux:button>
        </div>
    @endif

    {{-- Lista --}}
    <div class="grid gap-4 lg:grid-cols-2">
        @forelse ($this->kiosks as $kiosk)
            <div class="rounded-xl border border-neutral-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-800" wire:key="kiosk-{{ $kiosk->id }}">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h3 class="text-base font-semibold text-neutral-900 dark:text-neutral-100">{{ $kiosk->name }}</h3>
                        <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ $kiosk->branch?->name }}</p>
                    </div>
                    <div class="flex flex-col items-end gap-1">
                        @if (! $kiosk->isActive())
                            <flux:badge color="zinc">Desativado</flux:badge>
                        @elseif ($kiosk->isOnline())
                            <flux:badge color="green">Online</flux:badge>
                        @elseif ($kiosk->last_seen_at)
                            <flux:badge color="amber">Offline · visto {{ $kiosk->last_seen_at->diffForHumans() }}</flux:badge>
                        @else
                            <flux:badge color="zinc">Nunca conectou</flux:badge>
                        @endif
                    </div>
                </div>
                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
                    <dt class="text-neutral-500">Pagamento</dt>
                    <dd>{{ collect($kiosk->payment_methods)->map(fn ($m) => ['card' => 'Cartão', 'pix' => 'Pix', 'counter' => 'Caixa'][$m] ?? $m)->implode(', ') }}</dd>
                    <dt class="text-neutral-500">Maquininha</dt>
                    <dd>{{ $kiosk->paymentTerminal?->name ?? '—' }}</dd>
                    <dt class="text-neutral-500">Impressão</dt>
                    <dd>{{ ['none' => 'Só na tela', 'device' => 'Impressora do aparelho', 'smartpos' => 'Maquininha'][$kiosk->printer_mode] ?? $kiosk->printer_mode }}</dd>
                    @if ($kiosk->app_version)<dt class="text-neutral-500">Versão</dt><dd>{{ $kiosk->app_version }}</dd>@endif
                </dl>
                <div class="mt-4 flex flex-wrap gap-2">
                    <flux:button size="sm" variant="primary" wire:click="issueCode({{ $kiosk->id }})">Gerar código de pareamento</flux:button>
                    <flux:button size="sm" wire:click="edit({{ $kiosk->id }})">Configurar</flux:button>
                    <flux:button size="sm" wire:click="revoke({{ $kiosk->id }})" wire:confirm="Desconectar o aparelho deste totem? Ele volta à tela de pareamento.">Desconectar aparelho</flux:button>
                    <flux:button size="sm" wire:click="toggle({{ $kiosk->id }})">{{ $kiosk->isActive() ? 'Desativar' : 'Ativar' }}</flux:button>
                    <flux:button size="sm" variant="danger" wire:click="remove({{ $kiosk->id }})" wire:confirm="Excluir este totem?">Excluir</flux:button>
                </div>
            </div>
        @empty
            @if ($this->company->canUseKiosk())
                <p class="text-sm text-neutral-600 dark:text-neutral-400">Nenhum totem cadastrado. Cadastre o primeiro e libere os produtos que ele pode vender (em Produtos, "Disponível no totem").</p>
            @endif
        @endforelse
    </div>

    {{-- Formulário --}}
    @if ($showForm)
        <x-admin.form-card :title="$editingId ? 'Configurar totem' : 'Novo totem'">
            <form wire:submit="save" class="space-y-5">
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="name" label="Nome do totem" placeholder="Totem balcão" required />
                    <flux:select wire:model.live="branchId" label="Filial">
                        @foreach ($this->branches as $branch)
                            <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium text-neutral-800 dark:text-neutral-200">Formas de pagamento</legend>
                    <flux:checkbox wire:model.live="methods" value="counter" label="Pagar no caixa (o cliente recebe a senha e paga no balcão)" />
                    <flux:checkbox wire:model.live="methods" value="pix" label="Pix na tela (CPF obrigatório)" />
                    <flux:checkbox wire:model.live="methods" value="card" label="Cartão na maquininha dedicada (exige o módulo PDV)" />
                    @error('methods') <p class="text-sm text-red-600" role="alert">{{ $message }}</p> @enderror
                </fieldset>

                @if (in_array('card', $methods, true))
                    <flux:select wire:model="terminalId" label="Maquininha dedicada a este totem" placeholder="Escolha a maquininha">
                        @foreach ($this->terminals as $terminal)
                            <flux:select.option value="{{ $terminal->id }}">{{ $terminal->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <p class="text-xs text-neutral-500">A maquininha escolhida deixa de aparecer no PDV. Vincule-a antes em Filiais › Maquininhas.</p>
                    @error('terminalId') <p class="text-sm text-red-600" role="alert">{{ $message }}</p> @enderror
                @endif

                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:select wire:model="printerMode" label="Impressão da senha">
                        <flux:select.option value="none">Só na tela</flux:select.option>
                        <flux:select.option value="device">Impressora do aparelho</flux:select.option>
                        <flux:select.option value="smartpos">Impressora da maquininha</flux:select.option>
                    </flux:select>
                    <flux:input wire:model="idleResetSeconds" type="number" min="30" max="600" label="Reiniciar após (s) sem toque" />
                    <flux:input wire:model="paymentWaitSeconds" type="number" min="60" max="600" label="Espera do cartão (s)" />
                    <flux:input wire:model="pixWaitSeconds" type="number" min="60" max="900" label="Validade do QR na tela (s)" />
                    <flux:input wire:model="maxOpenCounterOrders" type="number" min="1" max="20" label="Pedidos abertos no caixa (máx.)" />
                    <flux:input wire:model="maxOrderTotal" label="Valor máximo por pedido (opcional)" placeholder="250,00" />
                </div>

                <fieldset class="grid gap-2 sm:grid-cols-2">
                    <flux:checkbox wire:model="askConsumption" label='Perguntar "Comer aqui / Para levar"' />
                    <flux:checkbox wire:model="askName" label="Perguntar o nome (para chamar)" />
                    <flux:checkbox wire:model="askCpf" label="Perguntar CPF na nota" />
                    <flux:checkbox wire:model="showSuggestions" label="Sugerir produtos antes de finalizar" />
                </fieldset>

                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:input wire:model="welcomeMessage" label="Mensagem de boas-vindas" placeholder="Peça aqui, sem fila" />
                    <flux:input wire:model="successMessage" label="Mensagem de sucesso" placeholder="Pedido confirmado!" />
                    <flux:input wire:model="terminalHint" label="Onde fica a maquininha" placeholder="à direita da tela" />
                </div>

                <flux:input wire:model="pin" type="password" inputmode="numeric" maxlength="{{ config('kiosk.pin.length') }}" label="PIN do menu administrativo (opcional)" description="{{ config('kiosk.pin.length') }} números. Deixe em branco para manter o atual." autocomplete="new-password" />
                @error('pin') <p class="text-sm text-red-600" role="alert">{{ $message }}</p> @enderror

                <div class="rounded-lg bg-neutral-50 p-3 text-sm dark:bg-zinc-900">
                    <p class="font-medium">Cores da sua empresa no totem (contraste)</p>
                    <ul class="mt-1 space-y-0.5">
                        @foreach ($this->themeChecks as [$label, $ratio, $minimum])
                            <li>{{ $ratio >= $minimum ? '✓' : '✗' }} {{ $label }}: {{ number_format($ratio, 1, ',', '') }}:1 (mínimo {{ number_format($minimum, 1, ',', '') }}:1)</li>
                        @endforeach
                    </ul>
                    <p class="mt-1 text-xs text-neutral-500">Se alguma cor da marca não passar, o totem ajusta o texto sozinho para continuar legível.</p>
                </div>

                <div class="flex gap-2">
                    <flux:button type="submit" variant="primary">Salvar</flux:button>
                    <flux:button type="button" wire:click="closeForm">Cancelar</flux:button>
                </div>
            </form>
        </x-admin.form-card>
    @endif
</div>

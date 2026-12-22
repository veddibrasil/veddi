<div class="w-full min-w-0 space-y-6">
    <x-admin.page-header title="Totens" description="Autoatendimento: o cliente pede e paga sozinho e recebe a senha de retirada.">
        @if ($this->company->canUseKiosk())
            <x-slot:actions>
                <flux:button variant="outline" icon="banknotes" :href="route('admin.kiosks.counter')" wire:navigate>Fila do caixa</flux:button>
                <x-admin.button icon="plus" wire:click="create">Novo totem</x-admin.button>
            </x-slot:actions>
        @endif
    </x-admin.page-header>

    @if ($setupStep !== null && $this->company->canUseKiosk())
        <div class="flex flex-wrap items-center justify-end gap-2">
            <x-admin.button icon="plus" wire:click="create">Novo totem</x-admin.button>
        </div>
    @endif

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


    {{-- Link do totem e como instalar --}}
    @if ($this->company->canUseKiosk())
        <x-admin.form-card title="Link do totem e como instalar">
            <p class="text-sm text-neutral-600 dark:text-neutral-400">
                O totem é um aplicativo que abre pelo navegador do aparelho (tablet, totem Android ou computador com tela touch). Você abre o endereço abaixo,
                instala o app para ele rodar em tela cheia e faz o pareamento com um código gerado aqui. Depois disso o cliente escolhe o pedido, paga sozinho
                e recebe uma senha de retirada; o pedido só vai para a cozinha depois de pago.
            </p>

            <div class="grid gap-4 md:grid-cols-2">
                <x-admin.copy-field label="Endereço do totem (abrir no aparelho)" :value="$this->totemUrl">
                    <flux:button type="button" href="{{ $this->totemUrl }}" target="_blank" rel="noopener" class="shrink-0">Abrir</flux:button>
                </x-admin.copy-field>
                <x-admin.copy-field label="Endereço de pareamento (digitar o código)" :value="$this->pairUrl" />
            </div>

            <details class="group rounded-lg border border-neutral-200 p-4 dark:border-zinc-700">
                <summary class="cursor-pointer text-sm font-semibold text-neutral-800 dark:text-neutral-100">Passo a passo da instalação</summary>
                <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm text-neutral-700 dark:text-neutral-300">
                    <li><strong>Prepare o cardápio.</strong> Em Produtos, marque "Disponível no totem" em cada item que ele pode vender. Depois clique em <em>Novo totem</em> aqui e configure filial, formas de pagamento e mensagens.</li>
                    <li><strong>Abra o endereço do totem</strong> no aparelho, usando o Chrome (Android e Windows), o Edge (Windows) ou o Safari (iPad). Use o endereço copiado acima.</li>
                    <li>
                        <strong>Instale o app.</strong>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            <li><strong>Android (Chrome):</strong> toque em "Instalar o totem" na tela de pareamento ou, no menu ⋮, em "Instalar app" / "Adicionar à tela inicial".</li>
                            <li><strong>Windows (Chrome ou Edge):</strong> clique no ícone de instalar na barra de endereço, ou no menu ⋮ em "Salvar e compartilhar" › "Instalar página como app".</li>
                            <li><strong>iPad (Safari):</strong> toque em Compartilhar e em "Adicionar à Tela de Início".</li>
                        </ul>
                    </li>
                    <li><strong>Abra o app instalado</strong> (ícone roxo "Totem") e, aqui, clique em <em>Gerar código de pareamento</em> no totem desejado.</li>
                    <li><strong>Digite o código no app.</strong> Ele vale {{ config('kiosk.pairing.ttl_minutes') }} minutos, serve uma vez e liga o aparelho a este totem e a esta filial. Pareie sempre dentro do app instalado.</li>
                    <li>
                        <strong>Trave o aparelho no totem.</strong> O app só funciona instalado (no navegador a tela fica coberta pedindo a instalação) e só libera com o PIN (toque longo de 3 s no logo da tela inicial, depois "Liberar o aparelho"). Para impedir também o Home e os atalhos do sistema, ligue o bloqueio do próprio aparelho:
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            <li><strong>Android:</strong> Configurações › Segurança › "Fixação de app" (ou "Fixar tela") ligada e "Pedir PIN antes de liberar". Abra o totem, toque em Recentes e em "Fixar". Para soltar, o Android pede o PIN do aparelho.</li>
                            <li><strong>Windows:</strong> Configurações › Contas › "Acesso atribuído" (quiosque de um app) com o Edge em tela cheia apontando para o endereço do totem. A combinação de saída é definida no Windows.</li>
                            <li><strong>iPad:</strong> Ajustes › Acessibilidade › "Acesso Guiado" ligado com código; abra o app e clique três vezes no botão lateral.</li>
                        </ul>
                    </li>
                    <li><strong>Cozinha.</strong> A impressão do pedido sai pela estação do Veddi com QZ Tray aberta. Para a TV do salão, use o painel de senhas mais abaixo.</li>
                </ol>
                <p class="mt-3 text-xs text-neutral-500">Sem internet o app mostra uma tela de espera e volta sozinho quando a conexão voltar. Para trocar o aparelho, use "Desconectar aparelho" e gere um novo código.</p>
            </details>
        </x-admin.form-card>
    @endif

    {{-- Código de pareamento: aparece uma vez --}}
    @if ($issuedCode)
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-5 dark:border-amber-700 dark:bg-amber-900/20" role="alert">
            <p class="text-sm font-medium text-amber-900 dark:text-amber-200">Digite este código no totem, em <strong>{{ $this->pairUrl }}</strong>. Ele vale {{ config('kiosk.pairing.ttl_minutes') }} minutos, serve uma vez e não será mostrado de novo.</p>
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
                    <dt class="text-neutral-500">Nota fiscal</dt>
                    <dd>{{ $kiosk->issue_fiscal_note ? 'Ligada' : 'Desligada' }}</dd>
                    <dt class="text-neutral-500">Bloqueio</dt>
                    <dd>
                        @if (! $kiosk->lock_screen)
                            Desligado
                        @elseif (! $kiosk->isOnline() || $kiosk->last_fullscreen === null)
                            Ligado
                        @elseif ($kiosk->last_fullscreen || $kiosk->last_display_mode === 'standalone')
                            Ligado · {{ config('kiosk.require_install') ? 'app instalado' : ($kiosk->last_display_mode === 'standalone' ? 'app instalado' : 'tela cheia') }}
                        @else
                            <span class="font-medium text-amber-700 dark:text-amber-400">Ligado · {{ config('kiosk.require_install') ? 'app não instalado (tela coberta)' : 'fora da tela cheia' }}</span>
                        @endif
                    </dd>
                    @if ($kiosk->app_version)<dt class="text-neutral-500">Versão</dt><dd>{{ $kiosk->app_version }}</dd>@endif
                </dl>
                <div class="mt-4 flex flex-wrap gap-2">
                    <flux:button size="sm" variant="primary" wire:click="issueCode({{ $kiosk->id }})">Gerar código de pareamento</flux:button>
                    <flux:button size="sm" wire:click="edit({{ $kiosk->id }})">Configurar</flux:button>
                    <flux:button size="sm" wire:click="revoke({{ $kiosk->id }})"
                        wire:confirm="Ele volta à tela de pareamento."
                        data-confirm-title="Desconectar aparelho deste totem?"
                        data-confirm-action="Desconectar"
                        data-confirm-variant="warning">Desconectar aparelho</flux:button>
                    <flux:button size="sm" wire:click="toggle({{ $kiosk->id }})">{{ $kiosk->isActive() ? 'Desativar' : 'Ativar' }}</flux:button>
                    <flux:button size="sm" variant="ghost" class="!text-red-600 dark:!text-red-400" wire:click="remove({{ $kiosk->id }})"
                        wire:confirm="Esta ação não pode ser desfeita."
                        data-confirm-title="Excluir este totem?"
                        data-confirm-action="Excluir"
                        data-confirm-variant="danger">Excluir</flux:button>
                </div>
            </div>
        @empty
            @if ($this->company->canUseKiosk())
                <x-admin.empty-state class="col-span-full" icon="computer-desktop" title="Nenhum totem cadastrado">
                    Cadastre o primeiro e libere, em Produtos, o que ele pode vender.
                    <x-slot:action>
                        <x-admin.button icon="plus" wire:click="create">Cadastrar totem</x-admin.button>
                    </x-slot:action>
                </x-admin.empty-state>
            @endif
        @endforelse
    </div>

    {{-- Painel de senhas (TV) --}}
    @if ($this->company->canUseKiosk() && $this->boardBranches->isNotEmpty())
        <x-admin.form-card title="Painel de senhas (TV do salão)">
            <p class="text-sm text-neutral-600 dark:text-neutral-400">
                Tela branca para a TV: mostra as senhas dos pedidos do totem em duas colunas, <strong>Preparando</strong> (já pagos, em produção) e <strong>Pronto</strong> (retire no balcão).
                A senha passa para "Pronto" quando a cozinha marca o pedido como pronto e sai da tela depois de {{ config('kiosk.queue_board.ready_minutes') }} minutos.
                Só aparece o número da senha, nunca nome, valor ou itens.
            </p>

            <div class="space-y-4">
                @foreach ($this->boardBranches as $branch)
                    <div class="rounded-lg border border-neutral-200 p-4 dark:border-zinc-700" wire:key="board-{{ $branch->id }}">
                        <p class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ $branch->name }}</p>
                        @if ($branch->board_url)
                            <x-admin.copy-field class="mt-2" label="Link do painel (abrir na TV)" :value="$branch->board_url">
                                <flux:button type="button" href="{{ $branch->board_url }}" target="_blank" rel="noopener" class="shrink-0">Abrir</flux:button>
                            </x-admin.copy-field>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <flux:button size="sm" wire:click="generateBoardLink({{ $branch->id }})"
                                    wire:confirm="O link atual para de funcionar e a TV precisa abrir o novo."
                                    data-confirm-title="Gerar um novo link?"
                                    data-confirm-action="Trocar link"
                                    data-confirm-variant="warning">Trocar link</flux:button>
                                <flux:button size="sm" wire:click="revokeBoardLink({{ $branch->id }})"
                                    wire:confirm="A TV desta filial deixa de mostrar as senhas."
                                    data-confirm-title="Desativar painel de senhas?"
                                    data-confirm-action="Desativar"
                                    data-confirm-variant="danger">Desativar</flux:button>
                            </div>
                        @else
                            <p class="mt-1 text-sm text-neutral-500">Ainda sem painel nesta filial.</p>
                            <flux:button class="mt-2" size="sm" variant="primary" wire:click="generateBoardLink({{ $branch->id }})">Criar link do painel</flux:button>
                        @endif
                    </div>
                @endforeach
            </div>

            <details class="rounded-lg border border-neutral-200 p-4 dark:border-zinc-700">
                <summary class="cursor-pointer text-sm font-semibold text-neutral-800 dark:text-neutral-100">Como colocar na TV e instalar o app da fila</summary>
                <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm text-neutral-700 dark:text-neutral-300">
                    <li>Abra o navegador da TV (Smart TV, TV box, Fire Stick ou um computador ligado por HDMI) e digite o link do painel. Não precisa de login.</li>
                    <li>
                        <strong>Instale o app "Senhas"</strong> (é um app separado do totem, com ícone verde; os dois podem ficar no mesmo aparelho):
                        no Chrome ou Edge, clique em "Instalar o painel" (aparece no canto ao mexer o mouse ou tocar) ou no ícone de instalar da barra de endereço;
                        no iPad, Compartilhar › "Adicionar à Tela de Início". Instalado, ele abre direto no painel em tela cheia.
                    </li>
                    <li>Se o navegador da TV não instala apps, clique em "Tela cheia" (no mesmo canto) ou aperte F11 no computador.</li>
                    <li>Deixe a TV sem desligar a tela: o painel tenta manter a tela acesa e se atualiza sozinho a cada poucos segundos.</li>
                </ol>
                <p class="mt-3 text-xs text-neutral-500">Quem tem o link vê o painel. Não divulgue e use "Trocar link" se ele vazar (o app instalado precisa ser removido e instalado de novo pelo link novo). Ao desativar o módulo Totem o painel também para.</p>
            </details>
        </x-admin.form-card>
    @endif

    {{-- Formulário --}}
    @if ($showForm)
        <div id="kiosk-form" class="scroll-mt-6"></div>
        <x-admin.form-card :title="$editingId ? 'Configurar totem' : 'Novo totem'">
            <form wire:submit="save" x-enter-next class="space-y-5">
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
                    <flux:checkbox wire:model.live="methods" value="pix" label="Pix (na maquininha; QR na tela com CPF só em totem sem maquininha)" />
                    <flux:checkbox wire:model.live="methods" value="card" label="Cartão na maquininha (exige o módulo PDV)" />
                    @error('methods') <p class="text-sm text-red-600" role="alert">{{ $message }}</p> @enderror
                </fieldset>

                @if (array_intersect(['card', 'pix'], $methods) || $printerMode === 'smartpos')
                    <flux:select wire:model.live="terminalId" wire:key="kiosk-terminal-{{ $branchId }}" label="Maquininha deste totem">
                        {{-- Opção vazia habilitada: com `placeholder` (desabilitado) o navegador mostrava a 1ª maquininha sem escolhê-la. --}}
                        <flux:select.option value="">Escolha a maquininha</flux:select.option>
                        @foreach ($this->terminals as $terminal)
                            <flux:select.option value="{{ $terminal->id }}">{{ $terminal->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <p class="text-xs text-neutral-500">Obrigatória no cartão e para imprimir na maquininha. No Pix é opcional: com ela o cliente paga na máquina. O PDV também pode usá-la, uma cobrança por vez; vincule-a antes em Filiais › Maquininhas.</p>
                @endif

                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:select wire:model.live="printerMode" label="Impressão da senha">
                        <flux:select.option value="none">Só na tela</flux:select.option>
                        <flux:select.option value="device">Impressora do aparelho</flux:select.option>
                        <flux:select.option value="smartpos">Impressora da maquininha</flux:select.option>
                    </flux:select>
                    <flux:input wire:model="idleResetSeconds" type="number" min="30" max="600" label="Reiniciar após (s) sem toque" />
                    <flux:input wire:model="paymentWaitSeconds" type="number" min="60" max="600" label="Espera do cartão (s)" />
                    <flux:input wire:model="pixWaitSeconds" type="number" min="60" max="900" label="Validade do QR na tela (s)" />
                    <flux:input wire:model="maxOpenCounterOrders" type="number" min="0" max="200" label="Pedidos abertos no caixa (0 = sem limite)" />
                    <flux:input wire:model="maxOrderTotal" label="Valor máximo por pedido (opcional)" placeholder="250,00" />
                </div>
                <p class="text-xs text-neutral-500">
                    @if ($printerMode === 'smartpos')
                        O cupom com senha e recibo sai sozinho na maquininha. A nota fiscal (DANFE com QR Code) sai numa segunda impressão.
                    @elseif ($printerMode === 'device')
                        O cupom com senha e recibo sai sozinho na impressora ligada ao totem. A nota fiscal sai numa segunda impressão. Depois de parear, abra o menu administrativo do aparelho e escolha a impressora.
                    @else
                        Nada é impresso: o cliente anota ou fotografa a senha. Para entregar a senha em papel, escolha uma impressora.
                    @endif
                </p>

                <fieldset class="grid gap-2 sm:grid-cols-2">
                    <flux:checkbox wire:model="askConsumption" label='Perguntar "Comer aqui / Para levar"' />
                    <flux:checkbox wire:model="askName" label="Perguntar o nome (para chamar)" />
                    <flux:checkbox wire:model="askCpf" label="Perguntar CPF na nota" />
                    <flux:checkbox wire:model="showSuggestions" label="Sugerir produtos antes de finalizar" />
                    <flux:checkbox wire:model="showCoupon" label="Aceitar cupom de desconto" description="Usa os cupons ativos da empresa. Frete grátis não vale no totem." />
                </fieldset>

                <fieldset class="space-y-3 rounded-lg border border-neutral-200 p-4 dark:border-zinc-700">
                    <legend class="px-1 text-sm font-medium">Nota fiscal e segurança do aparelho</legend>
                    <flux:checkbox wire:model.live="issueFiscalNote" label="Emitir nota fiscal (NFC-e) dos pedidos deste totem" />
                    <p class="text-xs text-neutral-600 dark:text-neutral-400">
                        @if (! $issueFiscalNote)
                            Desligada: os pedidos do totem ficam "sem nota" no Controle de notas e podem ser emitidos por lá depois, como no PDV ao desmarcar "Emitir nota".
                        @elseif ($this->branchFiscal === 'auto')
                            Ligada: a nota sai pela emissão automática de NFC-e desta filial, depois que o pedido é pago.
                        @elseif ($this->branchFiscal === 'manual')
                            Ligada, mas a emissão automática desta filial está desligada: o totem não emite sozinho. Ligue "Emitir NFC-e automaticamente" em Fiscal para a nota sair no totem.
                        @else
                            Ligada, mas esta filial não tem configuração fiscal ativa: nenhuma nota será emitida até configurar em Fiscal.
                        @endif
                    </p>
                    @if ($issueFiscalNote && $printerMode !== 'none')
                        <flux:select wire:model="fiscalPrint" label="Impressão da nota fiscal">
                            <flux:select.option value="ask">Quando o cliente tocar em "Imprimir nota fiscal"</flux:select.option>
                            <flux:select.option value="auto">Automática, logo depois do cupom</flux:select.option>
                        </flux:select>
                        <p class="text-xs text-neutral-500">A nota sai separada do cupom com a senha, quando a SEFAZ autorizar. A automática só sai enquanto o cliente está na tela de pedido confirmado.</p>
                    @endif
                    <flux:checkbox wire:model.live="lockScreen" label="Bloquear o aparelho (app instalado obrigatório; só sai com o PIN)" />
                    <p class="text-xs text-neutral-600 dark:text-neutral-400">
                        No navegador o totem fica coberto até o app ser instalado; instalado, abre em tela cheia, trava atalhos e o botão voltar. O Home do Android e a tecla Windows só o sistema bloqueia: use "Fixar app" com PIN no Android, "Acesso atribuído" no Windows ou "Acesso Guiado" no iPad (passo a passo em Instalação).
                    </p>
                </fieldset>

                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:input wire:model="welcomeMessage" label="Mensagem de boas-vindas" placeholder="Peça aqui, sem fila" />
                    <flux:input wire:model="successMessage" label="Mensagem de sucesso" placeholder="Pedido confirmado!" />
                    <flux:input wire:model="terminalHint" label="Onde fica a maquininha" placeholder="à direita da tela" />
                </div>

                <fieldset class="space-y-3 rounded-lg border border-neutral-200 p-3 dark:border-zinc-700">
                    <legend class="px-1 text-sm font-medium">Aparência do totem</legend>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <flux:select wire:model="menuLayout" label="Categorias">
                            <flux:select.option value="rail">Coluna lateral</flux:select.option>
                            <flux:select.option value="tabs">Abas no topo</flux:select.option>
                        </flux:select>
                        <flux:select wire:model="columns" label="Colunas de produtos">
                            <flux:select.option value="auto">Automático</flux:select.option>
                            @foreach ([2, 3, 4, 5] as $n)<flux:select.option value="{{ $n }}">{{ $n }}</flux:select.option>@endforeach
                        </flux:select>
                        <flux:select wire:model="cornerStyle" label="Cantos">
                            <flux:select.option value="soft">Suaves</flux:select.option>
                            <flux:select.option value="sharp">Retos</flux:select.option>
                            <flux:select.option value="round">Bem redondos</flux:select.option>
                        </flux:select>
                        <flux:select wire:model="uiScale" label="Tamanho da interface" description:trailing="Acima de 1,2× só em tela de 15 polegadas ou mais.">
                            <flux:select.option value="0.80">0,8×</flux:select.option>
                            <flux:select.option value="1.00">1,0× (padrão)</flux:select.option>
                            <flux:select.option value="1.20">1,2×</flux:select.option>
                            <flux:select.option value="1.40">1,4×</flux:select.option>
                        </flux:select>
                        <flux:select wire:model="afterAdd" label="Depois de adicionar um produto com opções">
                            <flux:select.option value="confirm">Perguntar: continuar ou ver pedido</flux:select.option>
                            <flux:select.option value="snack">Aviso rápido com "Desfazer"</flux:select.option>
                        </flux:select>
                    </div>
                    <flux:checkbox wire:model="lowMode" label="Modo baixo (tela vertical alta): conteúdo na metade de baixo, ao alcance de quem está sentado" />
                </fieldset>

                <flux:input wire:model="pin" type="password" inputmode="numeric" maxlength="{{ config('kiosk.pin.length') }}" label="PIN do menu administrativo{{ $lockScreen ? ' (obrigatório com o bloqueio ligado)' : ($terminalId && array_intersect($methods, ['card', 'pix']) ? ' (obrigatório com a maquininha)' : ' (opcional)') }}" description="{{ config('kiosk.pin.length') }} números. Deixe em branco para manter o atual." autocomplete="new-password" />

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
                    <flux:button type="submit" variant="primary">Salvar totem</flux:button>
                    <flux:button type="button" wire:click="closeForm">Cancelar</flux:button>
                </div>
            </form>
        </x-admin.form-card>
    @endif
</div>

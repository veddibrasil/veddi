@php
    $intros = [
        'empresa' => 'Confira o nome e o prefixo dos pedidos. Logo e frases são opcionais.',
        'filial' => 'Endereço completo e horários. Mesmo que os horários já pareçam certos, salve para confirmar.',
        'entrega' => 'Diga se a filial entrega e quanto cobra (valor 0 = entrega grátis). Se não entrega, desligue a opção e salve.',
        'pagamentos' => 'Escolha o que você aceita em cada modalidade e salve. Sem salvar, tudo fica ligado.',
        'categorias' => 'Crie os grupos do cardápio, por exemplo Lanches e Bebidas.',
        'produtos' => 'Cadastre ao menos um produto com preço, categoria e esta filial marcada.',
        'operacao' => 'Ajustes de funcionamento. Faça os que fizerem sentido para a loja, direto aqui.',
        'impressora' => 'Para imprimir pedidos e recibos. Precisa do QZ Tray no computador.',
        'equipe' => 'Cada pessoa com o próprio login.',
        'modulos' => 'Veja o que dá para adicionar à sua loja. Pode decidir depois em Assinatura.',
        'fiscal' => 'Dados para emitir NFC-e. Confirme os códigos com o contador e o credenciamento na SEFAZ.',
        'pdv' => 'Libere os produtos para o PDV abaixo e, depois, abra o caixa para fazer uma venda de teste e fechar.',
        'maquininha' => 'Opcional: o PDV envia a cobrança direto para a maquininha.',
        'totem' => 'Cadastre o totem, libere produtos para ele e pareie o aparelho.',
        'estoque' => 'Cadastre os insumos (ou use a Lista pronta), faça a contagem/entrada inicial e vincule as fichas técnicas dos produtos.',
        'entregas' => 'Cadastre seus entregadores próprios para montar rotas no despacho e fechar o acerto do turno.',
        'financeiro' => 'Cadastre sua conta bancária principal e revise as taxas da maquininha e dos marketplaces.',
        'integracoes' => 'Receba os pedidos dos marketplaces no mesmo painel.',
        'teste' => 'Antes de divulgar, faça um pedido como cliente e aceite direto por aqui.',
        'garcom' => 'Crie o login de quem atende as mesas. Ele só vê comandas, sem o caixa.',
        'opcionais' => 'Nada aqui impede de vender. Abra o que fizer sentido agora ou continue e volte depois.',
        'pronto' => 'Seus clientes já podem pedir. Abaixo, suas filiais e o que dá para acrescentar quando quiser.',
        'nova-filial' => 'Cadastre uma filial de cada vez. Você pode copiar cardápio, horários e formas de pagamento de uma filial existente para terminar rapidinho.',
    ];

    // As poucas telas que abrem fora (PDV, Assinatura) voltam exatamente para o mesmo passo e filial.
    $back = array_filter(['origem' => 'guia', 'passo' => $step, 'filial' => $branchId]);

    $canImportMenu = in_array($step, ['categorias', 'produtos'], true)
        && $branch
        && config('ai.menu_import_enabled', true)
        && (auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('products.create', $company));

    $showingInlineImport = $canImportMenu && $subTab === 'importar';
@endphp

{{-- pb-24: espaço de folga no fim da página.
     Sem data-menu="open" o menu lateral fica recolhido no desktop, para o foco ficar no guia. --}}
<div class="setup-wizard mx-auto w-full max-w-6xl space-y-6 pb-24"
    x-data="{ menu: localStorage.getItem('veddi.setup.menu') === '1' }"
    x-bind:data-menu="menu ? 'open' : 'closed'">
    <style>
        .setup-embedded [data-setup-hide] { display: none; }
        @media (min-width: 1024px) {
            body:has(.setup-wizard:not([data-menu='open'])) [data-flux-sidebar] { display: none; }
        }
    </style>

    <div class="space-y-2">
        <x-admin.page-header title="Primeiros passos">
            <x-slot:description>
                @if ($step === 'pronto')
                    O essencial está pronto: sua loja já pode vender.
                @elseif ($ready)
                    O essencial está pronto: sua loja já pode vender.
                @elseif ($storeReady && $branch)
                    Sua loja já pode vender. A filial {{ $branch->name }} ainda não: {{ $requiredDone }} de {{ $requiredTotal }} passos obrigatórios concluídos.
                @else
                    {{ $requiredDone }} de {{ $requiredTotal }} passos obrigatórios concluídos.
                @endif
            </x-slot:description>
            <x-slot:actions>
                <button type="button"
                    x-on:click="menu = ! menu; localStorage.setItem('veddi.setup.menu', menu ? '1' : '0')"
                    x-bind:aria-expanded="menu.toString()"
                    class="hidden items-center gap-2 rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm font-medium text-neutral-700 hover:bg-neutral-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-600 lg:inline-flex dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100 dark:hover:bg-zinc-600">
                    <flux:icon.bars-3 class="size-4" />
                    <span x-text="menu ? 'Recolher menu' : 'Mostrar menu'">Mostrar menu</span>
                </button>
            </x-slot:actions>
        </x-admin.page-header>
        <div class="h-1.5 w-full rounded-full bg-neutral-200 dark:bg-zinc-700" role="progressbar" aria-label="Passos obrigatórios concluídos" aria-valuemin="0" aria-valuemax="{{ $requiredTotal }}" aria-valuenow="{{ $requiredDone }}">
            <div class="h-1.5 rounded-full bg-[#7A00A3]" style="width: {{ $requiredTotal ? round($requiredDone / $requiredTotal * 100) : 0 }}%"></div>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-[15rem_minmax(0,1fr)] items-start">
        <nav aria-label="Passos" x-data="{ open: false }" class="rounded-xl border bg-white p-2 dark:bg-zinc-800 dark:border-zinc-700">
            {{-- No celular a lista inteira empurrava o formulário para fora da primeira tela. --}}
            <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="setup-steps-list"
                class="flex min-h-11 w-full items-center justify-between gap-2 rounded-lg px-2 py-2 text-sm font-medium text-neutral-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-600 lg:hidden dark:text-neutral-300">
                <span class="truncate">{{ in_array($step, ['pronto', 'nova-filial'], true) ? $current['title'] : "Passo {$position} de ".count($flow).": {$current['title']}" }}</span>
                <flux:icon.chevron-down class="size-4 shrink-0" x-bind:class="open && 'rotate-180'" />
            </button>
            <ol id="setup-steps-list" class="space-y-0.5 max-lg:hidden" x-bind:class="open && 'max-lg:!block'">
                @foreach ($flow as $item)
                    <li>
                        <a href="{{ $this->stepUrl($item['key']) }}" @if ($item['key'] === $navKey) aria-current="step" @endif
                            class="flex min-h-11 items-center gap-2 rounded-lg px-2 py-2 text-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-600 {{ $item['key'] === $navKey ? 'bg-purple-100 font-semibold text-purple-900 dark:bg-purple-900/40 dark:text-purple-100' : 'text-neutral-700 hover:bg-neutral-100 dark:text-neutral-300 dark:hover:bg-zinc-700' }}">
                            @if ($item['done'])
                                <flux:icon.check-circle variant="solid" class="size-5 shrink-0 text-green-600" />
                                <span class="sr-only">Concluído:</span>
                            @elseif ($item['skipped'])
                                <flux:icon.clock class="size-5 shrink-0 text-neutral-500 dark:text-neutral-400" />
                                <span class="sr-only">Adiado:</span>
                            @else
                                <span class="size-5 shrink-0 rounded-full border-2 border-neutral-400 dark:border-zinc-400" aria-hidden="true"></span>
                                <span class="sr-only">Pendente:</span>
                            @endif
                            <span class="min-w-0 flex-1">{{ $item['title'] }}</span>
                            @unless ($item['required'])
                                <span class="text-xs text-neutral-500 dark:text-neutral-400">opcional</span>
                            @endunless
                        </a>
                    </li>
                @endforeach
            </ol>
        </nav>

        <div class="min-w-0 space-y-4">
            <div class="space-y-1">
                @if ($step === 'nova-filial')
                    <p class="text-xs font-semibold uppercase tracking-wide text-[#7A00A3] dark:text-purple-300">Filiais · Cadastro guiado</p>
                @elseif ($step !== 'pronto')
                    <p class="text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Passo {{ $position }} de {{ count($flow) }}{{ $insideHub ? ' · Ajustes opcionais' : '' }}</p>
                @endif
                <h2 class="text-xl font-bold text-neutral-800 dark:text-neutral-100">{{ $current['title'] }}</h2>
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ $intros[$step] }}</p>
            </div>

            @if (($branchStep || in_array($step, ['pronto', 'nova-filial'], true)) && ($branches->count() > 1 || ($canAddBranchNow && $branches->isNotEmpty())))
                <div role="region" aria-label="Filiais da empresa" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-neutral-200 bg-white px-3.5 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                    <div class="flex flex-wrap items-center gap-2 min-w-0">
                        <span class="text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Filiais:</span>
                        @foreach ($branchSummaries as $summary)
                            @php
                                $isSelectedBranch = $step !== 'nova-filial' && $summary['id'] === $branchId;
                                $branchHref = route('admin.setup', array_filter([
                                    'passo' => $step === 'nova-filial' ? ($summary['firstPendingStep'] ?? 'filial') : $step,
                                    'filial' => $summary['id'],
                                    'sub' => $step === 'nova-filial' ? null : $subTab,
                                ]));
                            @endphp
                            <a href="{{ $branchHref }}" @if ($isSelectedBranch) aria-current="true" @endif
                                class="tap inline-flex min-h-11 sm:min-h-10 items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs sm:text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-600 {{ $isSelectedBranch ? 'border-[#7A00A3] bg-[#7A00A3] text-white' : 'border-neutral-300 text-neutral-700 hover:bg-neutral-50 dark:border-zinc-600 dark:text-neutral-200 dark:hover:bg-zinc-700' }}">
                                @if ($summary['ready'])
                                    <span class="size-2 rounded-full {{ $isSelectedBranch ? 'bg-green-300' : 'bg-green-500' }}" aria-hidden="true"></span>
                                    <span class="sr-only">Pronta:</span>
                                @else
                                    <span class="size-2 rounded-full {{ $isSelectedBranch ? 'bg-yellow-300' : 'bg-yellow-500' }}" aria-hidden="true"></span>
                                    <span class="sr-only">Pendente:</span>
                                @endif
                                <span>{{ $summary['name'] }}</span>
                                @if (! $summary['ready'] && count($branchSummaries) > 1)
                                    <span class="rounded-full px-1.5 py-0.5 text-[10px] font-semibold {{ $isSelectedBranch ? 'bg-white/20 text-white' : 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/40 dark:text-yellow-300' }}">
                                        {{ $summary['pendingCount'] }}<span class="sr-only"> {{ $summary['pendingCount'] === 1 ? 'passo pendente' : 'passos pendentes' }}</span>
                                    </span>
                                @endif
                            </a>
                        @endforeach
                    </div>

                    @if ($canAddBranchNow)
                        <a href="{{ route('admin.setup', array_filter(['passo' => 'nova-filial', 'filial' => $branchId])) }}"
                            @if ($step === 'nova-filial') aria-current="page" @endif
                            class="tap inline-flex min-h-11 sm:min-h-10 items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs sm:text-sm font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-600 {{ $step === 'nova-filial' ? 'border-[#7A00A3] bg-[#7A00A3] text-white' : 'border-dashed border-purple-400 text-[#7A00A3] hover:bg-purple-50 dark:border-purple-500 dark:text-purple-300 dark:hover:bg-purple-950/30' }}">
                            <flux:icon.plus class="size-4 shrink-0" aria-hidden="true" />
                            <span>Nova filial</span>
                        </a>
                    @endif
                </div>
            @endif

            @if ($ready && $otherIncompleteBranches !== [] && ! in_array($step, ['nova-filial', 'pronto'], true))
                @php $nextIncomplete = $otherIncompleteBranches[0]; @endphp
                <div role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-purple-200 bg-purple-50/70 px-4 py-3 text-sm text-neutral-800 dark:border-purple-800/60 dark:bg-purple-950/25 dark:text-neutral-200">
                    <span>
                        <strong>{{ $branch?->name }}</strong> está pronta para vender.
                        Falta configurar <strong>{{ $nextIncomplete['name'] }}</strong>
                        ({{ $nextIncomplete['pendingCount'] }} {{ $nextIncomplete['pendingCount'] === 1 ? 'passo' : 'passos' }}).
                    </span>
                    <flux:button size="sm" variant="primary" icon-trailing="arrow-right" class="max-sm:min-h-11"
                        :href="route('admin.setup', ['passo' => $nextIncomplete['firstPendingStep'] ?? 'filial', 'filial' => $nextIncomplete['id']])">
                        Configurar {{ $nextIncomplete['name'] }}
                    </flux:button>
                </div>
            @endif

            @if (in_array($step, ['modulos', 'opcionais', 'pronto', 'nova-filial'], true))
                {{-- Vitrine, lista de opcionais e cadastro guiado de nova filial: sem caixa de pendência. --}}
            @elseif ($current['done'])
                {{-- Salvar fica no meio da tela: o caminho adiante precisa estar visível sem rolar até o rodapé. --}}
                <div role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-700 dark:bg-green-900/30 dark:text-green-300">
                    <span class="font-semibold">Passo concluído.</span>
                    @if ($insideHub)
                        <flux:button size="sm" class="max-sm:min-h-11" icon="arrow-left" :href="$this->stepUrl('opcionais')">Voltar aos opcionais</flux:button>
                    @elseif ($forwardStep)
                        <flux:button size="sm" class="max-sm:min-h-11" variant="primary" icon-trailing="arrow-right" :href="$this->stepUrl($forwardStep)">Próximo: {{ $flow[$forwardStep]['title'] }}</flux:button>
                    @endif
                </div>
            @else
                {{-- yellow, não amber: o tema remapeia amber para o roxo da marca. --}}
                <div class="rounded-lg border border-yellow-300 bg-yellow-50 px-4 py-3 text-sm text-yellow-800 dark:border-yellow-700 dark:bg-yellow-900/30 dark:text-yellow-300">
                    <p class="font-semibold">Falta:</p>
                    <ul class="list-disc list-inside">
                        @foreach ($current['missing'] as $missing)
                            <li>{{ $missing }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- Abaixo do "Passo concluído": este some sozinho e não pode mover o botão "Próximo". --}}
            <x-admin.flash-status />

            @if ($step === 'filial' && $branch && $company->requiresCompleteBranch() && ! $branch->canReceiveChatOrders($company))
                <p class="text-sm font-medium text-neutral-700 dark:text-neutral-200">Esta filial só recebe pedidos pelo chat depois que o endereço e os horários forem salvos.</p>
            @endif

            {{-- Uma explicação só sobre a Vindi, com ação direta para quem não vai receber online. --}}
            @if ($step === 'empresa' && $company->lacksPayoutEmail())
                <div class="space-y-3 rounded-lg border border-neutral-200 bg-white px-4 py-3 text-sm text-neutral-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-neutral-300">
                    <p><strong>Vai receber Pix ou cartão pelo chat?</strong> Quem processa e repassa o dinheiro é a Vindi.
                        <a href="https://pagamentos.vindi.com.br/criar-conta-v2/" target="_blank" rel="noopener noreferrer" class="font-semibold text-purple-600 underline dark:text-purple-300">Crie sua conta na Vindi</a>
                        e informe em "E-mail da empresa" exatamente o mesmo e-mail: e-mail errado retém o repasse.</p>
                    @if (auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('branches.update', $company))
                        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-neutral-100 pt-2 dark:border-zinc-700">
                            <p><strong>Só vai receber na entrega ou na retirada?</strong> Desative os pagamentos online sem sair daqui:</p>
                            <flux:button size="sm" variant="outline" wire:click="disableOnlinePayments" wire:loading.attr="disabled">
                                Desativar Pix e cartão online
                            </flux:button>
                        </div>
                    @endif
                </div>
            @elseif ($step === 'pagamentos' && $company->lacksPayoutEmail())
                <p class="text-sm text-neutral-600 dark:text-neutral-400">
                    "Pix online" e "Cartão de crédito online" exigem uma conta Vindi, informada em
                    <a href="{{ $this->stepUrl('empresa') }}" class="font-semibold text-purple-600 underline dark:text-purple-300">Dados da empresa</a>. Sem conta, desmarque as duas.
                </p>
            @endif

            @if ($step === 'empresa')
                <p class="text-sm text-neutral-500 dark:text-neutral-400">
                    Prazo de aceite e agendamento ficam em
                    <a href="{{ $this->stepUrl('operacao') }}" class="font-semibold underline">Ajustes opcionais › Operação</a>.
                    Cores e pixels ficam em
                    <a href="{{ route('admin.settings', $back) }}" class="font-semibold underline">Configurações › Empresa</a>, quando quiser.
                </p>
            @endif

            @if ($canImportMenu)
                <section class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-purple-200 bg-purple-50 p-4 dark:border-purple-800 dark:bg-purple-950/30">
                    <div class="min-w-0 flex-1 basis-64 space-y-1">
                        <h3 class="font-semibold text-neutral-900 dark:text-white">Já tem um cardápio?</h3>
                        <p class="text-sm text-neutral-700 dark:text-neutral-300">
                            Envie um link, foto, PDF ou TXT para cadastrar categorias e produtos de uma vez na filial <strong>{{ $branch->name }}</strong>.
                            Revise opções, promoções e canais antes de salvar. Você também pode editar em massa — tudo por aqui.
                        </p>
                    </div>
                    @if ($showingInlineImport)
                        <flux:button variant="outline" icon="arrow-left" class="max-sm:w-full max-sm:min-h-11"
                            :href="$this->stepUrl($step)">Voltar ao cadastro manual</flux:button>
                    @else
                        <flux:button variant="primary" icon="sparkles" class="max-sm:w-full max-sm:min-h-11"
                            :href="$this->stepUrl($step, 'importar')">Importar cardápio</flux:button>
                    @endif
                </section>
            @endif

            @if ($step === 'produtos' && ! $showingInlineImport && $branch && $branchProducts->isNotEmpty())
                <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                    <p class="font-medium text-neutral-800 dark:text-neutral-100">
                        Produtos já cadastrados em {{ $branch->name }}:
                    </p>
                    <ul class="mt-2 flex flex-wrap gap-2">
                        @foreach ($branchProducts as $item)
                            <li class="inline-flex items-center gap-1.5 rounded-full border border-neutral-200 bg-neutral-50 px-3 py-1 text-xs text-neutral-700 dark:border-zinc-600 dark:bg-zinc-700/60 dark:text-neutral-200">
                                <span class="font-medium">{{ $item->name }}</span>
                                <span class="text-neutral-500 dark:text-neutral-400">R$ {{ number_format((float) $item->price, 2, ',', '.') }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (count($subTabs) > 1)
                <nav aria-label="Abas do passo" class="flex flex-wrap gap-2 border-b border-neutral-200 pb-3 dark:border-zinc-700">
                    @foreach ($subTabs as $subKey => $subLabel)
                        <a href="{{ $this->stepUrl($step, $subKey) }}"
                            @if ($subKey === $activeSub) aria-current="page" @endif
                            class="tap inline-flex min-h-11 items-center rounded-lg px-3.5 py-2 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-600 {{ $subKey === $activeSub ? 'bg-purple-600 text-white' : 'border border-neutral-300 bg-white text-neutral-700 hover:bg-neutral-50 dark:border-zinc-600 dark:bg-zinc-800 dark:text-neutral-200 dark:hover:bg-zinc-700' }}">
                            {{ $subLabel }}
                        </a>
                    @endforeach
                </nav>
            @endif

            @include('livewire.admin.setup._lesson')

            <div class="setup-embedded space-y-4">
                @if ($step === 'empresa')
                    @livewire(\App\Livewire\Admin\Settings\CompanySettings::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupSection' => 'identity'], key('setup-empresa'))
                @elseif ($step === 'opcionais')
                    @include('livewire.admin.setup._optional')
                @elseif ($step === 'modulos')
                    @include('livewire.admin.setup._modules')
                @elseif ($step === 'nova-filial')
                    @if ($canAddBranchNow)
                        {{-- Roteiro rápido visual para deixar claro que são poucos cliques por filial --}}
                        <ol aria-label="Etapas para ativar uma nova filial" class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                            <li class="flex items-center gap-2.5 rounded-xl border border-purple-200 bg-purple-50/50 px-3.5 py-2.5 text-xs dark:border-purple-800/60 dark:bg-purple-950/20">
                                <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-[#7A00A3] font-bold text-white">1</span>
                                <span class="font-medium text-neutral-800 dark:text-neutral-100">Dados, CEP e cópia do cardápio</span>
                            </li>
                            <li class="flex items-center gap-2.5 rounded-xl border border-neutral-200 bg-white px-3.5 py-2.5 text-xs dark:border-zinc-700 dark:bg-zinc-800">
                                <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-neutral-200 font-bold text-neutral-700 dark:bg-zinc-700 dark:text-neutral-200">2</span>
                                <span class="text-neutral-600 dark:text-neutral-300">Frete e área de entrega</span>
                            </li>
                            <li class="flex items-center gap-2.5 rounded-xl border border-neutral-200 bg-white px-3.5 py-2.5 text-xs dark:border-zinc-700 dark:bg-zinc-800">
                                <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-neutral-200 font-bold text-neutral-700 dark:bg-zinc-700 dark:text-neutral-200">3</span>
                                <span class="text-neutral-600 dark:text-neutral-300">Filial pronta para vender</span>
                            </li>
                        </ol>

                        @if ($company->isOnTrial() && $extraBranchPrice > 0)
                            <p class="text-sm text-neutral-700 dark:text-neutral-300">
                                Após o teste grátis, cada filial extra custa <strong>R$ {{ number_format($extraBranchPrice, 2, ',', '.') }}/mês</strong>.
                            </p>
                        @elseif ($billsExtraBranch && $extraBranchPrice !== null)
                            <div class="rounded-xl border border-purple-200 bg-purple-50/50 px-4 py-3 text-sm text-neutral-700 dark:border-purple-800/60 dark:bg-purple-950/25 dark:text-neutral-200">
                                Cada filial extra soma <strong>+ R$ {{ number_format($extraBranchPrice, 2, ',', '.') }}/mês</strong> na assinatura.
                                Ao clicar em <strong>Criar filial</strong>, você vê o valor proporcional exato até o próximo vencimento e confirma antes de qualquer cobrança.
                            </div>
                        @endif

                        @livewire(\App\Livewire\Admin\Branches\Form::class, ['setupStep' => 'nova-filial', 'setupBranchId' => $branchId], key('setup-nova-filial-'.($branchId ?? 0)))
                    @else
                        <p>Não é mais possível adicionar uma filial neste momento.</p>
                        <flux:button :href="$this->stepUrl($storeReady ? 'pronto' : 'filial')">Voltar ao guia</flux:button>
                    @endif
                @elseif ($step === 'pronto')
                    @php $storeUrl = route('chat.company', $company->slug); @endphp
                    <x-admin.form-card title="Link da sua loja">
                        <x-admin.copy-field :value="$storeUrl" label="Endereço" />
                        <canvas width="200" height="200" class="size-[200px]" x-data x-init="window.QRCode && QRCode.toCanvas($el, @js($storeUrl), { width: 200, margin: 1 })" role="img" aria-label="QR code do link da loja"></canvas>
                        <flux:button :href="$storeUrl" target="_blank" icon-trailing="arrow-top-right-on-square">Abrir a loja</flux:button>
                    </x-admin.form-card>

                    @if ($branchSummaries !== [])
                        <x-admin.form-card title="Suas filiais">
                            <p class="text-sm text-neutral-600 dark:text-neutral-400">
                                Confira o que falta para começar a vender em cada filial.
                            </p>
                            <ul class="divide-y divide-neutral-200 dark:divide-zinc-700">
                                @foreach ($branchSummaries as $summary)
                                    <li class="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
                                        <div class="min-w-0 flex items-center gap-2.5">
                                            @if ($summary['ready'])
                                                <flux:icon.check-circle variant="solid" class="size-5 shrink-0 text-green-600" aria-hidden="true" />
                                            @else
                                                <span class="size-5 shrink-0 rounded-full border-2 border-yellow-500" aria-hidden="true"></span>
                                            @endif
                                            <div class="min-w-0">
                                                <p class="font-semibold text-sm text-neutral-800 dark:text-neutral-100">{{ $summary['name'] }}</p>
                                                <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                                    @if ($summary['ready'])
                                                        Pronta para vender
                                                    @else
                                                        Faltam {{ $summary['pendingCount'] }} {{ $summary['pendingCount'] === 1 ? 'passo obrigatório' : 'passos obrigatórios' }}
                                                    @endif
                                                </p>
                                            </div>
                                        </div>
                                        @if (! $summary['ready'])
                                            <flux:button size="sm" variant="primary" icon-trailing="arrow-right"
                                                :href="route('admin.setup', ['passo' => $summary['firstPendingStep'] ?? 'filial', 'filial' => $summary['id']])">
                                                Configurar filial
                                            </flux:button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            @if ($canAddBranchNow)
                                <div class="pt-1">
                                    <flux:button variant="outline" icon="plus" class="max-sm:w-full max-sm:min-h-11"
                                        :href="route('admin.setup', array_filter(['passo' => 'nova-filial', 'filial' => $branchId]))">
                                        Cadastrar outra filial
                                    </flux:button>
                                </div>
                            @endif
                        </x-admin.form-card>
                    @endif

                    @include('livewire.admin.setup._modules')
                @elseif ($showingInlineImport)
                    @livewire(\App\Livewire\Admin\Products\Import::class, ['branchId' => $branch->id, 'setupStep' => $step, 'setupBranchId' => $branch->id, 'setupTab' => 'importar'], key("setup-import-{$step}-{$branch->id}"))
                @elseif ($step === 'categorias')
                    @livewire(\App\Livewire\Admin\Categories\Index::class, ['setupStep' => $step, 'setupBranchId' => $branchId], key('setup-categorias'))
                @elseif ($step === 'produtos')
                    @livewire(\App\Livewire\Admin\Products\Form::class, ['setupStep' => $step, 'setupBranchId' => $branchId], key('setup-produtos-'.($branchId ?? 0)))
                @elseif (in_array($step, ['filial', 'entrega', 'pagamentos', 'impressora', 'maquininha'], true))
                    @if (! $branch)
                        @livewire(\App\Livewire\Admin\Branches\Form::class, ['setupStep' => $step], key("setup-filial-create-{$step}"))
                    @elseif ($step === 'filial')
                        @livewire(\App\Livewire\Admin\Branches\Form::class, ['branch' => $branch, 'setupStep' => $step, 'setupBranchId' => $branch->id], key("setup-filial-{$branch->id}"))
                    @elseif ($step === 'entrega')
                        @livewire(\App\Livewire\Admin\Branches\DeliverySettings::class, ['branch' => $branch, 'setupStep' => $step, 'setupBranchId' => $branch->id], key("setup-entrega-{$branch->id}"))
                    @elseif ($step === 'pagamentos')
                        @livewire(\App\Livewire\Admin\Branches\PaymentSettings::class, ['branch' => $branch, 'setupStep' => $step, 'setupBranchId' => $branch->id], key("setup-pagamentos-{$branch->id}"))
                    @elseif ($step === 'impressora')
                        @livewire(\App\Livewire\Admin\Branches\PrinterSettings::class, ['branch' => $branch, 'setupStep' => $step, 'setupBranchId' => $branch->id], key("setup-impressora-{$branch->id}"))
                    @else
                        @livewire(\App\Livewire\Admin\Settings\CardTerminalSettings::class, ['branch' => $branch, 'setupStep' => $step, 'setupBranchId' => $branch->id], key("setup-maquininha-{$branch->id}"))
                    @endif
                @elseif ($step === 'operacao')
                    @if ($activeSub === 'mesas' && $branch && $company->pdv_module_enabled && $branch->hasModule('pdv'))
                        @livewire(\App\Livewire\Admin\Branches\RestaurantTables::class, ['branch' => $branch, 'setupStep' => $step, 'setupBranchId' => $branch->id, 'setupTab' => 'mesas'], key("setup-operacao-mesas-{$branch->id}"))
                    @elseif ($activeSub === 'taxas' && $branch && $company->pdv_module_enabled && $branch->hasModule('pdv'))
                        @livewire(\App\Livewire\Admin\Branches\ServiceCharges::class, ['branch' => $branch, 'setupStep' => $step, 'setupBranchId' => $branch->id, 'setupTab' => 'taxas'], key("setup-operacao-taxas-{$branch->id}"))
                    @else
                        @livewire(\App\Livewire\Admin\Settings\CompanySettings::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'prazo', 'setupSection' => 'operation'], key('setup-operacao-prazo'))
                    @endif
                @elseif ($step === 'equipe')
                    @if ($activeSub === 'tipos' && (auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('roles.manage', $company)))
                        @livewire(\App\Livewire\Admin\Roles\Index::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'tipos'], key('setup-equipe-tipos'))
                    @else
                        @livewire(\App\Livewire\Admin\Users\Index::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'usuarios'], key('setup-equipe-usuarios'))
                    @endif
                @elseif ($step === 'garcom')
                    @livewire(\App\Livewire\Admin\Users\Index::class, ['defaultRole' => 'garcom', 'defaultBranchId' => $branchId, 'setupStep' => $step, 'setupBranchId' => $branchId], key('setup-garcom-'.($branchId ?? 0)))
                @elseif ($step === 'fiscal')
                    @if ($activeSub === 'lote' && \App\Support\Fiscal\FiscalCorrectionLinks::canEditProducts(auth()->user(), $company))
                        @livewire(\App\Livewire\Admin\Fiscal\Templates::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'lote'], key('setup-fiscal-lote'))
                    @elseif ($branch && ! $branch->hasModule('fiscal'))
                        <x-admin.alert variant="info">
                            A filial <strong>{{ $branch->name }}</strong> não tem o módulo Nota fiscal ativo. Selecione outra filial acima ou ative o módulo em Assinatura.
                        </x-admin.alert>
                    @else
                        @livewire(\App\Livewire\Admin\Fiscal\Config::class, ['initialBranchId' => $branchId, 'setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'dados'], key('setup-fiscal-dados-'.($branchId ?? 0)))
                    @endif
                @elseif ($step === 'totem')
                    @if ($activeSub === 'produtos' && (auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('products.update', $company)))
                        @livewire(\App\Livewire\Admin\Products\BulkEdit::class, ['focusChannel' => 'available_in_totem', 'setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'produtos'], key('setup-totem-produtos'))
                    @else
                        @livewire(\App\Livewire\Admin\Kiosks\Index::class, ['initialBranchId' => $branchId, 'setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'totens'], key('setup-totem-kiosks'))
                    @endif
                @elseif ($step === 'pdv')
                    <x-admin.form-card title="1. Abrir o terminal do PDV">
                        <p class="text-sm text-neutral-600 dark:text-neutral-400">
                            Abra o caixa em tela cheia, faça uma venda de teste e feche o caixa. Você pode voltar para este guia pelo botão no topo.
                        </p>
                        <flux:button variant="primary" icon-trailing="arrow-top-right-on-square" :href="route('admin.pdv', $back)">Abrir o PDV</flux:button>
                    </x-admin.form-card>
                    @if (auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('products.update', $company))
                        <div class="space-y-2">
                            <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-700 dark:text-neutral-300">2. Produtos disponíveis no PDV</h3>
                            @livewire(\App\Livewire\Admin\Products\BulkEdit::class, ['focusChannel' => 'available_in_pdv', 'setupStep' => $step, 'setupBranchId' => $branchId], key('setup-pdv-produtos'))
                        </div>
                    @endif
                @elseif ($step === 'estoque')
                    @if ($activeSub === 'entradas')
                        @livewire(\App\Livewire\Admin\Stock\Entries::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'entradas'], key('setup-estoque-entradas'))
                    @elseif ($activeSub === 'contagem')
                        @livewire(\App\Livewire\Admin\Stock\Count::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'contagem'], key('setup-estoque-contagem'))
                    @elseif ($activeSub === 'fichas')
                        @livewire(\App\Livewire\Admin\Stock\Coverage::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'fichas'], key('setup-estoque-fichas'))
                    @else
                        @livewire(\App\Livewire\Admin\Stock\Items::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'itens'], key('setup-estoque-itens'))
                    @endif
                @elseif ($step === 'entregas')
                    @if ($branch && ! $branch->hasModule('delivery'))
                        <x-admin.alert variant="info">
                            A filial <strong>{{ $branch->name }}</strong> não tem o módulo Entregas próprias ativo. Selecione outra filial acima ou ative o módulo em Assinatura.
                        </x-admin.alert>
                    @else
                        @livewire(\App\Livewire\Admin\Delivery\Dispatch::class, ['initialBranchId' => $branchId, 'setupStep' => $step, 'setupBranchId' => $branchId], key('setup-entregas-'.($branchId ?? 0)))
                    @endif
                @elseif ($step === 'financeiro')
                    @if ($activeSub === 'taxas' && (auth()->user()->isSuperAdmin() || (auth()->user()->hasPermission('finance.manage', $company) && ! auth()->user()->lockedBranchId($company))))
                        @livewire(\App\Livewire\Admin\Finance\Settings::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'taxas'], key('setup-financeiro-taxas'))
                    @else
                        @livewire(\App\Livewire\Admin\Finance\Accounts::class, ['setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'contas'], key('setup-financeiro-contas'))
                    @endif
                @elseif ($step === 'integracoes')
                    @if ($activeSub === 'food99' && config('food99.enabled') && $company->canUseFood99Integration())
                        @livewire(\App\Livewire\Admin\Settings\Food99IntegrationSettings::class, ['initialBranchId' => $branchId, 'setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'food99'], key('setup-integracoes-food99-'.($branchId ?? 0)))
                    @elseif ($activeSub === 'keeta' && config('keeta.enabled') && $company->canUseKeetaIntegration())
                        @livewire(\App\Livewire\Admin\Settings\KeetaIntegrationSettings::class, ['initialBranchId' => $branchId, 'setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'keeta'], key('setup-integracoes-keeta-'.($branchId ?? 0)))
                    @elseif ($activeSub === 'api' && $company->canUseExternalApi())
                        @livewire(\App\Livewire\Admin\Settings\ApiIntegrationSettings::class, ['initialBranchId' => $branchId, 'setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'api'], key('setup-integracoes-api-'.($branchId ?? 0)))
                    @elseif ($company->canUseIfoodIntegration())
                        @livewire(\App\Livewire\Admin\Settings\IfoodIntegrationSettings::class, ['initialBranchId' => $branchId, 'setupStep' => $step, 'setupBranchId' => $branchId, 'setupTab' => 'ifood'], key('setup-integracoes-ifood-'.($branchId ?? 0)))
                    @endif
                @elseif ($step === 'teste')
                    @php $storeUrl = route('chat.company', $company->slug); @endphp
                    <x-admin.form-card title="Link da sua loja">
                        <x-admin.copy-field :value="$storeUrl" label="Endereço" />
                        <canvas width="200" height="200" class="size-[200px]" x-data x-init="window.QRCode && QRCode.toCanvas($el, @js($storeUrl), { width: 200, margin: 1 })" role="img" aria-label="QR code do link da loja"></canvas>
                        <flux:button :href="$storeUrl" target="_blank" icon-trailing="arrow-top-right-on-square">Abrir a loja</flux:button>
                    </x-admin.form-card>
                    <x-admin.form-card title="Roteiro do teste">
                        <ol class="list-decimal list-inside space-y-1 text-sm text-neutral-700 dark:text-neutral-300">
                            @if ($branch?->canDeliver())
                                <li>Faça um pedido de entrega e um de retirada, escolhendo pagar ao receber (não gera cobrança)</li>
                                <li>Confira frete, formas de pagamento e total</li>
                            @else
                                <li>Faça um pedido de retirada, escolhendo pagar ao receber (não gera cobrança)</li>
                                <li>Confira formas de pagamento e total</li>
                            @endif
                            <li>Volte para esta aba e aceite o pedido de teste abaixo (sem precisar sair do guia)</li>
                        </ol>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">O pedido de teste aparece nos relatórios. Cancele depois de conferir.</p>
                    </x-admin.form-card>
                    <div wire:poll.5s>
                        <x-admin.form-card title="Pedidos de teste aguardando aceite">
                            @if ($pendingTestOrders->isEmpty())
                                <p class="text-sm text-neutral-500 dark:text-neutral-400">
                                    Nenhum pedido do chat aguardando aceite agora. Assim que você enviar um pedido pelo link da loja, ele aparece aqui automaticamente.
                                </p>
                            @else
                                <ul class="divide-y divide-neutral-200 dark:divide-zinc-700">
                                    @foreach ($pendingTestOrders as $testOrder)
                                        <li class="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0" wire:key="setup-test-order-{{ $testOrder->id }}">
                                            <div class="min-w-0">
                                                <p class="font-semibold text-neutral-800 dark:text-neutral-100">
                                                    Pedido #{{ $testOrder->order_number }} · R$ {{ number_format((float) $testOrder->total, 2, ',', '.') }}
                                                </p>
                                                <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                                    {{ $testOrder->order_type === 'delivery' ? 'Entrega' : 'Retirada' }}
                                                    @if ($testOrder->customer?->name) · {{ $testOrder->customer->name }} @endif
                                                </p>
                                            </div>
                                            <flux:button size="sm" variant="primary" icon="check" wire:click="acceptTestOrder({{ $testOrder->id }})" wire:loading.attr="disabled">
                                                Aceitar pedido de teste
                                            </flux:button>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            <div class="pt-2">
                                <flux:button size="sm" variant="outline" icon-trailing="arrow-right" :href="route('admin.orders.index', $back)">Ver todos os pedidos</flux:button>
                            </div>
                        </x-admin.form-card>
                    </div>
                @endif
            </div>

            <nav aria-label="Navegação entre passos" class="flex flex-wrap items-center gap-3 rounded-xl border bg-white p-4 dark:bg-zinc-800 dark:border-zinc-700">
                @if ($step === 'pronto')
                    <flux:button icon="arrow-left" :href="$this->stepUrl('teste')">Voltar</flux:button>
                @elseif ($step === 'nova-filial')
                    <flux:button icon="arrow-left" :href="$this->stepUrl($storeReady ? 'pronto' : 'filial')">Voltar ao guia</flux:button>
                @elseif ($insideHub)
                    <flux:button icon="arrow-left" :href="$this->stepUrl('opcionais')">Voltar aos opcionais</flux:button>
                @elseif ($previousStep)
                    <flux:button icon="arrow-left" :href="$this->stepUrl($previousStep)">Voltar</flux:button>
                @endif
                <div class="ml-auto flex flex-wrap items-center gap-3">
                    @if ($moduleStep && $storeReady)
                        <flux:button variant="ghost" icon-trailing="arrow-right" :href="$this->stepUrl('pronto')">Concluir guia</flux:button>
                    @endif
                    @if ($step === 'nova-filial')
                        {{-- Cadastro guiado de filial: o botão de salvar fica no formulário acima. --}}
                    @elseif ($step === 'opcionais')
                        <flux:button variant="primary" icon-trailing="arrow-right" :href="$this->stepUrl('teste')">Continuar</flux:button>
                    @elseif (! $current['required'] && ! $current['done'])
                        <flux:button icon-trailing="forward" wire:click="skip">{{ $step === 'modulos' ? 'Seguir sem módulos' : 'Fazer depois' }}</flux:button>
                    @endif
                    @if ($step === 'pronto')
                        <flux:button variant="primary" :href="route('admin.dashboard')">Ir para o painel</flux:button>
                    @elseif ($step === 'teste' && $current['done'] && $storeReady)
                        <flux:button variant="primary" icon-trailing="arrow-right" :href="$this->stepUrl('pronto')">Concluir</flux:button>
                    @elseif ($step !== 'opcionais' && $step !== 'nova-filial' && ! $insideHub && $current['done'] && $forwardStep)
                        <flux:button variant="primary" icon-trailing="arrow-right" :href="$this->stepUrl($forwardStep)">Continuar</flux:button>
                    @elseif ($step !== 'opcionais' && $step !== 'teste' && $step !== 'nova-filial' && ! $insideHub && $ready)
                        <flux:button :href="route('admin.dashboard')">Ir para o painel</flux:button>
                    @elseif (! $insideHub && $step !== 'nova-filial' && $current['required'] && ! $current['done'] && $nextStep)
                        {{-- Quem espera um dado (conta Vindi, CEP) segue sem travar; o passo continua pendente. --}}
                        <flux:button variant="ghost" icon-trailing="arrow-right" :href="$this->stepUrl($nextStep)">Preencher depois</flux:button>
                    @endif
                </div>
            </nav>
        </div>
    </div>
</div>

@php
    $intros = [
        'empresa' => 'Confira o nome e o prefixo dos pedidos. Logo e frases são opcionais.',
        'filial' => 'Endereço completo e horários. Mesmo que os horários já pareçam certos, salve para confirmar.',
        'entrega' => 'Diga se a filial entrega e quanto cobra (valor 0 = entrega grátis). Se não entrega, desligue a opção e salve.',
        'pagamentos' => 'Escolha o que você aceita em cada modalidade e salve. Sem salvar, tudo fica ligado.',
        'categorias' => 'Crie os grupos do cardápio, por exemplo Lanches e Bebidas.',
        'produtos' => 'Cadastre ao menos um produto com preço, categoria e esta filial marcada.',
        'operacao' => 'Ajustes de funcionamento. Faça os que fizerem sentido para a loja.',
        'impressora' => 'Para imprimir pedidos e recibos. Precisa do QZ Tray no computador.',
        'equipe' => 'Cada pessoa com o próprio login.',
        'modulos' => 'Veja o que dá para adicionar à sua loja. Pode decidir depois em Assinatura.',
        'fiscal' => 'Dados para emitir NFC-e. Confirme os códigos com o contador e o credenciamento na SEFAZ.',
        'pdv' => 'Abra o caixa, faça uma venda de teste e feche. Produtos cadastrados antes de ativar o PDV precisam ter "Disponível no PDV" marcado.',
        'maquininha' => 'Opcional: o PDV envia a cobrança direto para a maquininha.',
        'totem' => 'Cadastre o totem, libere produtos para ele e pareie o aparelho.',
        'estoque' => 'Cadastre os insumos (ou use a Lista pronta), faça a contagem/entrada inicial e vincule as fichas técnicas dos produtos.',
        'integracoes' => 'Receba os pedidos dos marketplaces no mesmo painel.',
        'teste' => 'Antes de divulgar, faça um pedido como cliente.',
        'garcom' => 'Crie o login de quem atende as mesas. Ele só vê comandas, sem o caixa.',
        'opcionais' => 'Nada aqui impede de vender. Abra o que fizer sentido agora ou continue e volte depois.',
        'pronto' => 'Seus clientes já podem pedir. Abaixo, o que dá para acrescentar quando quiser.',
    ];

    // As telas abertas a partir daqui mostram o botão de voltar ao mesmo passo.
    $back = ['origem' => 'guia', 'passo' => $step];

    $links = match ($step) {
        'operacao' => array_filter([
            ['Prazo de aceite e agendamento', route('admin.settings', $back)],
            // Mesas e taxa de serviço só existem com o módulo PDV: sem ele as telas devolvem 403.
            $branch && $company->pdv_module_enabled ? ['Mesas e comandas', route('admin.branches.tables', [$branch, ...$back])] : null,
            $branch && $company->pdv_module_enabled ? ['Taxa de serviço e couvert', route('admin.branches.service-charges', [$branch, ...$back])] : null,
        ]),
        'equipe' => [['Usuários', route('admin.users.index', $back)], ['Tipos de usuário', route('admin.roles.index', $back)]],
        'fiscal' => [['Dados fiscais', route('admin.fiscal.config', $back)], ['Tributação em lote (NCM e CFOP)', route('admin.fiscal.templates', $back)]],
        'pdv' => [['Produtos', route('admin.products.index', $back)], ['Abrir o PDV', route('admin.pdv', $back)]],
        'maquininha' => $branch ? [['Maquininhas desta filial', route('admin.branches.card-terminals', [$branch, ...$back])]] : [],
        'garcom' => [['Usuários', route('admin.users.index', $back)]],
        'totem' => [['Totens', route('admin.kiosks.index', $back)], ['Produtos', route('admin.products.index', $back)]],
        'estoque' => [
            ['Itens de estoque (Lista pronta)', route('admin.stock.index', $back)],
            ['Entradas de compra', route('admin.stock.entries', $back)],
            ['Contagem inicial', route('admin.stock.counts', $back)],
            ['Fichas pendentes', route('admin.stock.coverage', $back)],
        ],
        'integracoes' => [['Integrações', route('admin.integrations.index', $back)]],
        default => [],
    };
@endphp

{{-- pb-24: o botão flutuante de Suporte cobria o "Continuar" no fim da página.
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
                    x-bind:aria-pressed="menu"
                    class="hidden items-center gap-2 rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm font-medium text-neutral-700 hover:bg-neutral-100 lg:inline-flex dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100 dark:hover:bg-zinc-600">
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
            <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()"
                class="flex w-full items-center justify-between gap-2 rounded-lg px-2 py-2 text-sm font-medium text-neutral-700 lg:hidden dark:text-neutral-300">
                <span>Todos os passos</span>
                <flux:icon.chevron-down class="size-4" x-bind:class="open && 'rotate-180'" />
            </button>
            <ol class="space-y-0.5 max-lg:hidden" x-bind:class="open && 'max-lg:!block'">
                @foreach ($flow as $item)
                    <li>
                        <a href="{{ $this->stepUrl($item['key']) }}" @if ($item['key'] === $navKey) aria-current="step" @endif
                            class="flex items-center gap-2 rounded-lg px-2 py-2 text-sm {{ $item['key'] === $navKey ? 'bg-purple-100 font-semibold text-purple-900 dark:bg-purple-900/40 dark:text-purple-100' : 'text-neutral-700 hover:bg-neutral-100 dark:text-neutral-300 dark:hover:bg-zinc-700' }}">
                            @if ($item['done'])
                                <flux:icon.check-circle variant="solid" class="size-5 shrink-0 text-green-600" />
                                <span class="sr-only">Concluído:</span>
                            @elseif ($item['skipped'])
                                <flux:icon.clock class="size-5 shrink-0 text-neutral-400" />
                                <span class="sr-only">Adiado:</span>
                            @else
                                <span class="size-5 shrink-0 rounded-full border-2 border-neutral-300 dark:border-zinc-500" aria-hidden="true"></span>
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
                @if ($step !== 'pronto')
                    <p class="text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Passo {{ $position }} de {{ count($flow) }}{{ $insideHub ? ' · Ajustes opcionais' : '' }}</p>
                @endif
                <h2 class="text-xl font-bold text-neutral-800 dark:text-neutral-100">{{ $current['title'] }}</h2>
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ $intros[$step] }}</p>
            </div>

            @if ($branchStep && $branches->count() > 1)
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-neutral-500">Filial:</span>
                    @foreach ($branches as $option)
                        <a href="{{ route('admin.setup', ['passo' => $step, 'filial' => $option->id]) }}" @if ($option->id === $branchId) aria-current="true" @endif
                            class="tap rounded-full border px-3 py-1 {{ $option->id === $branchId ? 'border-purple-600 bg-purple-600 text-white' : 'border-neutral-300 text-neutral-700 dark:border-zinc-600 dark:text-neutral-300' }}">{{ $option->name }}</a>
                    @endforeach
                </div>
            @endif

            @if (in_array($step, ['modulos', 'opcionais', 'pronto'], true))
                {{-- Vitrine e lista de opcionais: nada "falta" aqui, então sem caixa de pendência. --}}
            @elseif ($current['done'])
                {{-- Salvar fica no meio da tela: o caminho adiante precisa estar visível sem rolar até o rodapé. --}}
                <div role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-700 dark:bg-green-900/30 dark:text-green-300">
                    <span class="font-semibold">Passo concluído.</span>
                    @if ($insideHub)
                        <flux:button size="sm" icon="arrow-left" :href="$this->stepUrl('opcionais')">Voltar aos opcionais</flux:button>
                    @elseif ($forwardStep)
                        <flux:button size="sm" variant="primary" icon-trailing="arrow-right" :href="$this->stepUrl($forwardStep)">Próximo: {{ $flow[$forwardStep]['title'] }}</flux:button>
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

            {{-- Uma explicação só sobre a Vindi, com a saída para quem não vai receber online. --}}
            @if ($step === 'empresa' && blank($company->email))
                <div class="space-y-2 rounded-lg border border-neutral-200 bg-white px-4 py-3 text-sm text-neutral-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-neutral-300">
                    <p><strong>Vai receber Pix ou cartão pelo chat?</strong> Quem processa e repassa o dinheiro é a Vindi.
                        <a href="https://pagamentos.vindi.com.br/criar-conta-v2/" target="_blank" rel="noopener noreferrer" class="font-semibold text-purple-600 underline dark:text-purple-300">Crie sua conta na Vindi</a>
                        e informe em "E-mail da empresa" exatamente o mesmo e-mail: e-mail errado retém o repasse.</p>
                    <p><strong>Só vai receber na entrega ou na retirada?</strong> Deixe o e-mail em branco e
                        <a href="{{ $this->stepUrl('pagamentos') }}" class="font-semibold text-purple-600 underline dark:text-purple-300">desligue o Pix online e o cartão online em Formas de pagamento</a>.</p>
                </div>
            @elseif ($step === 'pagamentos' && $company->lacksPayoutEmail())
                <p class="text-sm text-neutral-600 dark:text-neutral-400">
                    "Pix online" e "Cartão de crédito online" exigem uma conta Vindi, informada em
                    <a href="{{ $this->stepUrl('empresa') }}" class="font-semibold text-purple-600 underline dark:text-purple-300">Dados da empresa</a>. Sem conta, desmarque as duas.
                </p>
            @endif

            @if ($step === 'empresa')
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Cores, pixels, prazo de aceite e agendamento (já vem ligado) ficam em
                    <a href="{{ route('admin.settings') }}" class="font-semibold underline">Configurações › Empresa</a>, quando quiser.</p>
            @endif

            <div class="setup-embedded space-y-4">
                @if ($step === 'empresa')
                    @livewire(\App\Livewire\Admin\Settings\CompanySettings::class, ['setupStep' => $step], key('setup-empresa'))
                @elseif ($step === 'opcionais')
                    @include('livewire.admin.setup._optional')
                @elseif ($step === 'modulos')
                    @include('livewire.admin.setup._modules')
                @elseif ($step === 'pronto')
                    <x-admin.form-card title="Link da sua loja">
                        <x-admin.copy-field :value="route('chat.company', $company->slug)" label="Endereço" />
                        <flux:button :href="route('chat.company', $company->slug)" target="_blank" icon-trailing="arrow-top-right-on-square">Abrir a loja</flux:button>
                    </x-admin.form-card>
                    @include('livewire.admin.setup._modules')
                @elseif ($step === 'categorias')
                    @livewire(\App\Livewire\Admin\Categories\Index::class, ['setupStep' => $step], key('setup-categorias'))
                @elseif ($step === 'produtos')
                    @livewire(\App\Livewire\Admin\Products\Form::class, ['setupStep' => $step], key('setup-produtos'))
                @elseif (in_array($step, ['filial', 'entrega', 'pagamentos', 'impressora'], true))
                    @if (! $branch)
                        <flux:button variant="primary" :href="route('admin.branches.create')">Cadastrar filial</flux:button>
                    @elseif ($step === 'filial')
                        @livewire(\App\Livewire\Admin\Branches\Form::class, ['branch' => $branch, 'setupStep' => $step], key("setup-filial-{$branch->id}"))
                    @elseif ($step === 'entrega')
                        @livewire(\App\Livewire\Admin\Branches\DeliverySettings::class, ['branch' => $branch, 'setupStep' => $step], key("setup-entrega-{$branch->id}"))
                    @elseif ($step === 'pagamentos')
                        @livewire(\App\Livewire\Admin\Branches\PaymentSettings::class, ['branch' => $branch, 'setupStep' => $step], key("setup-pagamentos-{$branch->id}"))
                    @else
                        @livewire(\App\Livewire\Admin\Branches\PrinterSettings::class, ['branch' => $branch, 'setupStep' => $step], key("setup-impressora-{$branch->id}"))
                    @endif
                @elseif ($step === 'teste')
                    @php $storeUrl = route('chat.company', $company->slug); @endphp
                    <x-admin.form-card title="Link da sua loja">
                        <x-admin.copy-field :value="$storeUrl" label="Endereço" />
                        <canvas x-data x-init="window.QRCode && QRCode.toCanvas($el, @js($storeUrl), { width: 200, margin: 1 })" role="img" aria-label="QR code do link da loja"></canvas>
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
                            <li>Aceite o pedido no painel e avance até "Entregue", ou cancele</li>
                        </ol>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">O pedido de teste aparece nos relatórios{{ $company->isFree() ? ' e conta no limite do plano Grátis' : '' }}. Cancele depois de conferir.</p>
                        <flux:button variant="primary" :href="route('admin.orders.index', ['origem' => 'guia', 'passo' => 'teste'])">Ver pedidos</flux:button>
                    </x-admin.form-card>
                @else
                    <div class="flex flex-wrap gap-2">
                        @foreach ($links as [$label, $href])
                            <flux:button :href="$href" icon-trailing="arrow-right">{{ $label }}</flux:button>
                        @endforeach
                    </div>
                @endif
            </div>

            <nav aria-label="Navegação entre passos" class="flex flex-wrap items-center gap-3 rounded-xl border bg-white p-4 dark:bg-zinc-800 dark:border-zinc-700">
                @if ($step === 'pronto')
                    <flux:button icon="arrow-left" :href="$this->stepUrl('teste')">Voltar</flux:button>
                @elseif ($insideHub)
                    <flux:button icon="arrow-left" :href="$this->stepUrl('opcionais')">Voltar aos opcionais</flux:button>
                @elseif ($previousStep)
                    <flux:button icon="arrow-left" :href="$this->stepUrl($previousStep)">Voltar</flux:button>
                @endif
                <div class="ml-auto flex flex-wrap items-center gap-3">
                    @if ($moduleStep && $storeReady)
                        <flux:button variant="ghost" icon-trailing="arrow-right" :href="$this->stepUrl('pronto')">Concluir guia</flux:button>
                    @endif
                    @if ($step === 'opcionais')
                        <flux:button variant="primary" icon-trailing="arrow-right" :href="$this->stepUrl('teste')">Continuar</flux:button>
                    @elseif (! $current['required'] && ! $current['done'])
                        <flux:button icon-trailing="forward" wire:click="skip">{{ $step === 'modulos' ? 'Seguir sem módulos' : 'Fazer depois' }}</flux:button>
                    @endif
                    @if ($step === 'pronto')
                        <flux:button variant="primary" :href="route('admin.dashboard')">Ir para o painel</flux:button>
                    @elseif ($step === 'teste' && $current['done'] && $storeReady)
                        <flux:button variant="primary" icon-trailing="arrow-right" :href="$this->stepUrl('pronto')">Concluir</flux:button>
                    @elseif ($step !== 'opcionais' && ! $insideHub && $current['done'] && $forwardStep)
                        <flux:button variant="primary" icon-trailing="arrow-right" :href="$this->stepUrl($forwardStep)">Continuar</flux:button>
                    @elseif ($step !== 'opcionais' && $step !== 'teste' && ! $insideHub && $ready)
                        <flux:button :href="route('admin.dashboard')">Ir para o painel</flux:button>
                    @elseif (! $insideHub && $current['required'] && ! $current['done'] && $nextStep)
                        {{-- Quem espera um dado (conta Vindi, CEP) segue sem travar; o passo continua pendente. --}}
                        <flux:button variant="ghost" icon-trailing="arrow-right" :href="$this->stepUrl($nextStep)">Preencher depois</flux:button>
                    @endif
                </div>
            </nav>
        </div>
    </div>
</div>

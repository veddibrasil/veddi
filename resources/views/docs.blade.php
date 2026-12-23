<x-layouts::docs title="Documentação">
    @php
        $docMedia = function (string $name): ?array {
            $path = public_path("images/docs/{$name}");
            if (file_exists($path)) {
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $type = in_array($ext, ['mov', 'mp4', 'webm']) ? 'video' : 'image';
                return ['url' => asset("images/docs/{$name}"), 'type' => $type];
            }
            return null;
        };

        // Números dos planos vêm de config/plans.php, a mesma fonte da cobrança e do painel.
        $veddi = \App\Enums\Plan::Veddi;
        $trialDays = (int) config('plans.trial_days');
        $money = fn (float $value): string => 'R$ '.number_format($value, 2, ',', '.');
        $percent = fn (float $rate): string => str_replace('.', ',', rtrim(rtrim(number_format($rate * 100, 2, '.', ''), '0'), '.')).'%';
        $feeLabel = fn (\App\Enums\Plan $plan): string => $plan->feePercentage() > 0
            ? 'Taxa da plataforma de <strong>'.$percent($plan->feePercentage()).'</strong> por pedido'
            : '<strong>Zero taxa</strong> da plataforma por pedido';
    @endphp

{{-- Skip link (aponta para a primeira seção real) --}}
<a href="#primeiros-passos"
   class="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50 focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-purple-700 focus:shadow-lg focus:outline-2 focus:outline-purple-600">
    Pular para o conteúdo
</a>

{{-- Header --}}
<header class="sticky top-0 z-40 bg-white border-b border-zinc-200 shadow-sm">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-14 flex items-center gap-4">
        <x-app-logo href="{{ route('docs') }}" class="shrink-0" />
        <span class="text-zinc-300 hidden sm:block" aria-hidden="true">|</span>
        <span class="text-sm font-semibold text-zinc-600">Documentação</span>
        <button
            id="mobile-nav-toggle"
            type="button"
            aria-expanded="false"
            aria-controls="mobile-nav"
            class="ml-auto lg:hidden flex items-center gap-2 text-sm text-zinc-700 border border-zinc-200 rounded-lg px-3 py-1.5 hover:bg-zinc-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-600"
        >
            <svg class="size-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
            </svg>
            Menu
        </button>
    </div>
    <nav id="mobile-nav" aria-label="Menu móvel da documentação" class="hidden lg:hidden border-t border-zinc-100 bg-white px-4 pb-4 pt-2 grid grid-cols-2 gap-1 max-h-[70vh] overflow-y-auto">
        @include('docs._nav')
    </nav>
</header>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 lg:flex lg:gap-8">

    {{-- Sidebar (desktop) --}}
    <aside class="hidden lg:block shrink-0 w-56">
        <nav aria-label="Menu da documentação" class="sticky top-20 space-y-0.5 max-h-[calc(100vh-6rem)] overflow-y-auto pr-1">
            @include('docs._nav')
        </nav>
    </aside>

    {{-- Content --}}
    <main class="flex-1 space-y-10 min-w-0">

        {{-- Introdução e busca --}}
        <div class="rounded-2xl border border-zinc-200 bg-white p-5 sm:p-6 shadow-sm space-y-4">
            <div>
                <h1 class="text-2xl sm:text-3xl font-bold text-zinc-900 tracking-tight">Central de Documentação Veddi</h1>
                <p class="mt-1 text-sm text-zinc-600">Guias práticos para configurar sua loja, atender clientes, organizar a equipe e acompanhar vendas, estoque e finanças.</p>
            </div>

            <div class="relative">
                <label for="docs-search" class="sr-only">Buscar na documentação</label>
                <svg class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 size-4 text-zinc-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-4.35-4.35m0 0A7.5 7.5 0 1 0 6.05 6.05a7.5 7.5 0 0 0 10.6 10.6Z"/>
                </svg>
                <input id="docs-search" type="search" autocomplete="off" placeholder="Buscar por assunto (atalho /)"
                    class="w-full rounded-xl border border-zinc-200 bg-zinc-50 pl-10 pr-20 py-3 text-sm text-zinc-800 placeholder:text-zinc-500 focus:bg-white focus:border-purple-500 focus:outline-2 focus:outline-purple-500/20">
                <button id="docs-search-clear" type="button" class="hidden absolute right-3 top-1/2 -translate-y-1/2 rounded-md px-2 py-1 text-xs font-medium text-zinc-600 hover:bg-zinc-200 focus-visible:outline-2 focus-visible:outline-purple-600">
                    Limpar
                </button>
            </div>
            <p id="docs-search-status" class="hidden text-xs text-zinc-600" role="status" aria-live="polite"></p>
            <p id="docs-search-empty" class="hidden text-sm text-zinc-600" role="status" aria-live="polite">Nada encontrado. Tente outra palavra ou limpe a busca.</p>

            <div class="flex flex-wrap items-center gap-2 pt-1">
                <span class="text-xs font-semibold text-zinc-500 mr-1">Atalhos:</span>
                <a href="#primeiros-passos" class="docs-quick-link">Primeiros passos</a>
                <a href="#pdv" class="docs-quick-link">PDV</a>
                <a href="#maquininha" class="docs-quick-link">Maquininha</a>
                <a href="#estoque-insumos" class="docs-quick-link">Estoque de insumos</a>
                <a href="#totem" class="docs-quick-link">Totem</a>
                <a href="#fiscal" class="docs-quick-link">Notas Fiscais</a>
                <a href="#clientes" class="docs-quick-link">Clientes</a>
                <a href="#financeiro" class="docs-quick-link">Financeiro</a>
                <a href="#problemas" class="docs-quick-link">Dúvidas</a>
            </div>
        </div>

        @include('docs.primeiros-passos')

        {{-- Visão Geral --}}
        <section id="visao-geral" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-purple-100 shrink-0">
                        <svg class="size-6 text-purple-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Visão Geral</h2>
                        <p class="mt-1 text-sm text-zinc-500">O que é o Veddi e como o sistema está organizado</p>
                    </div>
                </div>
                <div class="mt-5 grid sm:grid-cols-2 gap-4">
                    <div class="info-box">
                        <p class="sub-title">O que é o Veddi</p>
                        <p class="text-sm text-zinc-600">O Veddi é uma plataforma SaaS completa para restaurantes, lanchonetes e negócios de alimentação. Centraliza pedidos online, gerenciamento de cardápio, controle de estoque e operações financeiras em um único sistema multiempresa.</p>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">O que você pode fazer</p>
                        <ul class="list">
                            <li>Cadastrar sua empresa e começar a receber pedidos</li>
                            <li>Gerenciar cardápio, estoque (revenda e insumos) e filiais pelo painel</li>
                            <li>Operar balcão, mesas, totem, marketplaces e notas fiscais no mesmo lugar</li>
                            <li>Acompanhar vendas, relatórios, CMV e repasses financeiros</li>
                        </ul>
                    </div>
                    <div class="info-box sm:col-span-2">
                        <p class="sub-title mb-2">Quem usa o sistema</p>
                        <div class="grid sm:grid-cols-2 gap-3 text-sm text-zinc-600 mt-1">
                            <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full bg-green-500 inline-block" aria-hidden="true"></span><span><strong>Clientes</strong> — fazem pedidos pelo link público da loja ou no totem</span></span>
                            <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full bg-purple-600 inline-block" aria-hidden="true"></span><span><strong>Administradores</strong> — gerenciam todo o negócio pelo painel, com todas as filiais</span></span>
                            <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full bg-indigo-500 inline-block" aria-hidden="true"></span><span><strong>Gerentes de unidade</strong> — acompanham pedidos, cardápio e estoque da sua filial</span></span>
                            <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full bg-amber-500 inline-block" aria-hidden="true"></span><span><strong>Equipe da loja</strong> — caixa, cozinha, bar, entregador e garçom, cada um com a própria tela</span></span>
                            <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full bg-red-500 inline-block" aria-hidden="true"></span><span><strong>Equipe Veddi</strong> — administra a plataforma como um todo</span></span>
                        </div>
                    </div>
                    <div class="info-box sm:col-span-2">
                        <p class="sub-title">Áreas do sistema</p>
                        <div class="grid sm:grid-cols-3 gap-3 mt-1">
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Chat público <code class="text-purple-700 font-normal">/{slug}</code></p>
                                <p class="text-xs text-zinc-600">Onde seus clientes acessam o cardápio, fazem pedidos e acompanham a entrega em tempo real.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Painel Admin <code class="text-purple-700 font-normal">/admin</code></p>
                                <p class="text-xs text-zinc-600">Para administradores, gerentes e equipe gerenciarem pedidos, PDV, cardápio, estoque, fiscal e financeiro.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Totem e Senhas <code class="text-purple-700 font-normal">/totem/app</code></p>
                                <p class="text-xs text-zinc-600">Apps instaláveis separados para autoatendimento no balcão e painel de senhas na TV da loja.</p>
                            </div>
                        </div>
                    </div>
                    <x-docs.demo name="visao-geral" alt="Dashboard com indicadores de vendas, pedidos e receita por canal" guide="Consultar pedidos e voltar ao Dashboard" />
                </div>
            </div>
        </section>

        {{-- Onboarding --}}
        <section id="onboarding" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-green-100 shrink-0">
                        <svg class="size-6 text-green-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 21V5a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-2 10v-5a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v5m-4 0h4"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Cadastro de Empresa</h2>
                        <p class="mt-1 text-sm text-zinc-500">Como uma nova empresa entra no Veddi <span class="font-mono text-purple-700 text-xs">/cadastro</span></p>
                    </div>
                </div>
                <div class="mt-5 space-y-4">
                    <div class="flex gap-3 items-start">
                        <span class="step-num">1</span>
                        <div>
                            <p class="font-semibold text-sm text-zinc-700">Preencha o formulário de cadastro</p>
                            <p class="text-sm text-zinc-500 mt-0.5">Informe o nome da empresa, o endereço da loja (slug), nome e telefone da filial principal, seu nome, e-mail e senha (mínimo 8 caracteres, com letras e números), CPF ou CNPJ do responsável. O endereço completo da filial é preenchido depois, no painel: veja <a href="#primeiros-passos" class="text-purple-700 underline">Primeiros passos</a>.</p>
                        </div>
                    </div>
                    <div class="flex gap-3 items-start">
                        <span class="step-num">2</span>
                        <div>
                            <p class="font-semibold text-sm text-zinc-700">O sistema cria tudo automaticamente</p>
                            <p class="text-sm text-zinc-500 mt-0.5">Em um único processo, o sistema cria sua empresa, a primeira filial e seu usuário com acesso de administrador. Um cliente também é criado na Asaas para cobranças futuras.</p>
                        </div>
                    </div>
                    <div class="flex gap-3 items-start">
                        <span class="step-num">3</span>
                        <div>
                            <p class="font-semibold text-sm text-zinc-700">Teste grátis de {{ $trialDays }} dias</p>
                            <p class="text-sm text-zinc-500 mt-0.5">A empresa é ativada na hora, sem cartão e sem cobrança, e você entra direto no painel, no passo a passo de configuração.</p>
                        </div>
                    </div>
                    <div class="flex gap-3 items-start">
                        <span class="step-num">4</span>
                        <div>
                            <p class="font-semibold text-sm text-zinc-700">Assinatura ao fim do teste</p>
                            <p class="text-sm text-zinc-500 mt-0.5">Para continuar, assine na tela <strong>Assinatura</strong>: taxa de ativação + 1º mês ({{ $money($veddi->setupFee() + $veddi->monthlyPrice()) }} com 1 filial), no cartão de crédito.</p>
                        </div>
                    </div>
                </div>
                <div class="mt-4 info-box-amber">
                    <p class="text-xs text-amber-700"><strong>Atenção:</strong> sem assinatura até o fim do teste, a loja é suspensa e a empresa fica com o status <strong>Aguardando pagamento</strong>. Nada é apagado: entre com o seu e-mail e senha e assine na tela <strong>Assinatura</strong>.</p>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('onboarding.mp4') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Cadastro de empresa" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/onboarding.mp4</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Planos --}}
        <section id="planos" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-amber-100 shrink-0">
                        <svg class="size-6 text-amber-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Planos e Limites</h2>
                        <p class="mt-1 text-sm text-zinc-500">Um plano só: o valor acompanha o número de filiais</p>
                    </div>
                </div>
                <div class="mt-5 info-box border-purple-200 bg-purple-50">
                    <p class="sub-title text-purple-800">VEDDI</p>
                    <ul class="list">
                        <li>Pedidos <strong>ilimitados</strong></li>
                        <li>{!! $feeLabel($veddi) !!}</li>
                        <li><strong>{{ $money($veddi->monthlyPrice()) }}</strong> por mês com 1 filial</li>
                        <li><strong>{{ $money($veddi->extraBranchPrice()) }}</strong> por mês a cada filial a mais, sem limite de filiais</li>
                        <li>Personalização de marca: cores, logo e destaques do chat</li>
                    </ul>
                </div>
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-sm border-collapse">
                        <thead>
                            <tr class="text-left border-b border-zinc-200">
                                <th class="pb-2 font-semibold text-zinc-700 pr-4">Conceito</th>
                                <th class="pb-2 font-semibold text-zinc-700">O que significa</th>
                            </tr>
                        </thead>
                        <tbody class="text-zinc-600 divide-y divide-zinc-100">
                            <tr><td class="py-2 pr-4 font-medium text-zinc-700">Mensalidade</td><td class="py-2">Valor fixo do plano, cobrado todo mês no cartão de crédito via Asaas.</td></tr>
                            <tr><td class="py-2 pr-4 font-medium text-zinc-700">Taxa por pedido</td><td class="py-2"><p>A plataforma não cobra taxa por pedido. Nos pagamentos online, só a taxa do meio de pagamento é descontada (veja <a href="#carteira" class="text-purple-700 underline">Carteira</a>).</p></td></tr>
                            <tr><td class="py-2 pr-4 font-medium text-zinc-700">Taxa de ativação</td><td class="py-2">Valor único de {{ $money($veddi->setupFee()) }}, cobrado junto com o 1º mês na primeira assinatura. A troca de plano não cobra de novo.</td></tr>
                            <tr><td class="py-2 pr-4 font-medium text-zinc-700">Teste grátis</td><td class="py-2">{{ $trialDays }} dias desde o cadastro, sem cartão. Os módulos pagos são liberados depois da assinatura.</td></tr>
                            <tr><td class="py-2 pr-4 font-medium text-zinc-700">Filial extra</td><td class="py-2">Ao criar ou reativar uma filial além da primeira, o sistema mostra o valor e pede confirmação: o proporcional até o próximo vencimento é cobrado no cartão da assinatura. Desativar ou excluir reduz a mensalidade a partir do próximo vencimento, sem estorno. No teste grátis o limite é de {{ $veddi->includedBranches() }} filial.</td></tr>
                            <tr><td class="py-2 pr-4 font-medium text-zinc-700">Planos antigos</td><td class="py-2">Quem assinava o Essencial ou o PRO mantém o preço e o limite de filiais até trocar de plano ou adicionar uma filial. Nesse momento a assinatura passa para o plano VEDDI, depois de confirmar o novo valor.</td></tr>
                        </tbody>
                    </table>
                </div>
                <p class="mt-3 text-sm text-zinc-500">Para ver ou alterar seu plano, acesse o painel e clique em <span class="font-medium text-zinc-700">Assinatura</span>.</p>

                    <div class="doc-media">
                    @php $media = $docMedia('assinatura.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Comparativo de planos" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-500 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/assinatura.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Configurações --}}
        <section id="configuracoes" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-zinc-200 shrink-0">
                        <svg class="size-6 text-zinc-600" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.325.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 0 1 1.37.49l1.296 2.247a1.125 1.125 0 0 1-.26 1.431l-1.003.827c-.293.241-.438.613-.43.992a7.723 7.723 0 0 1 0 .255c-.008.378.137.75.43.991l1.004.827c.424.35.534.955.26 1.43l-1.298 2.247a1.125 1.125 0 0 1-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.47 6.47 0 0 1-.22.128c-.331.183-.581.495-.644.869l-.213 1.281c-.09.543-.56.94-1.11.94h-2.594c-.55 0-1.019-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 0 1-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 0 1-1.369-.49l-1.297-2.247a1.125 1.125 0 0 1 .26-1.431l1.004-.827c.292-.24.437-.613.43-.991a6.932 6.932 0 0 1 0-.255c.007-.38-.138-.751-.43-.992l-1.004-.827a1.125 1.125 0 0 1-.26-1.43l1.297-2.247a1.125 1.125 0 0 1 1.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.086.22-.128.332-.183.582-.495.644-.869l.214-1.28Z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Empresa</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Identidade <span class="font-mono text-purple-700 text-xs font-normal">/admin/settings</span></p>
                            <ul class="list">
                                <li><strong>Nome da empresa:</strong> exibido no painel e no chat do cliente</li>
                                <li><strong>Slug (endereço):</strong> o sufixo do link público da sua loja (ex: veddi.com.br/<strong>minha-loja</strong>). É escolhido no cadastro e não muda por esta tela</li>
                                <li><strong>Slogan:</strong> frase curta que aparece no chat do cliente</li>
                                <li><strong>Texto do rodapé:</strong> informação que aparece no rodapé do chat</li>
                                <li><strong>Prefixo do pedido:</strong> código inicial de cada número de pedido (ex: ORD, MCX). Máx. 10 letras maiúsculas ou números</li>
                                <li><strong>E-mail da empresa:</strong> o mesmo da conta Vindi. Sem ele o repasse fica retido</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Visual da loja</p>
                            <ul class="list">
                                <li>Upload do <strong>logotipo</strong>, em qualquer plano (substitui a versão anterior)</li>
                                <li>Paleta de <strong>6 cores</strong> para personalizar a identidade visual do chat e do painel (cor principal, escura, clara, secundária, clara secundária e destaque)</li>
                                <li>Cada cor deve ser um código hexadecimal válido (#RRGGBB)</li>
                            </ul>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Diferenciais do chat <span class="badge bg-purple-100 text-purple-700 ml-1">Essencial / PRO</span></p>
                        <p class="text-sm text-zinc-600 mb-2">Adicione até <strong>6 diferenciais</strong> exibidos no chat pelo computador, no início da conversa (antes de começar o pedido). Cada item tem:</p>
                        <ul class="list">
                            <li><strong>Ícone:</strong> emoji ou símbolo (máx. 10 caracteres)</li>
                            <li><strong>Título:</strong> texto principal (máx. 60 caracteres)</li>
                            <li><strong>Descrição:</strong> texto de apoio (máx. 120 caracteres)</li>
                        </ul>
                        <p class="text-sm text-zinc-500 mt-2">Exemplo: "Entrega rápida — Pedidos entregues em até 40 minutos!"</p>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Operação</p>
                        <ul class="list">
                            <li><strong>Prazo para aceitar pedidos do chat:</strong> cancela sozinho o que não for aceito (de 1 a 1440 minutos)</li>
                            <li><strong>Agendamento de pedidos:</strong> vem ligado com 60 minutos de antecedência. O cliente marca data e hora, respeitando a antecedência mínima e o horário da filial</li>
                            <li><strong>PDV (quando o módulo está ativo):</strong> permitir desconto manual e escolher quanto do cartão o operador preenche no registro manual (Básico, Com bandeira ou Completo com NSU obrigatório)</li>
                            <li><strong>Pixels de rastreamento:</strong> Meta Pixel, Google Analytics (GA4) e Google Ads, opcionais</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Taxas de pagamento online</p>
                        <p class="text-sm text-zinc-600">As taxas dos pagamentos online (PIX e cartão via Vindi) e do seu plano são descontadas automaticamente no repasse. Confira os percentuais e prazos em <a href="#pagamentos" class="text-purple-700 underline">Taxas e pagamentos</a> e <a href="#carteira" class="text-purple-700 underline">Carteira</a>.</p>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('configuracoes.mp4') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Configurações da empresa" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/configuracoes.mp4</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Filiais --}}
        <section id="filiais" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-sky-100 shrink-0">
                        <svg class="size-6 text-sky-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Filiais e Configurações de Entrega</h2>
                        <p class="mt-1 text-sm text-zinc-500">Gerenciamento de unidades <span class="font-mono text-purple-700 text-xs">/admin/branches</span> (aparece como <strong>Minha filial</strong> para gerentes)</p>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Dados da filial</p>
                            <ul class="list">
                                <li><strong>Obrigatórios:</strong> nome, rua, cidade, UF, CEP e ao menos um dia de funcionamento com horários</li>
                                <li><strong>Opcionais:</strong> telefone, número, bairro, complemento e iniciais dos pedidos (só letras e números, únicas na empresa)</li>
                                <li>Horário de abertura e fechamento é definido para cada dia da semana</li>
                                <li>Ative ou pause uma filial sem precisar excluí-la</li>
                                <li>Ao criar uma filial, copie os produtos e categorias de outra filial da empresa — o estoque não é copiado e começa zerado</li>
                                <li>Não há limite de filiais: a primeira está na mensalidade e cada filial ativa a mais soma {{ $money($veddi->extraBranchPrice()) }} por mês (veja <a href="#planos" class="inline-block py-3.5 -my-3.5 text-purple-700 underline">Planos</a>)</li>
                                <li>A empresa precisa ter ao menos 1 filial ativa — a exclusão da última é bloqueada</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Horário de funcionamento</p>
                            <p class="text-sm text-zinc-600">O sistema verifica o horário de abertura e fechamento em tempo real. Se a filial estiver fechada quando o cliente acessar o link da loja, ele verá uma mensagem informando o horário de reabertura — sem conseguir fazer pedidos.</p>
                        </div>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Configurações de entrega <span class="font-mono text-purple-700 text-xs font-normal">/admin/branches/{id}/delivery</span></p>
                        <p class="text-sm text-zinc-600 mb-3">Disponível em todos os planos. Defina como a taxa de entrega da filial é calculada:</p>
                        <div class="grid sm:grid-cols-2 gap-2">
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Taxa fixa</p>
                                <p class="text-xs text-zinc-500">Um único valor de frete para todos os pedidos, independente da distância ou localização.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Por bairro</p>
                                <p class="text-xs text-zinc-500">Taxas diferentes para cada bairro. Você cadastra os bairros atendidos e o valor de frete de cada um.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Por distância (km)</p>
                                <p class="text-xs text-zinc-500">Faixas de distância com taxas diferentes. Posicione a filial no mapa e defina o valor por faixa; deixe "Até" vazio na última faixa.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Por área no mapa</p>
                                <p class="text-xs text-zinc-500">Desenhe no mapa as áreas atendidas e defina o nome e o valor de frete de cada uma.</p>
                            </div>
                        </div>
                        <div class="mt-3 space-y-1">
                            <p class="text-sm text-zinc-600">Além do tipo de taxa, você também pode configurar:</p>
                            <ul class="list">
                                <li><strong>Valor mínimo de pedido:</strong> pedidos abaixo desse valor não aceitam entrega</li>
                                <li><strong>Frete grátis acima de:</strong> pedidos que ultrapassem esse valor não pagam frete</li>
                                <li><strong>Não faz entrega:</strong> desligue "Sim, oferecer entrega no chat" e o cliente só poderá retirar</li>
                                <li><strong>Ativar a configuração de frete:</strong> a entrega só aparece no chat com o frete configurado e ativo. Para entregar de graça, use taxa fixa R$ 0,00</li>
                            </ul>
                        </div>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('filial.mp4') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Gestão de filiais e entrega" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/filial.mp4</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        @include('docs.loja')

        {{-- Impressora --}}
        <section id="impressora" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-slate-200 shrink-0">
                        <svg class="size-6 text-slate-600" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0 1 10.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0 .229 2.523a1.125 1.125 0 0 1-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0 0 21 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 0 0-1.913-.247M6.34 18H5.25A2.25 2.25 0 0 1 3 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 0 1 1.913-.247m10.5 0a48.536 48.536 0 0 0-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5Zm-3 0h.008v.008H15V10.5Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Impressora</h2>
                        <p class="mt-1 text-sm text-zinc-500">Configuração por filial <span class="font-mono text-purple-700 text-xs">/admin/branches/{id}/printer</span></p>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Dados da impressora</p>
                            <ul class="list">
                                <li><strong>Estação:</strong> geral, cozinha, bar ou entrega</li>
                                <li><strong>Conexão:</strong> rede (endereço IP e porta, padrão 9100) ou USB (nome da impressora)</li>
                                <li><strong>Largura do papel:</strong> 58 mm (32 colunas) ou 80 mm (48 colunas) — o layout do cupom se adapta automaticamente à largura cadastrada</li>
                                <li><strong>Impressão automática</strong> e <strong>imprimir nota fiscal</strong>, por impressora</li>
                                <li>Ative ou desative sem remover a configuração</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Teste de conexão e layout</p>
                            <p class="text-sm text-zinc-600">Antes de salvar, use o botão de teste para confirmar que o sistema consegue se conectar à impressora pelo IP e porta informados. Cada filial pode ter várias impressoras, uma por estação. O computador que imprime precisa do programa <strong>QZ Tray</strong> instalado e aberto. As vias da cozinha/bar destacam o tipo de pedido e o número curto grande; o recibo geral alinha os preços na linha do item e avisa quando o pagamento está pendente.</p>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Onde é usada</p>
                        <p class="text-sm text-zinc-600">As impressoras são usadas no recibo e nas vias de produção dos pedidos e no <a href="#pdv" class="text-purple-700 underline">PDV</a>, inclusive no relatório de fechamento de caixa.</p>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('impressora.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Configuração de impressora" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/impressora.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Cardápio --}}
        <section id="cardapio" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-orange-100 shrink-0">
                        <svg class="size-6 text-orange-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Cardápio</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                            <span class="badge bg-indigo-100 text-indigo-700">branch_manager</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-4">
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Categorias <span class="font-mono text-purple-700 text-xs font-normal">/admin/categories</span></p>
                            <ul class="list">
                                <li>Organize os produtos em grupos (ex: Lanches, Bebidas, Sobremesas)</li>
                                <li>Defina a ordem de exibição no cardápio por prioridade numérica</li>
                                <li>Escolha a estação (cozinha ou bar) para separar a fila e a impressão</li>
                                <li>Edição inline — sem sair da página</li>
                                <li>Exclua categorias que não têm mais produtos</li>
                                <li>Você também pode criar uma categoria nova diretamente na tela de produto</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Produtos <span class="font-mono text-purple-700 text-xs font-normal">/admin/products</span></p>
                            <ul class="list">
                                <li><strong>Obrigatórios:</strong> categoria, nome (máx. 150, ou 100 com iFood) e preço maior que zero</li>
                                <li><strong>Opcionais:</strong> descrição, foto (até 2 MB), preço promocional (valor ou percentual) e ordem</li>
                                <li><strong>Canais:</strong> PDV, Delivery (chat), Totem, iFood, 99Food e Keeta</li>
                                <li>Fotos são armazenadas de forma segura e entregues por CDN</li>
                                <li>Ative ou desative produtos sem excluí-los</li>
                                <li>Defina a ordem de exibição dentro de cada categoria</li>
                                <li>Associe o produto a uma ou mais filiais</li>
                                <li>Filtre por nome, categoria ou filial na listagem</li>
                            </ul>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Opcionais e complementos (grupos de opções)</p>
                        <p class="text-sm text-zinc-600 mb-2">Cada produto pode ter grupos de personalização, por exemplo: "Ponto da carne", "Adicionais", "Tamanho". Dentro de cada grupo você define as opções individuais.</p>
                        <ul class="list">
                            <li>Nome do grupo (ex: "Tamanho"), quantidade mínima e máxima de escolhas e quantidade fixa quando fizer sentido</li>
                            <li>Um grupo pode ser reaproveitado em vários produtos: alterar o grupo muda todos eles</li>
                            <li>Cada opção tem nome, quantidade padrão selecionada e preço adicional (pode ser R$ 0)</li>
                            <li>O cliente vê as opções no chat e personaliza o pedido antes de adicionar ao carrinho</li>
                            <li>Os preços das opções são somados ao valor base do produto</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Produtos por filial</p>
                        <ul class="list">
                            <li>Um mesmo produto pode estar disponível em várias filiais ao mesmo tempo</li>
                            <li>Administradores de empresa selecionam todas as filiais por padrão ao criar</li>
                            <li>Gerentes de unidade criam produtos apenas para a sua filial</li>
                            <li>Cada filial tem seu próprio controle de estoque por produto</li>
                        </ul>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('cardapio.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Gestão de cardápio" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/cardapio.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        @include('docs.catalogo')

        @include('docs.pausar-produtos')

        {{-- Estoque --}}
        <section id="estoque" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-teal-100 shrink-0">
                        <svg class="size-6 text-teal-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m20.25 7.5-.625 10.632a2.25 2.25 0 0 1-2.247 2.118H6.622a2.25 2.25 0 0 1-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Estoque</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                            <span class="badge bg-indigo-100 text-indigo-700">branch_manager</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box">
                        <p class="sub-title">Controle de estoque de revenda <span class="font-mono text-purple-700 text-xs font-normal">/admin/stock · aba Revenda</span></p>
                        <ul class="list">
                            <li>Fica em <strong>Estoque › Estoque</strong> (quando o Estoque Geral está ativo, aparece na aba <strong>Revenda</strong> em <span class="font-mono text-purple-700 text-xs">/admin/stock/products</span>)</li>
                            <li>Controle o estoque produto a produto, filial a filial — o rastreamento é opcional por produto/filial</li>
                            <li>Registre entradas, saídas, inventários e <strong>perdas de revenda</strong>, consulte o <strong>Histórico</strong> de movimentações e exporte em <strong>CSV</strong></li>
                            <li>Busque produtos por nome ou filtre por unidade; gerentes de unidade veem apenas a própria filial</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Ajuste de estoque</p>
                        <p class="text-sm text-zinc-600 mb-2">Ao ajustar, você escolhe um dos três modos:</p>
                        <div class="grid sm:grid-cols-3 gap-2">
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Adicionar</p>
                                <p class="text-xs text-zinc-500">Soma a quantidade informada ao estoque atual. Útil para reposição.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Subtrair</p>
                                <p class="text-xs text-zinc-500">Desconta a quantidade informada do estoque atual. Útil para perdas ou ajustes.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Definir</p>
                                <p class="text-xs text-zinc-500">Define o estoque para o valor exato informado. Útil para inventários.</p>
                            </div>
                        </div>
                        <p class="text-xs text-zinc-500 mt-2">Toda movimentação exige uma <strong>observação</strong> (máx. 500 caracteres) para rastreabilidade. O histórico de todos os ajustes fica registrado.</p>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Quantidade mínima</p>
                            <p class="text-sm text-zinc-600">Defina a quantidade mínima aceitável por produto. Quando o estoque cair abaixo desse valor, o item aparece como "estoque baixo" na listagem.</p>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Desconto automático</p>
                            <p class="text-sm text-zinc-600">Quando um pedido é criado, o estoque de cada item é descontado automaticamente. Não é necessário fazer ajuste manual após cada venda.</p>
                        </div>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('estoque.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Controle de estoque" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/estoque.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Estoque de insumos --}}
        <section id="estoque-insumos" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-teal-100 shrink-0">
                        <svg class="size-6 text-teal-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v17.25m0 0c-1.472 0-2.882.265-4.185.75M12 20.25c1.472 0 2.882.265 4.185.75M18.75 4.97A48.416 48.416 0 0 0 12 4.5c-2.291 0-4.545.16-6.75.47m13.5 0c1.01.143 2.01.317 3 .52m-3-.52 2.62 10.726c.122.499-.106 1.028-.589 1.202a5.988 5.988 0 0 1-2.031.352 5.988 5.988 0 0 1-2.031-.352c-.483-.174-.711-.703-.59-1.202L18.75 4.97Zm-16.5.52c.99-.203 1.99-.377 3-.52m0 0 2.62 10.726c.122.499-.106 1.028-.589 1.202a5.989 5.989 0 0 1-2.031.352 5.989 5.989 0 0 1-2.031-.352c-.483-.174-.711-.703-.59-1.202L5.25 4.97Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Estoque de insumos</h2>
                        <div class="flex flex-wrap gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                            <span class="badge bg-indigo-100 text-indigo-700">branch_manager</span>
                            <span class="badge bg-zinc-100 text-zinc-700">cozinha / bar (contagem e perdas)</span>
                            <span class="badge bg-zinc-100 text-zinc-700">caixa (extrato)</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box">
                        <p class="sub-title">O que é e como ativar</p>
                        <p class="text-sm text-zinc-600">O módulo <strong>Estoque Geral</strong> ({{ $money(\App\Services\Company\AddonModulePricing::price('stock')) }}/mês avulso ou <strong>grátis no combo PDV + Nota Fiscal</strong>) controla ingredientes, embalagens, descartáveis e produtos de limpeza separadamente do estoque de revenda. Contrate ou ative em <strong>Financeiro › Assinatura</strong> (ou em <strong>Estoque › Ajustes</strong> quando incluso no combo). A navegação fica organizada em abas: <strong>Itens</strong>, <strong>Revenda</strong>, <strong>Fornecedores</strong>, <strong>Entradas</strong>, <strong>Comprar</strong>, <strong>Contagem</strong>, <strong>Perdas</strong>, <strong>Extrato</strong>, <strong>Fichas pendentes</strong>, <strong>Custos</strong> e <strong>Ajustes</strong>. Depois de ativar, cadastre os insumos (ou use uma <strong>lista pronta por tipo de negócio</strong>) e faça a primeira entrada ou contagem.</p>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Itens, códigos de barras e transferências <span class="font-mono text-purple-700 text-xs font-normal">/admin/stock</span></p>
                            <p class="text-sm text-zinc-600">Cadastre insumos com nome, tipo, unidade base (un, g ou ml), unidade de compra (ex.: caixa com 24 un) e múltiplos códigos de barras (leitor USB, Bluetooth ou câmera do celular), com <strong>busca automática GTIN/EAN</strong> para preencher nome e fator de embalagem. Importe kits prontos ou CSV, restaure itens arquivados e <strong>transfira saldo entre filiais</strong> preservando o custo médio ponderado. Defina mínimo, ideal e <strong>auto-pausa</strong> por filial.</p>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Receitas (fichas técnicas) <span class="font-mono text-purple-700 text-xs font-normal">/admin/products/{id}/recipe</span></p>
                            <p class="text-sm text-zinc-600">Monte a ficha de cada produto com adição rápida inline e cópia em lote. Adicionais, variações e contextos (viagem/salão) têm ficha própria. A aba <strong>Fichas pendentes</strong> (<span class="font-mono text-purple-700 text-xs">/admin/stock/coverage</span>) mostra produtos vendidos sem ficha para mapear o que falta.</p>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Entradas e NF-e (XML e MD-e) <span class="font-mono text-purple-700 text-xs font-normal">/admin/stock/entries</span></p>
                            <p class="text-sm text-zinc-600">Registre compras manualmente, por importação de XML NF-e ou por <strong>recebimento automático via Focus NFe (MD-e)</strong> — ativado por filial em <strong>Estoque › Ajustes</strong>, trazendo as notas emitidas contra seu CNPJ já como rascunho. Inclui conferência por código de barras e fator de conversão editável. O custo médio atualiza automaticamente; entradas lançadas podem ser visualizadas, duplicadas, corrigidas ou estornadas.</p>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Contagem <span class="font-mono text-purple-700 text-xs font-normal">/admin/stock/counts</span></p>
                            <p class="text-sm text-zinc-600">Faça o inventário pelo celular (com suporte a leitor/câmera) ou imprima a folha de contagem, item a item, por local. Ative a contagem cega para ocultar o esperado. A diferença contada vs. esperado é lançada automaticamente no extrato, e contagens fechadas ficam disponíveis para consulta e cálculo de CMV real.</p>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Perdas <span class="font-mono text-purple-700 text-xs font-normal">/admin/stock/losses</span></p>
                            <p class="text-sm text-zinc-600">Registre saídas sem venda tanto para insumos quanto para produtos de revenda (vencido, queimado, avaria, refeição de equipe). Perdas de insumos podem ser estornadas e exportadas em CSV.</p>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Comprar e Custos (CMV) <span class="font-mono text-purple-700 text-xs font-normal">/admin/stock/comprar · /admin/stock/relatorios</span></p>
                            <p class="text-sm text-zinc-600">A lista <strong>Comprar</strong> agrupa itens abaixo do mínimo ou com saldo negativo por fornecedor e filial, envia por WhatsApp e gera rascunhos de entrada. Em <strong>Custos</strong>, acompanhe consumo, perdas, margem por produto e CMV real × teórico, com exportação CSV.</p>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Consumo automático por pedido</p>
                        <p class="text-sm text-zinc-600 mb-2">Quando um pedido é criado, o sistema desconta automaticamente os insumos das fichas técnicas dos produtos vendidos em segundo plano, sem atrasar o atendimento e sem risco de desconto duplicado. Quando um insumo com auto-pausa zera, os produtos ligados a ele são pausados na filial até a reposição.</p>
                        <div class="grid sm:grid-cols-3 gap-2">
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Embalagem por pedido</p>
                                <p class="text-xs text-zinc-600">Sacola, guardanapo e talher saem uma vez por pedido, independente dos itens. Configure em <strong>Estoque › Ajustes</strong>.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Cancelamento</p>
                                <p class="text-xs text-zinc-600">Pedido cancelado antes do preparo devolve o insumo. Cancelado em preparo ou depois mantém o consumo — a tela pergunta "Já foi produzido?" nos casos dúbios em Pedidos, PDV, Comandas, Totem e marketplaces.</p>
                            </div>
                            <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                <p class="font-semibold text-xs text-zinc-700 mb-1">Produto ≠ insumo</p>
                                <p class="text-xs text-zinc-600">Produto com ficha técnica não pode usar o controle de estoque por unidade (e vice-versa). O sistema avisa se houver conflito.</p>
                            </div>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Extrato <span class="font-mono text-purple-700 text-xs font-normal">/admin/stock/movements</span></p>
                        <p class="text-sm text-zinc-600">Histórico completo de todas as movimentações de insumo: vendas, devoluções, compras, transferências entre filiais, contagens, perdas e ajustes, com exportação CSV. Para produtos de revenda, clique em <strong>Histórico</strong> na aba Revenda.</p>
                    </div>
                    <x-docs.demo name="estoque-insumos" alt="Estoque com unidades, saldos e fornecedores dos ingredientes" guide="Consultar o saldo de um ingrediente" />
                </div>
            </div>
        </section>

        {{-- Cupons --}}
        <section id="cupons" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-pink-100 shrink-0">
                        <svg class="size-6 text-pink-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 14.25l6-6m4.5-3.493V21.75l-3.75-1.5-3.75 1.5-3.75-1.5-3.75 1.5V4.757c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0 1 11.186 0c1.1.128 1.907 1.077 1.907 2.185ZM9.75 9h.008v.008H9.75V9Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm4.125 4.5h.008v.008h-.008V13.5Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Cupons</h2>
                        <p class="mt-1 text-sm text-zinc-500"><span class="font-mono text-purple-700 text-xs">/admin/coupons</span></p>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box sm:col-span-2">
                            <p class="sub-title">Tipos de cupom</p>
                            <div class="grid sm:grid-cols-2 gap-2">
                                <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                    <p class="font-semibold text-xs text-zinc-700 mb-1">Desconto percentual</p>
                                    <p class="text-xs text-zinc-500">Desconta um percentual do valor do pedido. Ex: 15% de desconto. Informe o percentual no campo "Valor do desconto".</p>
                                </div>
                                <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                    <p class="font-semibold text-xs text-zinc-700 mb-1">Desconto em valor fixo</p>
                                    <p class="text-xs text-zinc-500">Desconta um valor fixo em reais. Ex: R$ 5,00 de desconto. Informe o valor no campo "Valor do desconto".</p>
                                </div>
                                <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                    <p class="font-semibold text-xs text-zinc-700 mb-1">Frete grátis</p>
                                    <p class="text-xs text-zinc-500">Zera o valor da taxa de entrega. Não exige valor de desconto — basta criar o cupom com esse tipo.</p>
                                </div>
                                <div class="bg-white rounded-lg border border-zinc-200 p-3">
                                    <p class="font-semibold text-xs text-zinc-700 mb-1">Produto gratuito</p>
                                    <p class="text-xs text-zinc-500">Adiciona um produto específico ao pedido sem cobrança. Selecione qual produto será o brinde ao criar o cupom.</p>
                                </div>
                            </div>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Escopo do cupom</p>
                            <p class="text-sm text-zinc-600 mb-1">Para cupons percentuais ou de valor fixo, você pode restringir onde o desconto se aplica:</p>
                            <ul class="list">
                                <li><strong>Pedido inteiro:</strong> aplica sobre o subtotal total</li>
                                <li><strong>Categoria específica:</strong> aplica somente nos produtos da(s) categoria(s) selecionada(s)</li>
                                <li><strong>Produto específico:</strong> aplica somente nos produtos selecionados</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Limites e validade</p>
                            <ul class="list">
                                <li><strong>Data de início e expiração:</strong> o cupom só funciona dentro da janela de datas definida</li>
                                <li><strong>Total de usos:</strong> quantas vezes o cupom pode ser usado no total (por todos os clientes)</li>
                                <li><strong>Usos por cliente:</strong> quantas vezes o mesmo cliente pode usar o cupom (padrão: 1)</li>
                                <li><strong>Valor mínimo:</strong> pedidos abaixo desse valor não aceitam o cupom</li>
                                <li><strong>Forma de pagamento:</strong> opcionalmente só dinheiro, PIX ou cartão</li>
                            </ul>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Gerenciamento</p>
                        <ul class="list">
                            <li>Informe um código (maiúsculo e único por empresa) e um nome interno</li>
                            <li>Ative ou pause qualquer cupom sem precisar excluí-lo</li>
                            <li>Filtre a lista por status (ativo/inativo) e tipo de cupom</li>
                            <li>O contador de usos é exibido na listagem</li>
                            <li>Todas as criações, edições e exclusões são registradas no log de auditoria</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Cupom no totem</p>
                        <ul class="list">
                            <li>Ligue em <strong>Totens › Configurar › Aceitar cupom de desconto</strong>; o cliente digita o código na revisão do pedido</li>
                            <li>Cupom com limite por cliente pede o telefone antes do pagamento</li>
                            <li>Cupom preso a uma forma de pagamento mostra só essa forma, no totem e no caixa</li>
                            <li>Frete grátis não vale no totem (o pedido é sempre retirado no balcão)</li>
                        </ul>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('cupons.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Cupons de desconto" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/cupons.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Chat de Pedidos --}}
        <section id="chat-pedidos" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-blue-100 shrink-0">
                        <svg class="size-6 text-blue-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.129.166 2.27.293 3.423.379.35.026.67.21.865.501L12 21l2.755-4.133a1.14 1.14 0 0 1 .865-.501 48.172 48.172 0 0 0 3.423-.379c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0 0 12 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Chat Público de Pedidos</h2>
                        <p class="mt-1 text-sm text-zinc-500">Como o cliente final realiza um pedido <span class="font-mono text-purple-700 text-xs">/{slug-da-empresa}</span></p>
                    </div>
                </div>

                <div class="mt-5 space-y-4">
                    <p class="text-sm text-zinc-600">O fluxo de pedido é guiado passo a passo em formato de chat. O cliente não precisa criar conta e pode comprar como visitante. Cada etapa só avança após validação no servidor.</p>

                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">1. Identificação do cliente</p>
                            <ul class="list">
                                <li>O cliente informa o <strong>telefone</strong></li>
                                <li>Dados lembrados no próprio aparelho permitem continuar sem digitar de novo</li>
                                <li>Para usar um cadastro salvo, confirma um código enviado a ele</li>
                                <li>Para entrega: endereço completo, com o ponto no mapa quando o frete depende de distância ou área</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">2. Seleção de unidade e cardápio</p>
                            <ul class="list">
                                <li>Se houver mais de uma filial aberta, o cliente escolhe qual unidade quer</li>
                                <li>Se apenas uma estiver aberta, a seleção é automática</li>
                                <li>O cardápio exibe categorias e produtos da filial escolhida; itens com opcionais obrigatórios mostram o preço <strong>"a partir de"</strong> já somando as escolhas mínimas</li>
                                <li>Na personalização de <strong>opcionais e complementos</strong>, o cliente escolhe a quantidade direto na tela e pode repetir a última escolha com um toque no botão "+"</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">3. Carrinho e cupom</p>
                            <ul class="list">
                                <li>O cliente adiciona itens ao carrinho com suas opções (escolhas idênticas são agrupadas na mesma linha)</li>
                                <li>Pode aplicar um <strong>código de cupom</strong> de desconto (há limite de tentativas para evitar abuso)</li>
                                <li>O sistema valida o cupom em tempo real: verifica validade, limite de usos, valor mínimo e escopo</li>
                                <li>O valor do desconto é exibido antes da confirmação</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">4. Tipo de pedido</p>
                            <ul class="list">
                                <li><strong>Entrega:</strong> o cliente confirma o endereço. A taxa de entrega é calculada automaticamente conforme configuração da filial</li>
                                <li><strong>Retirada:</strong> o cliente retira no local. Sem taxa de entrega, sem etapa de endereço</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">5. Pagamento</p>
                            <ul class="list">
                                <li><strong>Online:</strong> PIX com QR Code e copia e cola (vale 30 minutos) ou cartão de crédito</li>
                                <li><strong>Ao receber:</strong> dinheiro, cartão na maquininha ou PIX direto para a loja</li>
                                <li>Só aparecem as formas que a filial deixou ligadas</li>
                                <li>Se o agendamento estiver ligado, o cliente escolhe receber agora ou marcar data e hora</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">6. Após o pedido</p>
                            <ul class="list">
                                <li>O status do pedido é atualizado em tempo real na tela do cliente</li>
                                <li>O cliente pode acompanhar: aguardando pagamento → pago → preparando → pronto → a caminho → entregue</li>
                                <li>Link de acompanhamento: <span class="font-mono text-xs">/{slug}/acompanhar</span> (com botão <strong>Abrir acompanhamento</strong> no computador e no celular)</li>
                                <li>Se o cliente tiver e-mail cadastrado, recebe um e-mail de confirmação do pedido</li>
                            </ul>
                        </div>
                    </div>

                    <div class="info-box-blue">
                        <p class="sub-title text-blue-800">Validações do servidor</p>
                        <p class="text-sm text-zinc-600">Todos os preços, disponibilidade de produtos, validade de cupons e cálculo de frete são verificados no servidor no momento da criação do pedido. O valor exibido na tela é sempre o valor cobrado — o cliente nunca é surpreendido.</p>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Persistência da sessão</p>
                        <p class="text-sm text-zinc-600">O estado do chat (itens no carrinho, dados do cliente) fica salvo durante a navegação. Se o cliente fechar e reabrir a página, o carrinho é recuperado automaticamente.</p>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('chat.mp4') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Chat público de pedidos" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/chat.mp4</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Dashboard e Pedidos --}}
        <section id="painel-admin" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-purple-100 shrink-0">
                        <svg class="size-6 text-purple-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 0 1-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0 1 15 18.257V17.25m6-12V15a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 15V5.25m18 0A2.25 2.25 0 0 0 18.75 3H5.25A2.25 2.25 0 0 0 3 5.25m18 0H3"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Dashboard e Pedidos</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                            <span class="badge bg-indigo-100 text-indigo-700">branch_manager</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box">
                        <p class="sub-title">Qual link compartilhar?</p>
                        <p class="text-sm text-zinc-600">Substitua <code>{loja}</code> pelo identificador da empresa no link de pedidos.</p>
                        <ul class="list">
                            <li><strong>Pedidos</strong> — <code>/{loja}</code> abre o chat. Para consultar o andamento, use <code>/{loja}/acompanhar</code>.</li>
                            <li><strong>Vitrine pública</strong> — <code>/loja/{loja}</code> apresenta o cardápio quando a vitrine está habilitada e a empresa está ativa.</li>
                            <li><strong>Reservas e fila</strong> — compartilhe <code>/{loja}/reservas</code> depois de <a class="underline" href="#salao">configurar a filial</a>.</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Dashboard <span class="font-mono text-purple-700 text-xs font-normal">/admin/dashboard</span></p>
                        <ul class="list">
                            <li>Painel inicial com resumo do dia: total de pedidos e receita; o saldo aparece para o administrador</li>
                            <li>Quantos pedidos estão pendentes neste momento</li>
                            <li>Durante o teste grátis, o administrador vê quantos dias faltam</li>
                            <li>Os números são atualizados automaticamente — sem precisar recarregar a página</li>
                            <li>Gerentes de unidade visualizam apenas os dados da sua filial</li>
                            <li><strong>Comparativo de filiais</strong> (com 2 filiais ou mais): faturamento, pedidos, ticket médio, cancelados e participação de cada filial em hoje, 7 ou 30 dias, com a variação contra o período anterior. Aparece para quem vê a rede inteira; clique na filial para abrir o relatório dela</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Lista de Pedidos <span class="font-mono text-purple-700 text-xs font-normal">/admin/orders</span></p>
                        <ul class="list">
                            <li>Veja todos os pedidos com busca por número do pedido ou nome do cliente</li>
                            <li>Filtre por status: pendente, aguardando pagamento, agendado, pago, preparando, pronto, a caminho, entregue, cancelado, reembolsado</li>
                            <li>Os pedidos mais recentes aparecem primeiro</li>
                            <li>Clique em qualquer pedido para ver os detalhes completos</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Detalhes do Pedido <span class="font-mono text-purple-700 text-xs font-normal">/admin/orders/{id}</span></p>
                        <ul class="list">
                            <li>Visualize todos os itens pedidos, valores, forma de pagamento e dados do cliente</li>
                            <li>Avance o status pelo ciclo: pago → preparando → pronto → a caminho (só entrega) → entregue</li>
                            <li>Enquanto o pedido está em aberto, dá para corrigir endereço e itens (menos em marketplaces)</li>
                            <li>Pagar ao receber: confirme o recebimento no painel quando o dinheiro entrar</li>
                            <li>Cancele o pedido quando necessário — o estoque é restaurado automaticamente</li>
                            <li>Para pedidos pagos cancelados: o reembolso é processado automaticamente</li>
                            <li>Histórico de mudanças de status e todas as ações realizadas no pedido</li>
                                                        <li>Imprima ou salve o comprovante do pedido em PDF <span class="font-mono text-purple-700 text-xs">/admin/orders/{id}/receipt</span></li>
                        </ul>
                    </div>
                    <div class="info-box-amber">
                        <p class="text-xs text-amber-700"><strong>Cancelamento:</strong> o motivo é obrigatório e fica no histórico com o nome de quem cancelou. Pedido cancelado ou reembolsado não reabre. Quando há pagamento online confirmado, confira no pedido se o estorno foi concluído.</p>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('dashboard.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Dashboard e pedidos" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/dashboard.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        @include('docs.aceite')

        {{-- Kanban de Pedidos --}}
        <section id="kanban" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-lime-100 shrink-0">
                        <svg class="size-6 text-lime-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 4.5v15m6-15v15m-10.875 0h15.75c.621 0 1.125-.504 1.125-1.125V5.625c0-.621-.504-1.125-1.125-1.125H4.125C3.504 4.5 3 5.004 3 5.625v12.75c0 .621.504 1.125 1.125 1.125Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Kanban de Pedidos</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                            <span class="badge bg-indigo-100 text-indigo-700">branch_manager</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box">
                        <p class="sub-title">Alternar entre Lista e Kanban <span class="font-mono text-purple-700 text-xs font-normal">/admin/orders?viewMode=kanban</span></p>
                        <p class="text-sm text-zinc-600">Na tela de pedidos, um botão alterna entre a visão em lista (tradicional) e a visão em quadro Kanban. A escolha fica salva na URL — se você atualizar a página ou compartilhar o link, a visão selecionada é mantida.</p>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Colunas por status</p>
                        <p class="text-sm text-zinc-600 mb-2">Cada coluna representa um status do pedido, na ordem do fluxo operacional:</p>
                        <ul class="list">
                            <li>As colunas seguem o fluxo do pedido; os que esperam aceite, de qualquer canal, ficam juntos em uma coluna própria</li>
                            <li>Cozinha, bar e entregador usam uma fila em cartões no lugar do quadro</li>
                            <li>Cada coluna mostra a contagem de pedidos e carrega <strong>15 pedidos por vez</strong> — use "Carregar mais" para ver os próximos</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Arrastar e soltar (drag-and-drop)</p>
                        <ul class="list">
                            <li>Arraste o cartão de um pedido para outra coluna para mudar seu status</li>
                            <li>O sistema valida a transição no servidor — movimentos inválidos são revertidos automaticamente</li>
                            <li>Ao mover um pedido para "Cancelado", o estoque dos itens é restaurado, igual ao cancelamento pela lista</li>
                        </ul>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('kanban.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Kanban de pedidos" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/kanban.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- PDV --}}
        <section id="pdv" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-cyan-100 shrink-0">
                        <svg class="size-6 text-cyan-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 15.75V18m-7.5-6.75h.008v.008H8.25v-.008Zm0 2.25h.008v.008H8.25V13.5Zm0 2.25h.008v.008H8.25v-.008Zm0 2.25h.008v.008H8.25V18Zm2.25-4.5h.008v.008H10.5v-.008Zm0 2.25h.008v.008H10.5V13.5Zm0 2.25h.008v.008H10.5v-.008Zm0 2.25h.008v.008H10.5V18Zm2.25-4.5h.008v.008H12.75v-.008Zm0 2.25h.008v.008H12.75V13.5Zm0 2.25h.008v.008H12.75v-.008Zm0 2.25h.008v.008H12.75V18Zm2.25-2.25h.008v.008H15v-.008Zm0-4.5h.008v.008H15v-.008Zm0 2.25h.008v.008H15V13.5ZM6.75 8.25h10.5M6 21h12a1.5 1.5 0 0 0 1.5-1.5V4.5A1.5 1.5 0 0 0 18 3H6a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 6 21Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">PDV — Ponto de Venda</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-cyan-100 text-cyan-700">Add-on pago</span>
                            <span class="font-mono text-purple-700 text-xs self-center">/admin/pdv</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box">
                        <p class="sub-title">O que é</p>
                        <p class="text-sm text-zinc-600">Terminal de venda presencial para vender no balcão ou em mesas/comandas, sem depender do chat público. É um <strong>módulo pago opcional</strong> (R$ {{ number_format(\App\Services\Company\AddonModulePricing::price('pdv'), 2, ',', '.') }}/mês, somado à mensalidade do plano atual) — ative ou cancele em <a href="#faturamento" class="text-purple-700 underline">Faturamento</a>. Operam o caixa e o administrador; a cozinha pode fazer venda direta e o garçom (módulo Garçom) usa só mesas e comandas.</p>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Fluxo de venda</p>
                        <div class="space-y-2 mt-1">
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-cyan-600 text-white text-xs">1</span>
                                <p class="text-sm text-zinc-600">Abra o caixa informando o valor inicial em dinheiro e, opcionalmente, o nome do terminal</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-cyan-600 text-white text-xs">2</span>
                                <p class="text-sm text-zinc-600">Monte o carrinho pelo catálogo, busca por nome ou leitor de código de barras. Produtos com opcionais abrem uma tela de personalização</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-cyan-600 text-white text-xs">3</span>
                                <p class="text-sm text-zinc-600">Escolha venda no balcão ou com entrega (exige cliente cadastrado), aplique desconto manual se habilitado, e finalize o pagamento</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-cyan-600 text-white text-xs">4</span>
                                <p class="text-sm text-zinc-600">O recibo é impresso automaticamente (se configurado) e o pedido entra no histórico da sessão</p>
                            </div>
                        </div>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Mesa / Comanda</p>
                            <ul class="list">
                                <li>Alterne entre modo "Balcão" (venda direta) e modo "Mesa/Comanda" (conta aberta)</li>
                                <li>Abra uma comanda por vez ou em lote — informe vários nomes separados por vírgula ou linha</li>
                                <li>Adicione itens à comanda aberta a qualquer momento, antes de fechar</li>
                                <li><strong>Receber parte (Alt+E):</strong> registre dinheiro, Pix ou cartão sem fechar a comanda. Total, pago e saldo ficam visíveis para caixa e garçom</li>
                                <li>Cartão e Pix podem ir para a maquininha integrada. Aprovação parcial mantém a conta aberta; aprovação no fechamento encerra a comanda</li>
                                <li>Pagamento manual pode ser desfeito pelo mesmo caixa, na sessão aberta, com motivo. Pagamento da maquininha usa estorno</li>
                                <li>Ao fechar, escolha a forma de pagamento e finalize a conta</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Formas de pagamento e divisão</p>
                            <ul class="list">
                                <li><strong>Dinheiro:</strong> informe o valor recebido — o troco é calculado automaticamente</li>
                                <li><strong>Maquininha integrada (Cartão e Pix):</strong> envia crédito à vista, débito ou Pix direto para a Smart POS (sem parcelamento). Sem máquina ativa, ou se o Pix já foi recebido fora, use o registro manual (<strong>Já recebi o Pix</strong>)</li>
                                <li><strong>Pagamento dividido:</strong> divida a conta em partes iguais ou desiguais combinando dinheiro, Pix e cartão — inclusive cobrando partes na maquininha</li>
                                <li>Desconto manual (fixo ou percentual) só fica disponível se a empresa habilitar essa opção</li>
                                <li><strong>Consumo de funcionário:</strong> quando ligado na filial, só no balcão; não é venda e não emite nota</li>
                            </ul>
                        </div>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Atalhos de teclado no checkout</p>
                            <p class="text-sm text-zinc-600 mb-2">Opere a venda direta e o fechamento de comanda sem tirar as mãos do teclado (pressione <kbd class="rounded border border-zinc-300 bg-white px-1.5 py-0.5 font-mono text-xs">F1</kbd> para ver todos na tela):</p>
                            <ul class="list">
                                <li><kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">F2</kbd> abrir pagamento · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">F10</kbd> confirmar</li>
                                <li><kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">F7</kbd> dinheiro · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">F8</kbd> Pix · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">F9</kbd> cartão de crédito · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">F4</kbd> cartão de débito · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">F3</kbd> consumo de funcionário</li>
                                <li><kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+C</kbd> cliente · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+X</kbd> desconto · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+V</kbd> dividir · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+N</kbd> nota · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+O</kbd> observação</li>
                                <li><kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+M</kbd> maquininha ou manual · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+E</kbd> receber parte da comanda · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+P</kbd> já pago ou receber na entrega · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+A</kbd> agendar · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">Alt+L</kbd> limpar carrinho · <kbd class="rounded border border-zinc-300 bg-white px-1 py-0.5 font-mono text-xs">/</kbd> buscar produto</li>
                                <li>A tecla de cada ação aparece no próprio botão</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Sessão de caixa</p>
                            <ul class="list">
                                <li>Cada operador tem sua própria sessão de caixa por filial (suporte a múltiplos terminais)</li>
                                <li>Registre suprimentos (entrada de dinheiro) e sangrias (retirada) durante o turno, sempre com motivo</li>
                                <li><strong>Fechamento cego:</strong> o operador informa só o valor contado, sem ver o valor esperado; pendências da maquininha são avisadas no fechamento</li>
                                <li>Valor esperado, vendas e diferença ficam para o administrador, nos relatórios de fechamento e no Relatório PDV</li>
                                <li>Feche o caixa no fim do turno: caixa esquecido aberto não entra no relatório como fechado</li>
                                <li>Histórico de sessões fechadas e pedidos cancelados, com restauração automática de estoque</li>
                            </ul>
                        </div>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('pdv.mp4') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="PDV — Ponto de Venda" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/pdv.mp4</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        @include('docs.operacao')

        @include('docs.canais')

        {{-- WhatsApp --}}
        <section id="whatsapp" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-green-100 shrink-0">
                        <svg class="size-6 text-green-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 9.75a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375m-13.5 3.01c0 1.6 1.123 2.994 2.707 3.227 1.087.16 2.185.283 3.293.369V21l4.184-4.183a1.14 1.14 0 0 1 .778-.332 48.294 48.294 0 0 0 5.83-.498c1.585-.233 2.708-1.626 2.708-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0 0 12 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Notificações por WhatsApp</h2>
                        <p class="mt-1 text-sm text-zinc-500">Avise o cliente a cada etapa do pedido, pelo número da sua loja <span class="font-mono text-purple-700 text-xs">/admin/settings/whatsapp</span></p>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box-amber">
                        <p class="text-xs text-amber-700"><strong>Em liberação:</strong> a tela de WhatsApp ainda não aparece para todas as lojas e a opção de consentimento no chat está temporariamente desligada, por isso novos clientes ainda não recebem avisos. Fale com o suporte antes de contratar ou configurar a conta na Meta. O texto abaixo descreve como o recurso funciona.</p>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">O que é</p>
                        <p class="text-sm text-zinc-600">Cada restaurante conecta o <strong>próprio número de WhatsApp</strong>. A partir daí, o Veddi envia ao cliente mensagens pré-aprovadas pela Meta (dona do WhatsApp) sempre que o pedido muda de etapa: recebido, em preparo, saiu para entrega e assim por diante. A tela fica em Loja &gt; WhatsApp e só o administrador da empresa consegue conectar, desconectar e ligar as notificações.</p>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Antes de conectar, você precisa de</p>
                        <ul class="list">
                            <li><strong>Uma conta do Facebook</strong> para autorizar a conexão (a mesma que administra o seu negócio, se já tiver)</li>
                            <li><strong>Um cartão cadastrado no WhatsApp Manager:</strong> a Meta pode cobrar pelas mensagens enviadas, e essa cobrança é feita por ela, direto na forma de pagamento da sua conta — não passa pelo Veddi</li>
                            <li><strong>Um número de celular</strong> que pode ser novo (ainda sem WhatsApp) ou o número que você já usa no app <strong>WhatsApp Business</strong>. No segundo caso, mantenha o app atualizado no celular: ele continua funcionando normalmente em paralelo</li>
                        </ul>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Como conectar</p>
                        <div class="space-y-2 mt-1">
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">1</span>
                                <p class="text-sm text-zinc-600">Abra <strong>Loja &gt; WhatsApp</strong> e clique em <strong>Conectar WhatsApp</strong></p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">2</span>
                                <p class="text-sm text-zinc-600">Uma janela da Meta abre: entre com o Facebook e escolha (ou crie) a conta do WhatsApp Business da sua loja</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">3</span>
                                <p class="text-sm text-zinc-600">Informe o número e siga as instruções da tela para confirmá-lo (código por SMS ou ligação para número novo; confirmação no app WhatsApp Business para um número que você já usa)</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">4</span>
                                <p class="text-sm text-zinc-600">Conclua todas as etapas da janela. Não feche antes do fim: a conexão só é iniciada quando a Meta confirma</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">5</span>
                                <p class="text-sm text-zinc-600">De volta ao Veddi, acompanhe o progresso. A Meta precisa <strong>aprovar as mensagens</strong> antes do uso, o que leva de alguns minutos a poucas horas. Você pode sair da tela: a conexão ativa sozinha</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">6</span>
                                <p class="text-sm text-zinc-600">Com o status <strong>Conectado</strong>, ligue as notificações, escolha em quais etapas avisar, salve e use <strong>Enviar teste</strong> para receber uma mensagem de exemplo no seu celular</p>
                            </div>
                        </div>
                    </div>

                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Status da conexão</p>
                            <ul class="list">
                                <li><strong>Não conectado:</strong> nenhum número foi conectado ainda</li>
                                <li><strong>Conectando:</strong> a Meta está autorizando o número ou aprovando as mensagens. A lista mostra o status de cada mensagem (Em análise, Aprovado, Rejeitado)</li>
                                <li><strong>Conectado:</strong> tudo pronto. Mostra o nome verificado, o número, a qualidade e o limite diário da Meta</li>
                                <li><strong>Com problema:</strong> a conexão parou. A tela explica o motivo e oferece <strong>Reconectar WhatsApp</strong></li>
                                <li><strong>Desconectado:</strong> você (ou a Meta) encerrou a conexão. Reconecte quando quiser</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Qualidade do número</p>
                            <ul class="list">
                                <li><strong>Alta (verde):</strong> tudo certo</li>
                                <li><strong>Média (amarela):</strong> atenção, os clientes começam a reclamar das mensagens</li>
                                <li><strong>Baixa (vermelha):</strong> a Meta pode limitar ou bloquear os envios. Isso acontece quando muitos clientes bloqueiam ou denunciam o número</li>
                            </ul>
                            <p class="text-sm text-zinc-600 mt-2">O limite diário indica para quantos clientes diferentes o número pode enviar mensagens em 24 horas. Ele sobe sozinho conforme a qualidade se mantém boa.</p>
                        </div>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Quando o cliente é avisado</p>
                        <ul class="list">
                            <li>Pedido recebido, pedido agendado, pagamento confirmado, em preparo, pronto (retirada ou entrega), saiu para entrega, entregue, cancelado e reembolsado — cada etapa pode ser ligada ou desligada</li>
                            <li>Cada etapa gera <strong>uma única mensagem</strong> por pedido, mesmo que o status seja atualizado mais de uma vez</li>
                            <li>Pedidos feitos no PDV ou vindos do iFood <strong>não</strong> geram mensagens. Pedidos pagos em dinheiro na entrega não recebem "pagamento confirmado"</li>
                            <li>O envio do código PIX por WhatsApp ainda não está disponível (aparece como "em breve")</li>
                        </ul>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Consentimento do cliente</p>
                        <p class="text-sm text-zinc-600">No chat de pedidos, ao informar o telefone, aparece a opção <strong>"Quero receber atualizações do meu pedido pelo WhatsApp"</strong>, sempre desmarcada. <strong>Só recebe mensagens quem marcar.</strong> O consentimento vale para a sua loja e não é compartilhado com outras empresas do Veddi. O cliente pode parar a qualquer momento respondendo <strong>PARAR</strong>, <strong>SAIR</strong>, <strong>STOP</strong> ou <strong>CANCELAR</strong> à mensagem; depois disso, só volta a receber se marcar a opção de novo em um novo pedido. A opção só aparece no chat enquanto o WhatsApp da loja estiver ativo com as notificações ligadas.</p>
                    </div>

                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Número em uso no app WhatsApp Business</p>
                            <p class="text-sm text-zinc-600">Se você conectou um número que já usa no app, mantenha o app aberto e em uso no celular. A Meta desconecta a integração depois de cerca de <strong>14 dias sem uso do app</strong>. O Veddi avisa a você, pelo sino do painel e por e-mail, quando o app passa de 12 dias parado.</p>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Avisos do Veddi sobre o WhatsApp</p>
                            <p class="text-sm text-zinc-600">Todos os dias o Veddi confere as conexões. Se o app estiver parado há muito tempo, a conexão tiver parado de funcionar ou a qualidade do número estiver baixa, os administradores da empresa recebem um aviso no sino do painel e por e-mail. O aviso se repete a cada 7 dias enquanto o problema continuar.</p>
                        </div>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Acompanhando as mensagens de um pedido</p>
                        <p class="text-sm text-zinc-600">No detalhe do pedido, a seção <strong>Notificações WhatsApp</strong> lista cada aviso enviado com o horário e o status (na fila, enviada, entregue, lida ou falhou). Quando uma mensagem falha, o motivo aparece em português, por exemplo: o cliente não tem WhatsApp naquele número, ou pediu para não receber mensagens.</p>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Problemas comuns</p>
                        <ul class="list">
                            <li><strong>Autorização recusada ou expirada:</strong> clique em Reconectar WhatsApp e refaça a autorização com o Facebook</li>
                            <li><strong>Problema de pagamento:</strong> ajuste a forma de pagamento da conta no WhatsApp Manager da Meta</li>
                            <li><strong>Conta desativada pela Meta:</strong> confira o motivo no WhatsApp Manager. Enquanto estiver desativada, nenhuma mensagem é enviada</li>
                            <li><strong>Número já conectado a outra empresa:</strong> desconecte-o na outra empresa antes de conectar aqui, ou fale com o suporte</li>
                            <li><strong>Mensagem rejeitada pela Meta:</strong> fale com o suporte do Veddi para reenviar os modelos</li>
                        </ul>
                    </div>

                    <div class="info-box">
                        <p class="sub-title">Desconectar</p>
                        <p class="text-sm text-zinc-600">Em <strong>Desconectar</strong>, o Veddi deixa de enviar mensagens pelo seu número e descarta a autorização. Um número em uso no app WhatsApp Business continua funcionando normalmente no app. Você pode reconectar quando quiser.</p>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('whatsapp.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Notificações por WhatsApp" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/whatsapp.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Relatórios --}}
        <section id="relatorios" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-violet-100 shrink-0">
                        <svg class="size-6 text-violet-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Relatórios</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                            <span class="badge bg-indigo-100 text-indigo-700">branch_manager</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box">
                        <p class="sub-title">Onde as vendas param?</p>
                        <ul class="list">
                            <li>Em <strong>Funil do chat</strong>, filtre por filial e período da primeira visita. Compare as etapas consecutivas para localizar onde os clientes desistem.</li>
                            <li>Em <strong>Engenharia de cardápio</strong>, compare popularidade e margem. Se um item vende muito e deixa pouca margem, confira o custo da ficha técnica antes de rever o preço.</li>
                        </ul>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Filtros disponíveis <span class="font-mono text-purple-700 text-xs font-normal">/admin/orders/report</span></p>
                            <ul class="list">
                                <li>Período de datas (início e fim) — padrão: mês atual</li>
                                <li>Filial específica ou todas as filiais</li>
                                <li>Status dos pedidos</li>
                                <li>Forma de pagamento (PIX, cartão, dinheiro)</li>
                                <li>Tipo de pedido (entrega ou retirada)</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Métricas calculadas</p>
                            <ul class="list">
                                <li>Total de pedidos no período</li>
                                <li>Receita total (excluindo cancelados e reembolsados)</li>
                                <li>Ticket médio por pedido</li>
                                <li>Forma de pagamento mais utilizada pelos clientes</li>
                                <li>Número de filiais com pedidos no período</li>
                            </ul>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Exportação</p>
                        <ul class="list">
                            <li><strong>CSV:</strong> exporta os dados filtrados em formato planilha. Inclui número do pedido, cliente, filial, data, método de pagamento, tipo, status e total</li>
                            <li><strong>PDF:</strong> relatório formatado com o logo e nome da sua empresa para guardar ou compartilhar <span class="font-mono text-purple-700 text-xs">/admin/orders/report/pdf</span></li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Itens vendidos <span class="font-mono text-purple-700 text-xs font-normal">/admin/reports/sold-items</span></p>
                        <ul class="list">
                            <li>Somente o administrador da empresa</li>
                            <li>Filtre por período, filial, canal e categoria para ver o que mais e o que menos vende</li>
                            <li>Sugestões de venda chegam pelo sino do painel</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Relatórios de custo e CMV <span class="font-mono text-purple-700 text-xs font-normal">/admin/stock/relatorios</span></p>
                        <ul class="list">
                            <li>Disponível com o módulo Estoque Geral ativo (administrador ou gerente de filial)</li>
                            <li>Consolida consumo de insumos, perdas, margem por produto (receita × custo) e CMV real × teórico entre contagens</li>
                            <li>Inclui exportação em CSV</li>
                        </ul>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('relatorios.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Relatório de pedidos" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/relatorios.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Notas Fiscais --}}
        <section id="fiscal" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-red-100 shrink-0">
                        <svg class="size-6 text-red-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Notas Fiscais — NFC-e e NF-e</h2>
                        <p class="mt-1 text-sm text-zinc-500">Módulo Fiscal (R$ {{ number_format(\App\Services\Company\AddonModulePricing::price('fiscal'), 2, ',', '.') }}/mês) <span class="font-mono text-purple-700 text-xs">/admin/fiscal/notas</span></p>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box">
                        <p class="sub-title">O que é</p>
                        <p class="text-sm text-zinc-600">Emissão de <strong>NFC-e (modelo 65)</strong> para consumidor e <strong>NF-e (modelo 55)</strong> para vendas com CNPJ ou em lote, integrada com a Focus NFe. Quem visualiza precisa da permissão <code class="text-purple-700 font-normal">fiscal.view</code>; quem emite ou cancela precisa de <code class="text-purple-700 font-normal">fiscal.issue</code>; quem configura precisa de <code class="text-purple-700 font-normal">fiscal.settings</code>.</p>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Quando a nota é emitida</p>
                        <p class="text-sm text-zinc-600">No PDV, marque <strong>Emitir e imprimir nota fiscal</strong> antes de confirmar o pagamento: a nota é emitida e impressa assim que autorizada. Logo abaixo informe o <strong>CPF/CNPJ na nota</strong> (opcional); com CNPJ, razão social e endereço da empresa são buscados automaticamente para você conferir. Os demais pedidos pagos ficam em <span class="font-mono text-purple-700 text-xs">/admin/fiscal/controle</span> (Controle de notas), onde você filtra, seleciona quantos quiser e emite em lote. A nota emitida depois sai com a data da emissão.</p>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Emissão automática de NFC-e</p>
                        <p class="text-sm text-zinc-600">Em <span class="font-mono text-purple-700 text-xs">/admin/fiscal/configuracoes</span>, ligue <strong>Emitir NFC-e automaticamente nesta filial</strong>. A partir daí, pedidos do chat e do PDV recebem a NFC-e sozinhos assim que a loja aceita o pedido e o pagamento é recebido (venda a receber ou agendada recebe quando for paga). No PDV a opção <strong>Emitir e imprimir nota fiscal</strong> já vem marcada; desmarque se aquela venda não deve ter nota. Pedidos feitos antes de ligar não são emitidos. Ficam para o Controle de notas: CNPJ (NF-e), iFood, 99Food e Keeta, brinde sem valor e qualquer pendência de cadastro. Se o pedido for cancelado, a nota é cancelada junto dentro do prazo da SEFAZ; fora do prazo, você recebe um aviso e o pedido aparece no filtro <strong>Pedido cancelado com nota ativa</strong>. Falhas aparecem num aviso único por hora. Se várias notas seguidas forem rejeitadas, a emissão automática da filial é pausada até você corrigir e clicar em <strong>Já corrigi, retomar</strong>.</p>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Status da nota</p>
                            <ul class="list">
                                <li><strong>Emitida:</strong> nota gerada e autorizada, com chave de acesso disponível</li>
                                <li><strong>Pendente:</strong> aguardando retorno da Focus NFe</li>
                                <li><strong>Cancelada:</strong> emissão cancelada, com justificativa registrada</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Busca e consulta</p>
                            <p class="text-sm text-zinc-600">Encontre uma nota pela chave de acesso, pela referência do provedor (Focus NFe) ou pelo número do pedido. Filtre a lista por status.</p>
                        </div>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Cancelamento, Carta de Correção e Inutilização</p>
                            <ul class="list">
                                <li><strong>Cancelamento:</strong> só em notas ativas dentro do prazo da SEFAZ, com justificativa de no mínimo 15 caracteres</li>
                                <li><strong>Carta de Correção (NF-e):</strong> corrija observações permitidas em NF-e autorizada diretamente pela lista de notas</li>
                                <li><strong>Inutilização (NF-e):</strong> inutilize faixas de numeração saltadas direto na tela de Notas Fiscais</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Exportação mensal para o contador</p>
                            <p class="text-sm text-zinc-600">Em <strong>Fiscal › Notas Fiscais</strong>, gere o pacote mensal com os arquivos <strong>XML e PDF</strong> das notas emitidas no período para enviar ao seu contador, além de baixar o XML ou DANFE de cada nota individualmente.</p>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Dados fiscais <span class="font-mono text-purple-700 text-xs font-normal">/admin/fiscal/configuracoes</span></p>
                        <ul class="list">
                            <li>Preenchidos <strong>por filial</strong>: razão social, CNPJ, endereço, e-mail e telefone</li>
                            <li>Inscrição Estadual (e Municipal, se houver) e regime tributário (CRT)</li>
                            <li>Certificado digital A1 (.pfx ou .p12, até 2 MB) e a senha dele</li>
                            <li>CSC de produção e ID do token CSC, obtidos na SEFAZ do seu estado</li>
                            <li>Ambiente (homologação para testes, produção para valer), série da NFC-e e da NF-e</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Dados fiscais dos produtos</p>
                        <p class="text-sm text-zinc-600">No cadastro do produto informe NCM, CFOP, situação do ICMS, origem, unidade e, quando exigido, CEST, PIS e COFINS. Há um cadastro geral e exceções por filial. Para preencher muitos produtos de uma vez, use <strong>Fiscal › Tributação em lote</strong>. Confirme os códigos com o seu contador.</p>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('fiscal.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Notas fiscais — NFC-e e NF-e" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/fiscal.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Carteira --}}
        @include('docs.gestao')

        <section id="carteira" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-emerald-100 shrink-0">
                        <svg class="size-6 text-emerald-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 12a2.25 2.25 0 0 0-2.25-2.25H15a3 3 0 1 1-6 0H5.25A2.25 2.25 0 0 0 3 12m18 0v6a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 18v-6m18 0V9M3 12V9m18 0a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 9m18 0V6a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 6v3"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Carteira e repasses</h2>
                        <p class="text-sm text-zinc-600">Com o módulo Financeiro ativo, consulte <a class="underline" href="#financeiro">Dia a dia › Recebíveis</a>.</p>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="info-box">
                        <p class="sub-title">Histórico de movimentações <span class="font-mono text-purple-700 text-xs font-normal">/admin/wallet</span></p>
                        <ul class="list">
                            <li>Lista os lançamentos da carteira: créditos de pedidos, saques e estornos</li>
                            <li>Cada crédito mostra as taxas descontadas (gateway e plataforma) e o valor líquido que você recebe</li>
                            <li>Em um estorno, a devolução das taxas aparece como entrada (+), já que volta para você</li>
                            <li>A lista é paginada e atualizada em tempo real quando um novo lançamento ocorre</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Saldo e saque</p>
                        <ul class="list">
                            <li>O botão <strong>"Ver saldo"</strong> redireciona para o painel da Vindi (abre em nova aba)</li>
                            <li>Consulta de saldo disponível, valor em carência e solicitação de saque agora são feitos diretamente no painel da Vindi, fora do admin</li>
                        </ul>
                    </div>
                    <div class="info-box-blue">
                        <p class="text-xs text-blue-800"><strong>Como o dinheiro chega à carteira:</strong> Após a confirmação do pagamento, o valor líquido é creditado automaticamente. No PIX, é descontada só a taxa do gateway Vindi ({{ $percent((float) config('payments.vindi_pix_rate')) }}). No cartão, a taxa é de 2,91% em qualquer bandeira: por padrão o cliente paga o acréscimo; se a loja absorve a taxa, ela sai do repasse. A plataforma não cobra taxa por pedido. O valor fica em carência até o prazo de liberação (PIX D+1, cartão e boleto D+2) e depois pode ser sacado pelo painel da Vindi.</p>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('carteira.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Carteira financeira" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/carteira.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Faturamento --}}
        <section id="faturamento" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-amber-100 shrink-0">
                        <svg class="size-6 text-amber-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 14.25l6-6m4.5-3.493V21.75l-3.75-1.5-3.75 1.5-3.75-1.5-3.75 1.5V4.757c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0 1 11.186 0c1.1.128 1.907 1.077 1.907 2.185Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Faturamento e Plano</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Seu plano atual <span class="font-mono text-purple-700 text-xs font-normal">/admin/billing</span></p>
                            <ul class="list">
                                <li>Veja o plano atual, status da conta e próxima data de vencimento</li>
                                <li>Histórico de cobranças realizadas pelo Veddi</li>
                                <li>Esta área fica acessível mesmo que sua conta esteja temporariamente bloqueada</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Status da conta</p>
                            <ul class="list">
                                <li><strong>Ativo:</strong> tudo funcionando normalmente</li>
                                <li><strong>Aguardando pagamento:</strong> teste encerrado ou primeira assinatura ainda não paga</li>
                                <li><strong>Em atraso:</strong> mensalidade não paga — funcionalidades podem ser limitadas</li>
                                <li><strong>Bloqueado:</strong> conta suspensa por inadimplência</li>
                                <li><strong>Cancelada:</strong> o período pago de quem cancelou terminou</li>
                            </ul>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Módulos adicionais</p>
                        <ul class="list">
                            @foreach (\App\Services\Company\AddonModulePricing::MODULES as $module => $definition)
                                <li>
                                    <strong>{{ $definition['label'] }}:</strong> {{ $money(\App\Services\Company\AddonModulePricing::price($module)) }}/mês
                                    @if ($module === 'stock')
                                        (grátis ao contratar Módulo PDV + Módulo Fiscal)
                                    @endif
                                </li>
                            @endforeach
                            <li>As opções variam por filial e disponibilidade. Quando aparecer <strong>Testar grátis</strong>, você pode experimentar o módulo por {{ (int) config('plans.module_trial_days', 14) }} dias. O teste vale uma vez por empresa e módulo, mesmo com várias filiais. Cancelar o teste desliga o módulo imediatamente.
                                @if (! config('plans.module_trial_auto_convert', false))
                                    Só há cobrança se você contratar.
                                @else
                                    Ao fim do teste, a cobrança mensal começa automaticamente. Para evitar a cobrança, cancele o teste em Assinatura antes do vencimento.
                                @endif
                            </li>
                            <li>Cada módulo é contratado e cobrado <strong>por filial</strong>: duas filiais com PDV pagam dois módulos PDV</li>
                            <li>Em <strong>Assinatura</strong>, cada módulo mostra as filiais para ativar ou cancelar. Ao ativar, o proporcional até o próximo vencimento é cobrado no cartão</li>
                            <li><strong>Maquininha integrada:</strong> {{ $money(\App\Services\Company\AddonModulePricing::terminalPrice()) }}/mês por maquininha vinculada (exige o PDV na filial)</li>
                            <li>Garçom exige o PDV na mesma filial; o Estoque Geral sai de graça na filial que tem PDV + Nota Fiscal</li>
                            <li>Desativar ou excluir uma filial tira os módulos dela da fatura</li>
                            <li>São cobrados na mesma fatura da assinatura</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Mudar de plano</p>
                        <ul class="list">
                            <li><strong>Primeira assinatura (fim do teste):</strong> cobra a taxa de ativação + primeiro mês pelo cartão. A assinatura recorrente começa no mês seguinte</li>
                            <li><strong>Troca de plano:</strong> cria a assinatura do novo plano, cobra o 1º mês dele na hora pelo cartão e cancela a anterior. Sem nova taxa de ativação. Durante o teste, a troca não cobra nada</li>
                            <li><strong>Cancelamento:</strong> a assinatura para de cobrar e o acesso continua até o fim do período já pago; depois a loja é suspensa, sem apagar os dados. Dá para desfazer antes dessa data</li>
                        </ul>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Pagamento pelo cartão de crédito</p>
                        <ul class="list">
                            <li>Informe número do cartão, validade, CVV, nome do titular e CPF/CNPJ</li>
                            <li>O pagamento é processado de forma segura via Asaas (checkout transparente)</li>
                            <li>É necessário aceitar os termos de uso antes de confirmar</li>
                            <li>Um feedback de sucesso ou erro é exibido imediatamente após o processamento</li>
                        </ul>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('assinatura.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Faturamento e plano" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/assinatura.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Pagamentos e Integrações --}}
        <section id="pagamentos" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-yellow-100 shrink-0">
                        <svg class="size-6 text-yellow-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m-3-2.818.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.725 0-1.45-.22-2.003-.659-1.106-.879-1.106-2.303 0-3.182s2.9-.879 4.006 0l.415.33M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Pagamentos e Integrações</h2>
                        <p class="mt-1 text-sm text-zinc-500">Gateways que movimentam o dinheiro na plataforma</p>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Asaas — cobranças da plataforma</p>
                            <ul class="list">
                                <li>Cria e cobra a taxa de ativação no cadastro de novas empresas</li>
                                <li>Gerencia a assinatura mensal de cada empresa</li>
                                <li>Processa pagamentos de cartão de crédito no checkout transparente</li>
                                <li>Envia notificações de cobrança e confirmações via webhook</li>
                                <li>O Veddi recebe a confirmação automaticamente — sem ação manual</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Vindi — pagamentos dos pedidos</p>
                            <ul class="list">
                                <li>Gera o QR Code e código copia e cola do PIX para cada pedido</li>
                                <li>Processa o pagamento por cartão de crédito do cliente no checkout do chat</li>
                                <li>Gerencia o split, a carteira, o saldo e as transações de cada empresa</li>
                                <li>Saldo e saque são consultados e pedidos no portal da Vindi</li>
                                <li>Confirma o pagamento em tempo real via webhook — o pedido é atualizado automaticamente</li>
                                <li>O PIX de cada pedido expira em 30 minutos</li>
                            </ul>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Fluxo completo de um pagamento de pedido</p>
                        <div class="space-y-2 mt-1">
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">1</span>
                                <p class="text-sm text-zinc-600">O cliente finaliza o pedido e escolhe PIX ou cartão no chat</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">2</span>
                                <p class="text-sm text-zinc-600">O sistema calcula o valor final: subtotal + entrega − desconto do cupom ± taxa do meio de pagamento</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">3</span>
                                <p class="text-sm text-zinc-600">O pedido é criado com status "aguardando pagamento" e o estoque é reservado</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">4</span>
                                <p class="text-sm text-zinc-600">Para PIX: QR Code é gerado pelo Vindi e exibido ao cliente. Para cartão: dados são enviados para o Vindi</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">5</span>
                                <p class="text-sm text-zinc-600">O gateway confirma o pagamento via webhook. O pedido muda para "pago" e a equipe da loja é avisada em tempo real</p>
                            </div>
                            <div class="flex gap-3 items-start">
                                <span class="step-num bg-emerald-600 text-white text-xs">6</span>
                                <p class="text-sm text-zinc-600">O valor líquido entra na carteira da empresa — já descontada a taxa do gateway (Vindi)</p>
                            </div>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Taxas aplicadas por pedido</p>
                        <ul class="list">
                            <li><strong>Taxa do gateway (Vindi):</strong> no PIX, {{ $percent((float) config('payments.vindi_pix_rate')) }} do valor pago; no cartão, 2,91% do valor cobrado, em qualquer bandeira</li>
                            <li><strong>Taxa da plataforma:</strong> nenhuma por pedido; você paga só a mensalidade e os módulos contratados</li>
                            <li><p class="inline"><strong>Repasse líquido:</strong> cada lançamento em <a href="#carteira" class="text-purple-700 underline">Carteira</a> discrimina o valor bruto, as taxas descontadas e o valor líquido creditado</p></li>
                        </ul>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('pagamentos.png') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Pagamentos e integrações" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/pagamentos.png</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        {{-- Usuários e Papéis --}}
        <section id="usuarios" class="scroll-mt-20">
            <div class="section-card">
                <div class="section-head">
                    <div class="p-2.5 rounded-xl bg-rose-100 shrink-0">
                        <svg class="size-6 text-rose-700" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-xl font-bold text-zinc-900">Usuários e Papéis</h2>
                        <div class="flex gap-2 mt-1">
                            <span class="badge bg-purple-100 text-purple-700">company_admin</span>
                        </div>
                    </div>
                </div>
                <div class="mt-5 space-y-3">
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div class="info-box">
                            <p class="sub-title">Tipos de acesso padrão</p>
                            <ul class="list">
                                <li><strong>Administrador:</strong> acesso completo a todas as filiais (abre no Dashboard). Cada login opera uma empresa só; para administrar outra empresa, use um login separado</li>
                                <li><strong>Gerente de filial:</strong> pedidos, relatório, cardápio e estoque da própria filial (abre no Dashboard); vê apenas <strong>Minha filial</strong></li>
                                <li><strong>Caixa:</strong> PDV, pedidos, pausa de produtos e extrato do Estoque Geral; entra direto no PDV</li>
                                <li><strong>Cozinha:</strong> fila de pedidos (preparando, pronto, saiu para entrega), venda direta, pausa de produtos e contagem/perdas no Estoque Geral; entra direto em Pedidos</li>
                                <li><strong>Bar:</strong> fila de pedidos (preparando, pronto), pausa de produtos e contagem/perdas no Estoque Geral; entra direto em Pedidos</li>
                                <li><strong>Entrega:</strong> só a fila de entregas (a caminho e entregue); entra direto em Minhas entregas</li>
                                <li><strong>Contador:</strong> consulta dados fiscais e financeiros conforme as permissões concedidas e os módulos disponíveis</li>
                                <li><strong>Garçom:</strong> só mesas e comandas (módulo Garçom); entra direto em Mesas/Comandas</li>
                            </ul>
                        </div>
                        <div class="info-box">
                            <p class="sub-title">Gerenciar usuários <span class="font-mono text-purple-700 text-xs font-normal">/admin/users</span></p>
                            <ul class="list">
                                <li>Crie um usuário informando nome, e-mail, senha (mínimo 8 caracteres), tipo e, quando for o caso, a filial</li>
                                <li>Vincule um usuário que já existe na plataforma informando o e-mail dele. Atenção: cada login opera uma empresa só. Se a pessoa já usa o Veddi em outra empresa, o login dela pode continuar abrindo a outra; para ela trabalhar na sua, crie um usuário novo com outro e-mail</li>
                                <li>Altere o papel de qualquer usuário da equipe</li>
                                <li>Para gerentes de unidade, defina a qual filial ele pertence</li>
                                <li>Atenção ao excluir: a conta sai da plataforma, inclusive de outras empresas vinculadas</li>
                                <li>Ajuste permissões individuais de cada usuário em <span class="font-mono text-purple-700 text-xs">/admin/users/{id}/permissions</span></li>
                            </ul>
                        </div>
                    </div>
                    <div class="info-box">
                        <p class="sub-title">Papéis personalizados <span class="font-mono text-purple-700 text-xs font-normal">/admin/roles</span></p>
                        <ul class="list">
                            <li>Crie papéis customizados com conjuntos de permissões específicos para sua operação</li>
                            <li>Selecione permissões individuais por grupo (pedidos, cardápio, estoque, financeiro, etc.)</li>
                            <li>Atribua um papel personalizado a qualquer usuário informando o e-mail</li>
                            <li>Ao editar as permissões de um papel, todos os usuários com aquele papel são atualizados automaticamente</li>
                            <li>Tipos do sistema não podem ser editados ou excluídos</li>
                            <li>Ao fazer login, quem tem papel personalizado é direcionado automaticamente para a primeira tela que suas permissões liberam (papéis operacionais nunca abrem o Dashboard)</li>
                            <li>Usuários, Tipos de Usuário, Empresa, Assinatura e Carteira são exclusivos do administrador</li>
                        </ul>
                    </div>
                </div>

                    <div class="doc-media">
                    @php $media = $docMedia('usuarios.mp4') @endphp
                    @if($media)
                        @if($media['type'] === 'video')
                            <video src="{{ $media['url'] }}" controls playsinline muted preload="metadata" class="doc-img"></video>
                        @else
                            <img src="{{ $media['url'] }}" alt="Usuários e papéis" loading="lazy" class="doc-img">
                        @endif
                    @else
                        <div class="doc-img-placeholder">
                            <svg class="size-8 text-zinc-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                            <p class="text-xs text-zinc-400 text-center px-4">Mídia não encontrada — salve em <code class="bg-zinc-100 px-1 rounded">public/images/docs/usuarios.mp4</code></p>
                        </div>
                    @endif
                    </div>
            </div>
        </section>

        @include('docs.problemas')

        {{-- Footer --}}
        <footer class="pt-4 pb-8 text-center text-xs text-zinc-500">
            Veddi &mdash; Documentação &bull; <a href="/" class="max-sm:inline-block max-sm:py-3 hover:text-purple-700 underline decoration-zinc-300 transition-colors">Voltar ao início</a>
        </footer>

    </main>
</div>

{{-- Foto ampliada: <dialog> nativo já fecha no Esc e devolve o foco. --}}
<dialog id="docs-zoom" class="docs-zoom" aria-label="Foto ampliada">
    <form method="dialog">
        <button type="submit" class="docs-zoom-close" aria-label="Fechar">&times;</button>
        <img id="docs-zoom-img" src="data:," alt="">
    </form>
</dialog>

<script>
    const sections = document.querySelectorAll('section[id]');
    const navLinks = document.querySelectorAll('.nav-link[href^="#"]');
    const mobileNav = document.getElementById('mobile-nav');
    const mobileToggle = document.getElementById('mobile-nav-toggle');
    const searchInput = document.getElementById('docs-search');
    const searchClear = document.getElementById('docs-search-clear');
    const searchStatus = document.getElementById('docs-search-status');
    const searchEmpty = document.getElementById('docs-search-empty');

    const setMobileNav = (open) => {
        mobileNav.classList.toggle('hidden', !open);
        mobileToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    mobileToggle.addEventListener('click', () => {
        setMobileNav(mobileNav.classList.contains('hidden'));
    });

    const setActiveNav = (id) => {
        navLinks.forEach(link => {
            const isActive = link.getAttribute('href') === '#' + id;
            link.classList.toggle('active', isActive);
            if (isActive) {
                link.setAttribute('aria-current', 'location');
            } else {
                link.removeAttribute('aria-current');
            }
        });
    };

    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting && !entry.target.classList.contains('hidden')) {
                setActiveNav(entry.target.id);
            }
        });
    }, { rootMargin: '-20% 0px -70% 0px' });

    sections.forEach(section => observer.observe(section));

    // Busca: mostra só as seções que contêm o termo, ignorando acentos.
    const fold = (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const index = Array.from(sections, (section) => [section, fold(section.textContent)]);

    const applySearch = () => {
        const raw = searchInput.value.trim();
        const term = fold(raw);
        let visible = 0;

        index.forEach(([section, text]) => {
            const match = term === '' || text.includes(term);
            section.classList.toggle('hidden', !match);
            visible += match ? 1 : 0;
        });

        searchClear.classList.toggle('hidden', raw === '');
        searchEmpty.classList.toggle('hidden', visible > 0);
        if (raw !== '' && visible > 0) {
            searchStatus.textContent = visible === 1
                ? '1 seção encontrada.'
                : `${visible} seções encontradas.`;
            searchStatus.classList.remove('hidden');
        } else {
            searchStatus.textContent = '';
            searchStatus.classList.add('hidden');
        }
    };

    searchInput.addEventListener('input', applySearch);

    searchClear.addEventListener('click', () => {
        searchInput.value = '';
        applySearch();
        searchInput.focus();
    });

    // Atalho "/" foca a busca; Esc fecha menu móvel ou limpa a busca.
    document.addEventListener('keydown', (event) => {
        if (event.key === '/' && document.activeElement !== searchInput && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) {
            event.preventDefault();
            searchInput.focus();
        } else if (event.key === 'Escape') {
            if (!mobileNav.classList.contains('hidden')) {
                setMobileNav(false);
                mobileToggle.focus();
            } else if (document.activeElement === searchInput && searchInput.value !== '') {
                searchInput.value = '';
                applySearch();
            }
        }
    });

    // Links internos (menu e atalhos rápidos) sempre abrem a seção, mesmo escondida pela busca.
    document.querySelectorAll('a[href^="#"]').forEach(link => link.addEventListener('click', () => {
        if (searchInput.value !== '') {
            searchInput.value = '';
            applySearch();
        }
        setMobileNav(false);
    }));

    document.querySelectorAll('[data-docs-demo]').forEach(demo => {
        demo.addEventListener('toggle', () => {
            if (!demo.open) demo.querySelector('video').pause();
        });
    });

    // Clique (ou Enter/espaço) numa foto abre em tamanho grande.
    const zoom = document.getElementById('docs-zoom');
    const zoomImg = document.getElementById('docs-zoom-img');

    document.querySelectorAll('img.doc-img').forEach(img => {
        img.tabIndex = 0;
        img.setAttribute('role', 'button');
        img.setAttribute('aria-label', img.alt ? `Ampliar imagem: ${img.alt}` : 'Ampliar imagem');
        img.title = 'Clique para ampliar';

        const open = () => {
            zoomImg.src = img.src;
            zoomImg.alt = img.alt;
            zoom.showModal();
        };

        img.addEventListener('click', open);
        img.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                open();
            }
        });
    });

    // Qualquer clique fecha: no fundo, na própria foto ou no botão.
    zoom.addEventListener('click', () => zoom.close());
</script>
</x-layouts::docs>

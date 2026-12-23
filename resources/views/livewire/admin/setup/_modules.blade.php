{{-- Vitrine dos módulos pagos. Nada é contratado aqui: o botão leva à Assinatura, que mostra valor, termos e cartão. --}}
@php
    $price = fn (string $module) => 'R$ '.number_format(\App\Services\Company\AddonModulePricing::price($module), 2, ',', '.').'/mês';

    $modules = [
        'pdv' => [
            'name' => 'PDV (balcão, mesas e comandas)',
            'icon' => 'computer-desktop',
            'active' => $company->pdv_module_enabled,
            'what' => 'Terminal para vender presencialmente: abre e fecha o caixa, lança mesas e comandas e cobra taxa de serviço.',
            'fits' => 'Lojas com balcão ou salão.',
            'example' => 'A mesa 4 pede duas porções e um refrigerante. O caixa lança na comanda e, no fim, fecha a conta em dinheiro, PIX ou cartão.',
            'configure' => 'pdv',
        ],
        'waiter' => [
            'name' => 'Garçom',
            'icon' => 'user',
            'active' => $company->waiter_module_enabled,
            'what' => 'Login para o garçom anotar pedidos nas mesas e comandas, sem acesso ao caixa.',
            'fits' => 'Salão com atendimento na mesa. Exige o módulo PDV.',
            'example' => 'O garçom abre a comanda no celular, ao lado do cliente, sem precisar ir até o balcão.',
            'configure' => 'garcom',
            'needs' => $company->pdv_module_enabled ? null : 'Ative antes o módulo PDV',
        ],
        'fiscal' => [
            'name' => 'Nota fiscal',
            'icon' => 'document-text',
            'active' => $company->fiscal_notes_enabled,
            'what' => 'Emite NFC-e dos pedidos pelo próprio painel.',
            'fits' => 'Quem precisa emitir cupom fiscal. Pede CNPJ, certificado A1 e credenciamento na SEFAZ.',
            'example' => 'O cliente pede o CPF na nota: você emite a NFC-e a partir do pedido e imprime.',
            'configure' => 'fiscal',
        ],
        'kiosk' => [
            'name' => 'Totem de autoatendimento',
            'icon' => 'device-tablet',
            'active' => $company->kiosk_module_enabled,
            'what' => 'O cliente pede e paga sozinho em uma tela e retira com uma senha. Até '.$company->kioskLimit().' totens.',
            'fits' => 'Lojas com fila no balcão. Cartão no totem exige também o módulo PDV (maquininha).',
            'example' => 'Na hora do almoço, o cliente monta o pedido no totem, paga com PIX e espera a senha ser chamada.',
            'configure' => 'totem',
        ],
        'stock' => [
            'name' => 'Controle de estoque geral',
            'icon' => 'archive-box',
            'active' => (bool) $company->stock_module_enabled,
            'included' => $company->hasStockIncludedByBundle(),
            'what' => 'Controle de insumos, embalagens, fichas técnicas, entradas por XML/NF-e, contagem, perdas, lista de compras e CMV.',
            'fits' => 'Quem quer controlar custo real e insumos por pedido. Grátis ao contratar PDV + Nota fiscal.',
            'example' => 'Cada hambúrguer vendido baixa automaticamente o pão, a carne e a embalagem da sua filial.',
            'configure' => 'estoque',
        ],
        'delivery' => [
            'name' => 'Entregas próprias',
            'icon' => 'truck',
            'active' => (bool) $company->delivery_module_enabled,
            'what' => 'Despacho de pedidos prontos em rotas, acompanhamento de entregadores e acerto por turno, entrega ou km.',
            'fits' => 'Lojas com entregadores próprios ou motoboys fixos.',
            'example' => 'Ao sair 3 pedidos da mesma região, você agrupa numa rota e acompanha a entrega pelo app do entregador.',
            'configure' => 'entregas',
        ],
        'finance' => [
            'name' => 'Financeiro',
            'icon' => 'calculator',
            'active' => (bool) $company->finance_module_enabled,
            'what' => 'Contas a pagar e receber, recebíveis automáticos das vendas, conciliação bancária OFX/CSV, fluxo de caixa, DRE e impostos.',
            'fits' => 'Quem quer controlar lucro real, taxas de maquininha/marketplaces e fechar o mês com o contador.',
            'example' => 'Cada venda no Pix, cartão ou iFood vira recebível previsto já descontando a taxa configurada.',
            'configure' => 'financeiro',
        ],
    ];

    // Mesmo corte da Assinatura: só mostra os módulos liberados para esta empresa.
    if (! $company->canUseSupplyStock()) {
        unset($modules['stock']);
    }
    if (! \App\Support\CompanyFeature::enabled('delivery', $company->id)) {
        unset($modules['delivery']);
    }
    if (! $company->canUseFinance()) {
        unset($modules['finance']);
    }
@endphp

<p class="text-sm text-neutral-600 dark:text-neutral-400">
    Todos são opcionais e dá para vender sem nenhum. Eles são cobrados junto com a assinatura. Ao tocar em
    <strong>Ver e contratar</strong> você confere o valor e os termos antes de qualquer cobrança.
    @if ($company->isOnTrial())
        No teste grátis, eles ficam disponíveis depois que você assinar o plano.
    @endif
</p>

<div class="grid gap-4 xl:grid-cols-2">
    @foreach ($modules as $key => $module)
        <article class="flex flex-col gap-3 rounded-xl border bg-white p-5 shadow-sm dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="module-{{ $key }}">
            <div class="flex items-start gap-3">
                <flux:icon :name="$module['icon']" class="size-6 shrink-0 text-purple-600 dark:text-purple-300" />
                <div class="min-w-0 flex-1">
                    <h3 id="module-{{ $key }}" class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $module['name'] }}</h3>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        @if ($module['included'] ?? false)
                            Grátis (incluso com PDV + Nota fiscal)
                        @elseif ($key === 'stock')
                            {{ $price($key) }} · grátis com PDV + Nota fiscal
                        @else
                            {{ $price($key) }}
                        @endif
                    </p>
                </div>
                @if ($module['active'])
                    <span class="rounded-full bg-green-100 px-2.5 py-1 text-xs font-semibold text-green-700 dark:bg-green-900/40 dark:text-green-400">{{ ($module['included'] ?? false) ? 'Incluso' : 'Ativo' }}</span>
                @endif
            </div>

            <p class="text-sm text-neutral-700 dark:text-neutral-300">{{ $module['what'] }}</p>
            <p class="text-sm text-neutral-500 dark:text-neutral-400"><strong class="font-semibold">Para quem:</strong> {{ $module['fits'] }}</p>
            <p class="rounded-lg bg-neutral-100 px-3 py-2 text-sm text-neutral-700 dark:bg-zinc-700/60 dark:text-neutral-200"><strong class="font-semibold">Exemplo:</strong> {{ $module['example'] }}</p>

            <div class="mt-auto pt-1">
                @if ($module['active'])
                    @if (isset($steps[$module['configure']]))
                        <flux:button icon-trailing="arrow-right" :href="$this->stepUrl($module['configure'])">Configurar</flux:button>
                    @endif
                @elseif ($module['needs'] ?? null)
                    <p class="text-sm italic text-neutral-500 dark:text-neutral-400">{{ $module['needs'] }}</p>
                @elseif (($module['included'] ?? false) && ! $module['active'])
                    <flux:button icon-trailing="arrow-right" :href="route('admin.billing', array_filter(['origem' => 'guia', 'volta' => $step === 'pronto' ? 'pronto' : null])).'#modulo-'.$key">Ativar grátis</flux:button>
                @else
                    <flux:button icon-trailing="arrow-right" :href="route('admin.billing', array_filter(['origem' => 'guia', 'volta' => $step === 'pronto' ? 'pronto' : null])).'#modulo-'.$key">Ver e contratar</flux:button>
                @endif
            </div>
        </article>
    @endforeach
</div>

<x-admin.form-card :title="'Pedidos do '.\App\Support\Marketplaces::label($company)">
    <p class="text-sm text-neutral-600 dark:text-neutral-400">
        Os pedidos do marketplace chegam no mesmo painel. Incluso em todos os planos, sem mensalidade própria.
    </p>
    <flux:button icon-trailing="arrow-right" :href="$this->stepUrl('integracoes')">Configurar</flux:button>
</x-admin.form-card>

<x-admin.form-card title="Já incluso, sem custo extra">
    <dl class="space-y-3 text-sm">
        @foreach ([
            ['Cupons', route('admin.coupons.index', ['origem' => 'guia', 'passo' => $step]), 'Desconto em % ou valor, entrega grátis ou produto grátis. Exemplo: BEMVINDO10 com 10% de desconto.'],
            ['Estoque por produto (revenda)', route($company->canUseSupplyStock() && $company->stock_module_enabled ? 'admin.stock.products' : 'admin.stock.index', ['origem' => 'guia', 'passo' => $step]), 'Ligue "Controlar estoque" no produto. Exemplo: restam 20 coxinhas na filial, o sistema não vende a 21ª.'],
            ['Relatórios', route('admin.orders.report', ['origem' => 'guia', 'passo' => $step]), 'Vendas por período, com exportação. Exemplo: quanto entrou na sexta à noite.'],
        ] as [$name, $href, $text])
            <div>
                <dt><a href="{{ $href }}" class="font-semibold text-purple-700 hover:underline dark:text-purple-300">{{ $name }}</a></dt>
                <dd class="text-neutral-600 dark:text-neutral-400">{{ $text }}</dd>
            </div>
        @endforeach
    </dl>
</x-admin.form-card>

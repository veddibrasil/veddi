<div class="w-full space-y-6"
     x-init="
         $watch(() => $wire.confirmingPlanChange, val => val ? $flux.modal('confirm-plan-change').show() : $flux.modal('confirm-plan-change').close());
         $watch(() => $wire.cardSuccess, val => { if (val) setTimeout(() => window.location.reload(), 2000); });
         $watch(() => $wire.confirmingModuleActivation, val => val ? $flux.modal('confirm-module-activation').show() : $flux.modal('confirm-module-activation').close());
         $watch(() => $wire.confirmingModuleCancellation, val => val ? $flux.modal('confirm-module-cancellation').show() : $flux.modal('confirm-module-cancellation').close());
     "
     x-on:open-plan-card-modal.window="$flux.modal('plan-change-card').show()"
     x-on:open-module-card-modal.window="$flux.modal('module-card').show()"
     x-on:open-card-update-modal.window="$flux.modal('subscription-card-update').show()">

@php
    $modules = [
        'pdv' => ['icon' => 'computer-desktop', 'description' => 'Terminal de venda presencial, disponível para qualquer plano.', 'cancel' => 'O acesso ao terminal será removido (o módulo Garçom, que depende dele, sai junto).', 'next' => route('admin.setup', ['passo' => 'pdv']), 'next_label' => 'Configurar agora', 'open' => null, 'open_label' => null],
        'fiscal' => ['icon' => 'document-text', 'description' => 'Emissão de NFC-e para os pedidos via Focus NFe.', 'cancel' => 'A emissão de NFC-e será desabilitada.', 'next' => route('admin.setup', ['passo' => 'fiscal']), 'next_label' => 'Configurar agora', 'open' => route('admin.fiscal.config'), 'open_label' => 'Configurar'],
        'waiter' => ['icon' => 'user', 'description' => 'Acesso de garçom às mesas/comandas do PDV, sem operar caixa. Requer o módulo PDV na mesma filial.', 'cancel' => 'O acesso de garçom às mesas/comandas será removido.', 'next' => route('admin.setup', ['passo' => 'garcom']), 'next_label' => 'Configurar agora', 'open' => null, 'open_label' => null],
        'kiosk' => ['icon' => 'device-tablet', 'description' => 'Totens de autoatendimento: o cliente pede e paga sozinho (Pix, cartão ou no caixa) e retira com uma senha. Até '.app('current.company')->kioskLimit().' totens por filial. Cartão no totem usa a maquininha, junto com o módulo PDV.', 'cancel' => 'Os totens desta filial serão desativados.', 'next' => route('admin.setup', ['passo' => 'totem']), 'next_label' => 'Configurar agora', 'open' => null, 'open_label' => null],
        'stock' => ['icon' => 'archive-box', 'description' => 'Controle de insumos, fichas técnicas, entradas por XML/NF-e, contagem, perdas, lista de compras e CMV. Grátis na filial com PDV + Nota Fiscal.', 'cancel' => 'O consumo automático de insumos será pausado e o histórico permanece salvo.', 'next' => route('admin.setup', ['passo' => 'estoque']), 'next_label' => 'Configurar agora', 'open' => route('admin.stock.index'), 'open_label' => 'Abrir estoque'],
    ];
    if (\App\Support\CompanyFeature::enabled('delivery',app('current.company')->id)) {
        $modules['delivery'] = ['icon'=>'truck','description'=>'Despacho, rotas e acerto dos entregadores próprios.', 'cancel'=>'O despacho e o app dos entregadores ficam indisponíveis.', 'next'=>route('admin.delivery.dispatch'),'next_label'=>'Abrir despacho','open'=>route('admin.delivery.dispatch'),'open_label'=>'Abrir despacho'];
    }
    if (app('current.company')->canUseFinance()) {
        $modules['finance'] = ['icon' => 'calculator', 'description' => 'Contas a pagar e receber, recebíveis de Pix, cartão, maquininha e marketplaces, conciliação bancária (OFX/CSV), fluxo de caixa, DRE, estimativa de impostos e pacote do contador.', 'cancel' => 'O financeiro deixa de receber lançamentos automáticos; o histórico permanece salvo.', 'next' => route('admin.finance.dashboard'), 'next_label' => 'Abrir financeiro', 'open' => route('admin.finance.dashboard'), 'open_label' => 'Abrir financeiro'];
    }
    foreach ($modules as $key => $info) {
        $modules[$key]['label'] = \App\Services\Company\AddonModulePricing::MODULES[$key]['label'];
        $modules[$key]['price'] = \App\Services\Company\AddonModulePricing::price($key);
    }
    $selected = $selectedModule ? $modules[$selectedModule] : null;
    $selectedBranch = collect($moduleBranches)->firstWhere('id', $selectedBranchId);
    $selectedBranchName = $selectedBranch['name'] ?? '';
    $hasModules = collect($moduleBranches)->contains(fn (array $branch) => array_intersect($branch['modules'], ['active', 'complimentary', 'included', 'trial']) !== []);
@endphp

    <x-admin.page-header title="Assinatura" description="Seu plano, os módulos contratados e o cartão da cobrança." />

    <x-admin.flash-error />
    <x-admin.flash-status />

    @if ($fromSetup)
        {{-- Fixo: o link do guia rola direto até o módulo e o botão de volta sairia da tela. --}}
        <div class="sticky top-16 z-20 shadow-md flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-white p-4 dark:bg-zinc-800 dark:border-zinc-700">
            <p class="text-sm text-neutral-600 dark:text-neutral-300">Você veio dos primeiros passos. Ative o módulo abaixo, se quiser, e volte para o guia.</p>
            <flux:button icon="arrow-left" :href="route('admin.setup', ['passo' => $setupReturn])">Voltar aos primeiros passos</flux:button>
        </div>
    @endif

    {{-- Plano Atual --}}
    <div class="bg-white border rounded-xl shadow-sm p-6 space-y-5 dark:bg-zinc-800 dark:border-zinc-700">
        <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Plano Atual</h2>

        <div class="flex flex-wrap items-center gap-3">
            {{-- Badge do plano --}}
            @if($plan === 'veddi')
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300">
                    <flux:icon.building-storefront class="size-4" aria-hidden="true" /> VEDDI
                </span>
            @elseif($plan === 'pro')
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">
                    <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 20 20"><path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg>
                    PRO
                </span>
            @elseif($plan === 'essencial')
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300">
                    <flux:icon.cube class="size-4" aria-hidden="true" /> Essencial
                </span>
            @endif

            {{-- Badge do status --}}
            @if($status === 'ACTIVE')
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-400">
                    <span class="w-1.5 h-1.5 rounded-full bg-green-500"></span>
                    Ativa
                </span>
            @elseif($status === 'PENDING_PAYMENT')
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-yellow-100 text-yellow-700 dark:bg-yellow-900/40 dark:text-yellow-400">
                    <span class="w-1.5 h-1.5 rounded-full bg-yellow-500"></span>
                    Aguardando pagamento
                </span>
            @elseif($status === 'OVERDUE')
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-orange-100 text-orange-700 dark:bg-orange-900/40 dark:text-orange-400">
                    <span class="w-1.5 h-1.5 rounded-full bg-orange-500"></span>
                    Em atraso
                </span>
            @elseif($status === 'BLOCKED')
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-400">
                    <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span>
                    Bloqueada
                </span>
            @elseif($status === 'CANCELLED')
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-neutral-200 text-neutral-700 dark:bg-zinc-700 dark:text-neutral-300">
                    <span class="w-1.5 h-1.5 rounded-full bg-neutral-500"></span>
                    Cancelada
                </span>
            @endif
        </div>

        @if($migrationRequestedAt)
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between bg-orange-50 border border-orange-200 rounded-lg px-4 py-3 text-sm text-orange-800 dark:bg-orange-900/20 dark:border-orange-700/50 dark:text-orange-300">
                <span>Falta confirmar o cartão para concluir a mudança para o plano VEDDI (pedido em {{ $migrationRequestedAt }}). Até lá o valor atual continua.</span>
                <flux:button size="sm" variant="primary" wire:click="openPlanMigration" class="shrink-0">Confirmar cartão</flux:button>
            </div>
        @endif

        @if($trialDaysLeft > 0)
            <div class="bg-purple-50 border border-purple-200 rounded-lg px-4 py-3 text-sm text-purple-900 dark:bg-purple-900/20 dark:border-purple-700/50 dark:text-purple-200">
                Teste grátis: {{ $trialDaysLeft === 1 ? 'falta 1 dia' : "faltam {$trialDaysLeft} dias" }}. Assine abaixo para não interromper a loja. Módulos adicionais são liberados depois da assinatura.
            </div>
        @endif

        @if($cancelsAt)
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between bg-yellow-50 border border-yellow-200 rounded-lg px-4 py-3 text-sm text-yellow-800 dark:bg-yellow-900/20 dark:border-yellow-700/50 dark:text-yellow-300">
                <span>Assinatura cancelada. Seu acesso continua até <strong>{{ $cancelsAt }}</strong>.</span>
                <flux:button size="sm" wire:click="resumeSubscription" wire:loading.attr="disabled" class="shrink-0">Desfazer cancelamento</flux:button>
            </div>
        @endif

        @if($status === 'CANCELLED')
            <div class="bg-neutral-50 border border-neutral-200 rounded-lg px-4 py-3 text-sm text-neutral-700 dark:bg-zinc-700/50 dark:border-zinc-600 dark:text-neutral-200">
                Sua assinatura terminou e a loja está suspensa. Seus dados continuam salvos: assine de novo abaixo, sem taxa de ativação.
            </div>
        @endif

        @if($status === 'PENDING_PAYMENT')
            <div class="bg-yellow-50 border border-yellow-200 rounded-lg px-4 py-3 text-sm text-yellow-800 dark:bg-yellow-900/20 dark:border-yellow-700/50 dark:text-yellow-300">
                @if($awaitingActivation && $activationInvoiceUrl)
                    Sua taxa de ativação está pendente. <a href="{{ $activationInvoiceUrl }}" target="_blank" rel="noopener" class="font-semibold hover:underline">Abrir a cobrança →</a>. A conta é ativada assim que o pagamento for confirmado.
                @elseif($awaitingActivation)
                    Sua loja está suspensa até o primeiro pagamento. Pague abaixo com cartão de crédito.
                @else
                    Sua assinatura mensal está pendente de pagamento. Pague a cobrança em aberto em "Cobranças Recentes" para reativar a conta.
                @endif
            </div>
        @endif

        @if($status === 'OVERDUE')
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between bg-orange-50 border border-orange-200 rounded-lg px-4 py-3 text-sm text-orange-800 dark:bg-orange-900/20 dark:border-orange-700/50 dark:text-orange-300">
                <span>
                    Sua mensalidade está vencida.
                    @if($subscriptionOnCard)
                        Atualize o cartão para pagar agora e evitar o bloqueio — as próximas mensalidades passam a ser cobradas nele automaticamente.
                    @else
                        Pague a cobrança em aberto em "Cobranças recentes" para evitar o bloqueio.
                    @endif
                </span>
                @if($subscriptionOnCard)
                    <flux:button size="sm" variant="primary" wire:click="openCardUpdate" class="shrink-0">Atualizar cartão e pagar</flux:button>
                @endif
            </div>
        @endif

        @if($status === 'BLOCKED')
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between bg-red-50 border border-red-200 rounded-lg px-4 py-3 text-sm text-red-800 dark:bg-red-900/20 dark:border-red-700/50 dark:text-red-300">
                <span>Sua conta está bloqueada por falta de pagamento. Efetue o pagamento da cobrança em aberto para reativar o acesso.</span>
                @if($subscriptionOnCard)
                    <flux:button size="sm" variant="primary" wire:click="openCardUpdate" class="shrink-0">Atualizar cartão e pagar</flux:button>
                @endif
            </div>
        @endif

        @if($setupFeePaidAt && $asaasSubscriptionId)
            <p class="text-xs text-neutral-600 dark:text-neutral-400">Taxa de ativação paga em {{ $setupFeePaidAt }}</p>
        @endif

        @if($asaasSubscriptionId && $amount)
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-1">
                <div class="space-y-0.5">
                    <p class="text-xs text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Valor mensal</p>
                    <p class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">
                        R$ {{ number_format($amount, 2, ',', '.') }}
                    </p>
                </div>
                @if($nextDueDate)
                    <div class="space-y-0.5">
                        <p class="text-xs text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Próximo vencimento</p>
                        <p class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">{{ $nextDueDate }}</p>
                    </div>
                @endif
                @if($lastPaymentAt)
                    <div class="space-y-0.5">
                        <p class="text-xs text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Último pagamento</p>
                        <p class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">{{ $lastPaymentAt }}</p>
                    </div>
                @endif
            </div>
        @endif

        @if($subscriptionOnCard)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 dark:border-zinc-700 px-4 py-3">
                <div>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400 uppercase tracking-wide">Forma de pagamento</p>
                    <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">Cartão de crédito{{ $savedCardLabel ? ' — '.$savedCardLabel : '' }}</p>
                </div>
                <flux:button size="sm" wire:click="openCardUpdate">Atualizar cartão</flux:button>
            </div>
        @endif

        @if(! $asaasSubscriptionId && $status === 'ACTIVE' && ! $awaitingActivation && ! $cancelsAt)
            <p class="text-sm text-neutral-500 dark:text-neutral-400">
                A assinatura está sendo gerada. Aguarde alguns instantes e recarregue a página.
            </p>
        @endif

        @if($asaasSubscriptionId && $status === 'ACTIVE' && ! $awaitingActivation && ! $cancelsAt)
            <div class="pt-1 border-t dark:border-zinc-700">
                <button wire:click="cancelSubscription"
                        wire:confirm="Cancelar a assinatura? A loja continua no ar até o fim do período já pago e depois é suspensa. Seus dados ficam salvos."
                        wire:loading.attr="disabled"
                        class="tap text-sm text-neutral-600 hover:text-red-500 dark:text-neutral-400 dark:hover:text-red-400 transition-colors">
                    Cancelar assinatura
                </button>
            </div>
        @endif
    </div>

    @if ($awaitingActivation && ! $activationInvoiceUrl)
        <livewire:admin.settings.activation-payment />
    @endif

    {{-- Sem assinar não há o que contratar. Quem veio do plano Grátis com módulos ainda pode desligá-los. --}}
    @unless ($awaitingActivation && ! $hasModules)
    <div class="space-y-1">
        <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Módulos por filial</h2>
        <p class="text-sm text-neutral-500 dark:text-neutral-400">
            Cada módulo é contratado e cobrado por filial, na mesma fatura do plano.
            Mensalidade total: <strong>R$ {{ number_format($combinedMonthlyAmount, 2, ',', '.') }}/mês</strong>.
        </p>
    </div>

    @foreach($modules as $key => $info)
        @continue($key === 'stock' && ! $canUseSupplyStock)
        <div id="modulo-{{ $key }}" wire:key="modulo-{{ $key }}" class="scroll-mt-20 bg-white border rounded-xl shadow-sm p-6 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
            <div class="flex items-start justify-between flex-wrap gap-4">
                <div class="space-y-1 min-w-0 flex-1 max-sm:basis-full">
                    <h3 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">
                        <flux:icon :name="$info['icon']" class="mr-1 inline size-4 align-text-bottom" aria-hidden="true" /> {{ $info['label'] }}
                    </h3>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $info['description'] }}</p>
                </div>
                <div class="text-right">
                    <span class="text-xl font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($info['price'], 2, ',', '.') }}</span>
                    <span class="text-sm text-neutral-500 dark:text-neutral-400">/mês por filial</span>
                </div>
            </div>

            <ul class="divide-y divide-zinc-100 dark:divide-zinc-700">
                @forelse($moduleBranches as $branch)
                    @php
                        $state = $branch['modules'][$key];
                        $trialMeta = $branch['trials'][$key] ?? ['ends_at' => null, 'can_trial' => false];
                    @endphp
                    <li wire:key="modulo-{{ $key }}-{{ $branch['id'] }}" class="flex items-center justify-between flex-wrap gap-3 py-3">
                        <span class="text-sm font-medium text-neutral-700 dark:text-neutral-200">{{ $branch['name'] }}</span>
                        <div class="flex items-center flex-wrap gap-3">
                            @if($state === 'trial')
                                @php $daysLeft = $trialMeta['days_left'] ?? null; @endphp
                                <span class="inline-flex flex-col rounded-2xl px-3 py-1 text-sm font-semibold bg-brand-100 text-brand-700 dark:bg-brand-900/40 dark:text-brand-300">
                                    <span>Teste grátis até {{ $trialMeta['ends_at'] }}@if($daysLeft !== null) · {{ $daysLeft <= 1 ? 'último dia' : "faltam {$daysLeft} dias" }}@endif</span>
                                    <span class="text-xs font-normal">Sem cobrança. Depois do teste, R$ {{ number_format($info['price'], 2, ',', '.') }}/mês só se você contratar.</span>
                                </span>
                                @if($info['open'])
                                    <a href="{{ $info['open'] }}" wire:navigate class="tap text-sm text-[#7A00A3] hover:underline dark:text-purple-300">{{ $info['open_label'] }}</a>
                                @endif
                                <button type="button" wire:click="cancelModuleTrial('{{ $key }}', {{ $branch['id'] }})"
                                        wire:confirm="Cancelar o teste grátis? O módulo é desligado agora e este teste não pode ser repetido nesta empresa."
                                        class="tap text-sm text-neutral-600 hover:text-red-500 dark:text-neutral-400 dark:hover:text-red-400 transition-colors">
                                    Cancelar teste
                                </button>
                            @elseif(in_array($state, ['active', 'complimentary', 'included'], true))
                                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-sm font-semibold bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-400">
                                    <span class="w-1.5 h-1.5 rounded-full bg-green-500" aria-hidden="true"></span>
                                    {{ ['active' => 'Ativo', 'complimentary' => 'Ativo · Cortesia', 'included' => 'Ativo · Incluso (PDV + Fiscal)'][$state] }}
                                </span>
                                @if($info['open'])
                                    <a href="{{ $info['open'] }}" wire:navigate class="tap text-sm text-[#7A00A3] hover:underline dark:text-purple-300">{{ $info['open_label'] }}</a>
                                @endif
                                @if($state !== 'included')
                                    <button type="button" wire:click="confirmModuleCancellation('{{ $key }}', {{ $branch['id'] }})"
                                            class="tap text-sm text-neutral-600 hover:text-red-500 dark:text-neutral-400 dark:hover:text-red-400 transition-colors">
                                        Cancelar módulo
                                    </button>
                                @endif
                            @elseif($state === 'needs_pdv')
                                <span class="text-sm text-neutral-500 dark:text-neutral-400">Requer o módulo PDV nesta filial</span>
                            @else
                                @if($state === 'included_off')
                                    <span class="text-sm font-semibold text-emerald-700 dark:text-emerald-400">Grátis com PDV + Fiscal</span>
                                @elseif($trialMeta['can_trial'])
                                    <flux:button size="sm" variant="ghost"
                                                 wire:click="startModuleTrial('{{ $key }}', {{ $branch['id'] }})"
                                                 wire:loading.attr="disabled">
                                        Testar grátis por {{ (int) config('plans.module_trial_days', 14) }} dias
                                    </flux:button>
                                @endif
                                <flux:button size="sm" variant="primary"
                                             wire:click="confirmModuleActivation('{{ $key }}', {{ $branch['id'] }})"
                                             wire:loading.attr="disabled" wire:target="confirmModuleActivation('{{ $key }}', {{ $branch['id'] }})">
                                    {{ $state === 'included_off' ? 'Ativar gratuitamente' : 'Ativar módulo' }}
                                </flux:button>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="py-3 text-sm text-neutral-500 dark:text-neutral-400">Cadastre uma filial ativa para contratar módulos.</li>
                @endforelse
            </ul>
        </div>
    @endforeach

    @php
        $terminalPrice = \App\Services\Company\AddonModulePricing::terminalPrice();
        $terminalBranches = collect($moduleBranches)->filter(fn (array $branch) => $branch['terminals'] > 0 || in_array($branch['modules']['pdv'], ['active', 'complimentary'], true));
    @endphp
    @if($terminalBranches->isNotEmpty())
        <div id="maquininhas" class="scroll-mt-20 bg-white border rounded-xl shadow-sm p-6 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
            <div class="flex items-start justify-between flex-wrap gap-4">
                <div class="space-y-1 min-w-0 flex-1">
                    <h3 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">
                        <flux:icon name="credit-card" class="mr-1 inline size-4 align-text-bottom" aria-hidden="true" /> Maquininhas integradas
                    </h3>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Cobradas por unidade vinculada, na mesma fatura do plano. Vincule ou inative na tela de cada filial.</p>
                </div>
                <div class="text-right">
                    <span class="text-xl font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($terminalPrice, 2, ',', '.') }}</span>
                    <span class="text-sm text-neutral-500 dark:text-neutral-400">/mês por maquininha</span>
                </div>
            </div>

            <ul class="divide-y divide-zinc-100 dark:divide-zinc-700">
                @foreach($terminalBranches as $branch)
                    <li wire:key="maquininhas-{{ $branch['id'] }}" class="flex items-center justify-between flex-wrap gap-3 py-3">
                        <span class="text-sm font-medium text-neutral-700 dark:text-neutral-200">{{ $branch['name'] }}</span>
                        <div class="flex items-center flex-wrap gap-3 text-sm text-neutral-600 dark:text-neutral-400">
                            <span>
                                {{ $branch['terminals'] }} {{ $branch['terminals'] === 1 ? 'vinculada' : 'vinculadas' }}
                                · R$ {{ number_format($branch['billed_terminals'] * $terminalPrice, 2, ',', '.') }}/mês
                                @if($branch['terminals'] > $branch['billed_terminals'])
                                    ({{ $branch['terminals'] - $branch['billed_terminals'] }} sem cobrança)
                                @endif
                            </span>
                            <a href="{{ route('admin.branches.card-terminals', $branch['id']) }}" wire:navigate class="tap text-[#7A00A3] hover:underline dark:text-purple-300">Gerenciar</a>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
    @endunless

    {{-- Upgrade cards (shown when not on the target plan) --}}
    @php
        // Só o plano à venda: quem está num plano antigo pode migrar quando quiser.
        $veddi = \App\Enums\Plan::Veddi;
        $upgradePlans = [
            $veddi->value => ['label' => $veddi->label(), 'price' => $veddi->monthlyPrice(), 'icon' => '🚀', 'features' => ['Pedidos ilimitados', 'Zero taxas por pedido', $veddi->branchesLabel(), $veddi->extraBranchLabel()]],
        ];
        $marketplaces = \App\Support\Marketplaces::label(app('current.company'));
        foreach (array_keys($upgradePlans) as $key) {
            $upgradePlans[$key]['features'][] = 'Pedidos do '.$marketplaces.' no painel';
        }
        $availableUpgrades = $cancelsAt || $canMigrate ? collect() : collect($upgradePlans)->filter(fn($p, $key) => $key !== $plan);
    @endphp

    @if($canMigrate)
        <div class="bg-white border rounded-xl shadow-sm p-6 dark:bg-zinc-800 dark:border-zinc-700">
            <div class="flex items-center justify-between flex-wrap gap-4">
                <div class="space-y-1 min-w-0 flex-1">
                    <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Mudar para o VEDDI</h2>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        R$ {{ number_format($veddi->monthlyPrice(), 2, ',', '.') }}/mês · {{ $veddi->branchesLabel() }} · {{ $veddi->extraBranchLabel() }}. Escolha os módulos de cada filial; nada é cobrado hoje.
                    </p>
                </div>
                <flux:button variant="primary" wire:click="openPlanMigration" wire:loading.attr="disabled" wire:target="openPlanMigration">Montar meu plano</flux:button>
            </div>
        </div>
    @endif

    @foreach($availableUpgrades as $planKey => $planData)
        <div class="bg-white border rounded-xl shadow-sm p-6 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
            <div class="flex items-center justify-between flex-wrap gap-4">
                <div class="space-y-1">
                    <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">
                        {{ $planData['icon'] }} Plano {{ $planData['label'] }}
                    </h2>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        @foreach($planData['features'] as $feature)
                            {{ $feature }}@if(!$loop->last) · @endif
                        @endforeach
                    </p>
                </div>
                <div class="flex items-center gap-4">
                    <div class="text-right">
                        <span class="text-xl font-bold text-neutral-800 dark:text-neutral-100">
                            R$ {{ number_format($planData['price'], 2, ',', '.') }}
                        </span>
                        <span class="text-sm text-neutral-500 dark:text-neutral-400">/mês</span>
                    </div>
                    <button wire:click="confirmChangePlan('{{ $planKey }}')"
                            class="inline-flex items-center gap-1.5 bg-[#7A00A3] text-white text-sm font-medium px-4 py-2 rounded-lg hover:bg-[#5c0079] transition-colors">
                        Trocar plano
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-1 border-t dark:border-zinc-700">
                @foreach($planData['features'] as $feature)
                    <div class="flex items-center gap-2 text-sm text-neutral-600 dark:text-neutral-400">
                        <svg class="w-4 h-4 text-green-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                        {{ $feature }}
                    </div>
                @endforeach
            </div>
        </div>
    @endforeach

    {{-- Cobranças Recentes --}}
    @if($asaasSubscriptionId)
        <div class="bg-white border rounded-xl shadow-sm p-6 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
            <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Cobranças Recentes</h2>

            @if(count($payments) > 0)
                <div class="overflow-x-auto">
                    <table class="table-stack w-full text-sm">
                        <thead>
                            <tr class="border-b dark:border-zinc-700">
                                <th class="text-left py-2 pr-4 font-medium text-neutral-500 dark:text-neutral-400">Vencimento</th>
                                <th class="text-left py-2 pr-4 font-medium text-neutral-500 dark:text-neutral-400">Valor</th>
                                <th class="text-left py-2 pr-4 font-medium text-neutral-500 dark:text-neutral-400">Status</th>
                                <th class="text-left py-2 font-medium text-neutral-500 dark:text-neutral-400">Ação</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y dark:divide-zinc-700">
                            @foreach($payments as $payment)
                                <tr>
                                    <td data-label="Vencimento" class="py-3 pr-4 text-neutral-700 dark:text-neutral-300">
                                        {{ \Carbon\Carbon::parse($payment['dueDate'])->format('d/m/Y') }}
                                    </td>
                                    <td data-label="Valor" class="py-3 pr-4 text-neutral-700 dark:text-neutral-300">
                                        R$ {{ number_format($payment['value'], 2, ',', '.') }}
                                    </td>
                                    <td data-label="Status" class="py-3 pr-4">
                                        @php
                                            $statusMap = [
                                                'PENDING'   => ['label' => 'Pendente',   'class' => 'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/40 dark:text-yellow-400'],
                                                'CONFIRMED' => ['label' => 'Confirmado', 'class' => 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-400'],
                                                'RECEIVED'  => ['label' => 'Recebido',   'class' => 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-400'],
                                                'OVERDUE'   => ['label' => 'Vencido',    'class' => 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-400'],
                                            ];
                                            $s = $statusMap[$payment['status']] ?? ['label' => $payment['status'], 'class' => 'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300'];
                                            // Mensalidade futura no cartão cai sozinha: "Pendente / Pagar" parecia dívida.
                                            $scheduled = $subscriptionOnCard && $payment['status'] === 'PENDING'
                                                && \Carbon\Carbon::parse($payment['dueDate'])->isAfter(today());
                                            if ($scheduled) {
                                                $s = ['label' => 'Agendada', 'class' => 'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300'];
                                            }
                                        @endphp
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $s['class'] }}">
                                            {{ $s['label'] }}
                                        </span>
                                    </td>
                                    <td data-label="Ação" class="py-3">
                                        @if($scheduled)
                                            <span class="text-xs text-neutral-600 dark:text-neutral-400">Cobrança automática no cartão</span>
                                        @elseif(in_array($payment['status'], ['PENDING', 'OVERDUE']) && !empty($payment['invoiceUrl']))
                                            <a href="{{ $payment['invoiceUrl'] }}" target="_blank" rel="noopener"
                                               class="text-xs font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300 hover:underline underline-offset-2">
                                                Pagar
                                            </a>
                                        @else
                                            <span class="text-xs text-neutral-600 dark:text-neutral-400">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhuma cobrança encontrada ainda.</p>
            @endif
        </div>
    @endif

    {{-- Modal de troca do cartão da assinatura (paga as faturas vencidas com o cartão novo) --}}
    <flux:modal name="subscription-card-update" class="max-w-lg">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Atualizar cartão da assinatura</flux:heading>
                <flux:subheading class="mt-1">As próximas mensalidades serão cobradas neste cartão automaticamente.</flux:subheading>
            </div>

            @if($cardUpdateSuccess)
                <div class="flex flex-col items-center gap-3 py-6 text-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-green-100 dark:bg-green-900/30">
                        <svg class="h-7 w-7 text-green-600 dark:text-green-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                        </svg>
                    </div>
                    <p class="text-sm text-neutral-700 dark:text-neutral-300">{{ $cardUpdateMessage }}</p>
                    <flux:button variant="primary" x-on:click="window.location.reload()">Fechar</flux:button>
                </div>
            @else
                @if($cardUpdateOverdueCount > 0)
                    <div class="rounded-xl border border-orange-200 bg-orange-50 dark:bg-orange-900/20 dark:border-orange-700/50 p-4 text-sm text-orange-800 dark:text-orange-300">
                        {{ $cardUpdateOverdueCount === 1 ? 'Há 1 fatura vencida' : "Há {$cardUpdateOverdueCount} faturas vencidas" }}.
                        Ao confirmar, <strong>R$ {{ number_format($cardUpdateOverdueTotal, 2, ',', '.') }}</strong> serão cobrados agora neste cartão.
                    </div>
                @elseif($cardUpdateOverdueTotal === null)
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">Se houver fatura vencida, ela será cobrada agora neste cartão.</p>
                @else
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">Nada será cobrado agora: o cartão só passa a valer para as próximas mensalidades.</p>
                @endif

                @if($cardUpdateError)
                    <div class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-700/50 p-4 text-sm text-red-700 dark:text-red-400">
                        <svg class="h-5 w-5 shrink-0 mt-0.5 text-red-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                        </svg>
                        <span>{{ $cardUpdateError }}</span>
                    </div>
                @endif

                @include('livewire.admin.settings._credit-card-fields')

                <button
                    wire:click="updateSubscriptionCard"
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-75 cursor-not-allowed"
                    @if($cardUpdateProcessing) disabled @endif
                    class="w-full flex items-center justify-center gap-2 rounded-xl px-6 py-3 text-sm font-bold text-white shadow-sm transition-all duration-200 disabled:opacity-75"
                    style="background: linear-gradient(135deg, #5c0079, #7A00A3);"
                >
                    <span wire:loading.remove wire:target="updateSubscriptionCard">
                        @if($cardUpdateOverdueCount > 0)
                            Pagar R$ {{ number_format($cardUpdateOverdueTotal, 2, ',', '.') }} e salvar cartão
                        @else
                            Salvar cartão
                        @endif
                    </span>
                    <span wire:loading wire:target="updateSubscriptionCard" class="flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                        </svg>
                        Processando...
                    </span>
                </button>

                <p class="text-center text-xs text-neutral-600 dark:text-neutral-400">Pagamento processado com segurança via Asaas</p>
            @endif
        </div>
    </flux:modal>

    {{-- Modal de cartão de crédito para troca de plano --}}
    <flux:modal name="plan-change-card" class="max-w-lg">
        <div
            x-data="{
                maskCardNumber(e) {
                    let v = e.target.value.replace(/\D/g, '').substring(0, 16);
                    v = v.replace(/(\d{4})(?=\d)/g, '$1 ');
                    e.target.value = v;
                    $wire.set('cardNumber', v);
                },
                maskExpiry(e) {
                    let v = e.target.value.replace(/\D/g, '').substring(0, 4);
                    if (v.length >= 3) v = v.substring(0, 2) + '/' + v.substring(2);
                    e.target.value = v;
                    $wire.set('cardExpiry', v);
                },
                maskCvv(e) {
                    let v = e.target.value.replace(/\D/g, '').substring(0, 4);
                    e.target.value = v;
                    $wire.set('cardCvv', v);
                },
                maskCpfCnpj(e) {
                    let v = e.target.value.replace(/\D/g, '');
                    if (v.length <= 11) {
                        v = v.substring(0, 11)
                             .replace(/(\d{3})(\d)/, '$1.$2')
                             .replace(/(\d{3})(\d)/, '$1.$2')
                             .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
                    } else {
                        v = v.substring(0, 14)
                             .replace(/(\d{2})(\d)/, '$1.$2')
                             .replace(/(\d{3})(\d)/, '$1.$2')
                             .replace(/(\d{3})(\d)/, '$1/$2')
                             .replace(/(\d{4})(\d{1,2})$/, '$1-$2');
                    }
                    e.target.value = v;
                    $wire.set('cardCpfCnpj', v);
                },
                maskCep(e) {
                    let v = e.target.value.replace(/\D/g, '').substring(0, 8);
                    if (v.length > 5) v = v.substring(0, 5) + '-' + v.substring(5);
                    e.target.value = v;
                    $wire.set('cardPostalCode', v);
                },
                maskHolderName(e) {
                    e.target.value = e.target.value.toUpperCase();
                    $wire.set('cardHolderName', e.target.value);
                },
            }"
            class="space-y-5"
        >
            <div>
                <flux:heading size="lg">Dados do cartão de crédito</flux:heading>
                <flux:subheading class="mt-1">Pagamento processado com segurança via Asaas</flux:subheading>
            </div>

            @if($cardSuccess)
                <div class="flex flex-col items-center gap-3 py-6 text-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-green-100 dark:bg-green-900/30">
                        <svg class="h-7 w-7 text-green-600 dark:text-green-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                        </svg>
                    </div>
                    <p class="font-semibold text-neutral-800 dark:text-neutral-100">Pagamento confirmado!</p>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Plano ativado. Recarregando...</p>
                </div>
            @else

                @if($cardError)
                    <div class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-700/50 p-4 text-sm text-red-700 dark:text-red-400">
                        <svg class="h-5 w-5 shrink-0 mt-0.5 text-red-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                        </svg>
                        <span>{{ $cardError }}</span>
                    </div>
                @endif

                @if($savedCardLabel)
                    <div class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 dark:border-zinc-700 p-4">
                        <div>
                            <p class="text-sm font-medium text-neutral-700 dark:text-neutral-300">Usar cartão salvo</p>
                            <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-1">{{ $savedCardLabel }}</p>
                        </div>
                        <flux:switch wire:model.live="useSavedCard" aria-label="Usar o cartão salvo" />
                    </div>
                @endif

                @if(! $savedCardLabel || ! $useSavedCard)
                <div>
                    <flux:input
                        wire:model="cardNumber"
                        x-on:input="maskCardNumber($event)"
                        label="Número do cartão"
                        placeholder="0000 0000 0000 0000"
                        maxlength="19"
                        inputmode="numeric"
                        autocomplete="cc-number"
                    />
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <flux:input
                            wire:model="cardExpiry"
                            x-on:input="maskExpiry($event)"
                            label="Validade"
                            placeholder="MM/AA"
                            maxlength="5"
                            inputmode="numeric"
                            autocomplete="cc-exp"
                        />
                    </div>
                    <div>
                        <flux:input
                            wire:model="cardCvv"
                            x-on:input="maskCvv($event)"
                            label="CVV"
                            placeholder="123"
                            maxlength="4"
                            inputmode="numeric"
                            autocomplete="cc-csc"
                            type="password"
                            viewable
                        />
                    </div>
                </div>

                <div>
                    <flux:input
                        wire:model="cardHolderName"
                        x-on:input="maskHolderName($event)"
                        label="Nome conforme no cartão"
                        placeholder="NOME SOBRENOME"
                        autocomplete="cc-name"
                    />
                </div>

                <hr class="border-zinc-100 dark:border-zinc-700">
                <p class="text-xs text-neutral-600 dark:text-neutral-400 -mt-2">Dados do titular para cobrança</p>

                <div>
                    <flux:input
                        wire:model="cardCpfCnpj"
                        x-on:input="maskCpfCnpj($event)"
                        label="CPF ou CNPJ do titular"
                        placeholder="000.000.000-00"
                        maxlength="18"
                        inputmode="numeric"
                    />
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <flux:input
                            wire:model="cardPostalCode"
                            x-on:input="maskCep($event)"
                            label="CEP"
                            placeholder="00000-000"
                            maxlength="9"
                            inputmode="numeric"
                        />
                    </div>
                    <div>
                        <flux:input
                            wire:model="cardAddressNumber"
                            label="Número"
                            placeholder="123"
                        />
                    </div>
                </div>
                @endif

                <button
                    wire:click="submitCardForSubscription"
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-75 cursor-not-allowed"
                    @if($cardProcessing) disabled @endif
                    class="w-full flex items-center justify-center gap-2 rounded-xl px-6 py-3 text-sm font-bold text-white shadow-sm transition-all duration-200 disabled:opacity-75"
                    style="background: linear-gradient(135deg, #5c0079, #7A00A3);"
                >
                    <span wire:loading.remove wire:target="submitCardForSubscription">
                        <svg class="h-4 w-4 inline mr-1" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z" />
                        </svg>
                        Pagar e ativar plano
                    </span>
                    <span wire:loading wire:target="submitCardForSubscription" class="flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4z"/>
                        </svg>
                        Processando...
                    </span>
                </button>

                <p class="text-center text-xs text-neutral-600 dark:text-neutral-400 flex items-center justify-center gap-1">
                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                    </svg>
                    Pagamento processado com segurança via Asaas
                </p>

            @endif
        </div>
    </flux:modal>

    {{-- Confirmação de ativação do módulo escolhido --}}
    <flux:modal name="confirm-module-activation" class="max-w-sm">
        <div class="space-y-5" x-data="{ termsAccepted: false }"
             x-init="$watch(() => $wire.confirmingModuleActivation, val => { if (val) termsAccepted = false; })">
            @if($selected)
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-purple-100 dark:bg-purple-900/30 flex items-center justify-center shrink-0">
                    <flux:icon :name="$selected['icon']" class="size-5 shrink-0" aria-hidden="true" />
                </div>
                <div>
                    <flux:heading size="lg">Ativar {{ $selected['label'] }} em {{ $selectedBranchName }}?</flux:heading>
                    <flux:subheading class="mt-1">
                        @include('livewire.admin.settings._module-activation-summary', ['addonAmount' => $selected['price']])
                        @if($selectedModule === 'stock')
                            Dica: numa filial com <strong>PDV + Nota Fiscal</strong>, o módulo Estoque Geral sai sem custo adicional.
                        @endif
                    </flux:subheading>
                </div>
            </div>
            @endif
            <div class="border rounded-lg px-4 py-3 bg-neutral-50 dark:bg-zinc-700/50 dark:border-zinc-600">
                <label class="flex items-start gap-3 cursor-pointer">
                    <input type="checkbox" x-model="termsAccepted" class="mt-0.5 accent-[#7A00A3] shrink-0">
                    <span class="text-sm text-neutral-700 dark:text-neutral-300">
                        Li e aceito os
                        <button type="button" x-on:click="$flux.modal('terms-modal').show()"
                                class="text-[#7A00A3] hover:underline font-medium">
                            Termos de Responsabilidade
                        </button>
                    </span>
                </label>
            </div>
            <div class="flex justify-end gap-3 pt-1">
                <flux:modal.close>
                    <flux:button variant="ghost" wire:click="cancelModuleActivation">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button
                    x-bind:disabled="!termsAccepted"
                    x-on:click="if (!termsAccepted) return; $wire.moduleAcceptedTerms = termsAccepted; $wire.proceedToCardModal()"
                    variant="primary">
                    Continuar para pagamento
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Confirmação de cancelamento do módulo escolhido --}}
    <flux:modal name="confirm-module-cancellation" class="max-w-sm">
        <div class="space-y-5">
            @if($selected)
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center shrink-0">
                    <flux:icon name="exclamation-triangle" class="size-5 text-red-600 dark:text-red-400" aria-hidden="true" />
                </div>
                <div>
                    <flux:heading size="lg">Cancelar {{ $selected['label'] }} em {{ $selectedBranchName }}?</flux:heading>
                    <flux:subheading class="mt-1">
                        {{ $selected['cancel'] }} Vale só para esta filial; o valor sai da assinatura a partir do próximo vencimento.
                        @if(in_array($selectedModule, ['pdv', 'fiscal'], true) && ($selectedBranch['modules']['stock'] ?? null) === 'included')
                            O módulo Estoque Geral (incluso no combo PDV + Fiscal) também será desativado nesta filial, mantendo o histórico salvo.
                        @endif
                    </flux:subheading>
                </div>
            </div>
            @endif

            @if($moduleError)
                <div role="alert" class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-700/50 p-4 text-sm text-red-700 dark:text-red-400">
                    <span>{{ $moduleError }}</span>
                </div>
            @endif

            <div class="flex justify-end gap-3 pt-1">
                <flux:modal.close>
                    <flux:button variant="ghost" wire:click="keepModule">Manter módulo</flux:button>
                </flux:modal.close>
                <flux:button wire:click="cancelModule" wire:loading.attr="disabled" wire:target="cancelModule" variant="danger">
                    <span wire:loading.remove wire:target="cancelModule">Cancelar módulo</span>
                    <span wire:loading wire:target="cancelModule">Cancelando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Cartão para ativar o módulo escolhido --}}
    <flux:modal name="module-card" class="max-w-lg">
        <div
            x-data="{
                maskCardNumber(e) {
                    let v = e.target.value.replace(/\D/g, '').substring(0, 16);
                    v = v.replace(/(\d{4})(?=\d)/g, '$1 ');
                    e.target.value = v;
                    $wire.set('cardNumber', v);
                },
                maskExpiry(e) {
                    let v = e.target.value.replace(/\D/g, '').substring(0, 4);
                    if (v.length >= 3) v = v.substring(0, 2) + '/' + v.substring(2);
                    e.target.value = v;
                    $wire.set('cardExpiry', v);
                },
                maskCvv(e) {
                    let v = e.target.value.replace(/\D/g, '').substring(0, 4);
                    e.target.value = v;
                    $wire.set('cardCvv', v);
                },
                maskCpfCnpj(e) {
                    let v = e.target.value.replace(/\D/g, '');
                    if (v.length <= 11) {
                        v = v.substring(0, 11)
                             .replace(/(\d{3})(\d)/, '$1.$2')
                             .replace(/(\d{3})(\d)/, '$1.$2')
                             .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
                    } else {
                        v = v.substring(0, 14)
                             .replace(/(\d{2})(\d)/, '$1.$2')
                             .replace(/(\d{3})(\d)/, '$1.$2')
                             .replace(/(\d{3})(\d)/, '$1/$2')
                             .replace(/(\d{4})(\d{1,2})$/, '$1-$2');
                    }
                    e.target.value = v;
                    $wire.set('cardCpfCnpj', v);
                },
                maskCep(e) {
                    let v = e.target.value.replace(/\D/g, '').substring(0, 8);
                    if (v.length > 5) v = v.substring(0, 5) + '-' + v.substring(5);
                    e.target.value = v;
                    $wire.set('cardPostalCode', v);
                },
                maskHolderName(e) {
                    e.target.value = e.target.value.toUpperCase();
                    $wire.set('cardHolderName', e.target.value);
                },
            }"
            class="space-y-5"
        >
            <div>
                <flux:heading size="lg">Dados do cartão de crédito</flux:heading>
                <flux:subheading class="mt-1">Pagamento processado com segurança via Asaas</flux:subheading>
            </div>

            @if($moduleSuccess)
                <div class="flex flex-col items-center gap-3 py-6 text-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-green-100 dark:bg-green-900/30">
                        <svg class="h-7 w-7 text-green-600 dark:text-green-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                        </svg>
                    </div>
                    <p class="font-semibold text-neutral-800 dark:text-neutral-100">Pagamento confirmado!</p>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $selected['label'] ?? 'Módulo' }} ativado em {{ $selectedBranchName }}.</p>
                    <div class="flex flex-wrap justify-center gap-2">
                        @if($selected)
                            <flux:button variant="primary" icon-trailing="arrow-right" :href="$selected['next']">{{ $selected['next_label'] }}</flux:button>
                        @endif
                        {{-- Recarrega para o menu mostrar o módulo novo. --}}
                        <flux:button x-on:click="window.location.reload()">Fechar</flux:button>
                    </div>
                </div>
            @else

                @if($moduleError)
                    <div class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-700/50 p-4 text-sm text-red-700 dark:text-red-400">
                        <svg class="h-5 w-5 shrink-0 mt-0.5 text-red-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                        </svg>
                        <span>{{ $moduleError }}</span>
                    </div>
                @endif

                @if($savedCardLabel)
                    <div class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 dark:border-zinc-700 p-4">
                        <div>
                            <p class="text-sm font-medium text-neutral-700 dark:text-neutral-300">Usar cartão salvo</p>
                            <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-1">{{ $savedCardLabel }}</p>
                        </div>
                        <flux:switch wire:model.live="useSavedCard" aria-label="Usar o cartão salvo" />
                    </div>
                @endif

                @if(! $savedCardLabel || ! $useSavedCard)
                <div>
                    <flux:input
                        wire:model="cardNumber"
                        x-on:input="maskCardNumber($event)"
                        label="Número do cartão"
                        placeholder="0000 0000 0000 0000"
                        maxlength="19"
                        inputmode="numeric"
                        autocomplete="cc-number"
                    />
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <flux:input
                            wire:model="cardExpiry"
                            x-on:input="maskExpiry($event)"
                            label="Validade"
                            placeholder="MM/AA"
                            maxlength="5"
                            inputmode="numeric"
                            autocomplete="cc-exp"
                        />
                    </div>
                    <div>
                        <flux:input
                            wire:model="cardCvv"
                            x-on:input="maskCvv($event)"
                            label="CVV"
                            placeholder="123"
                            maxlength="4"
                            inputmode="numeric"
                            autocomplete="cc-csc"
                            type="password"
                            viewable
                        />
                    </div>
                </div>

                <div>
                    <flux:input
                        wire:model="cardHolderName"
                        x-on:input="maskHolderName($event)"
                        label="Nome conforme no cartão"
                        placeholder="NOME SOBRENOME"
                        autocomplete="cc-name"
                    />
                </div>

                <hr class="border-zinc-100 dark:border-zinc-700">
                <p class="text-xs text-neutral-600 dark:text-neutral-400 -mt-2">Dados do titular para cobrança</p>

                <div>
                    <flux:input
                        wire:model="cardCpfCnpj"
                        x-on:input="maskCpfCnpj($event)"
                        label="CPF ou CNPJ do titular"
                        placeholder="000.000.000-00"
                        maxlength="18"
                        inputmode="numeric"
                    />
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <flux:input
                            wire:model="cardPostalCode"
                            x-on:input="maskCep($event)"
                            label="CEP"
                            placeholder="00000-000"
                            maxlength="9"
                            inputmode="numeric"
                        />
                    </div>
                    <div>
                        <flux:input
                            wire:model="cardAddressNumber"
                            label="Número"
                            placeholder="123"
                        />
                    </div>
                </div>
                @endif

                <button
                    wire:click="activateModule"
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-75 cursor-not-allowed"
                    @if($moduleProcessing) disabled @endif
                    class="w-full flex items-center justify-center gap-2 rounded-xl px-6 py-3 text-sm font-bold text-white shadow-sm transition-all duration-200 disabled:opacity-75"
                    style="background: linear-gradient(135deg, #5c0079, #7A00A3);"
                >
                    <span wire:loading.remove wire:target="activateModule">
                        <svg class="h-4 w-4 inline mr-1" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z" />
                        </svg>
                        @if($activationChargeNow === 0.0) Ativar módulo @elseif($activationChargeNow) Pagar R$ {{ number_format($activationChargeNow, 2, ',', '.') }} e ativar @else Pagar e ativar módulo @endif
                    </span>
                    <span wire:loading wire:target="activateModule" class="flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                        </svg>
                        Processando...
                    </span>
                </button>

                <p class="text-center text-xs text-neutral-600 dark:text-neutral-400 flex items-center justify-center gap-1">
                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                    </svg>
                    Pagamento processado com segurança via Asaas
                </p>

            @endif
        </div>
    </flux:modal>

    {{-- Modal de confirmação de troca de plano --}}
    <flux:modal name="confirm-plan-change" class="max-w-sm">
        {{-- x-data aqui: estado do método de pagamento gerenciado pelo Alpine,
             sem round-trips ao Livewire quando o usuário troca de opção. --}}
        <div class="space-y-5"
             x-data="{ method: 'credit_card', termsAccepted: false, syncToWire() { $wire.paymentMethod = this.method; $wire.acceptedTerms = this.termsAccepted; } }"
             x-init="$watch(() => $wire.confirmingPlanChange, val => { if (val) { method = 'credit_card'; termsAccepted = false; } })">
            @if($planChangeError)
                <div class="rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700 dark:bg-red-900/20 dark:border-red-800 dark:text-red-400">
                    {{ $planChangeError }}
                </div>
            @endif
            @if($targetPlanOption = \App\Enums\Plan::tryFrom($targetPlan))
                <div class="flex items-start gap-4">
                    <div class="w-10 h-10 rounded-full bg-purple-100 dark:bg-purple-900/30 flex items-center justify-center shrink-0">
                        <flux:icon.cube class="size-5 shrink-0" aria-hidden="true" />
                    </div>
                    <div>
                        <flux:heading size="lg">Mudar para o plano {{ $targetPlanOption->label() }}?</flux:heading>
                        <flux:subheading class="mt-1">
                            @if($awaitingActivation)
                                Nada é cobrado agora. O plano custa <strong>R$ {{ number_format($targetPlanOption->monthlyPrice(), 2, ',', '.') }}/mês</strong> e é cobrado quando você assinar.
                            @else
                                Você será cobrado <strong>R$ {{ number_format($targetPlanOption->monthlyPrice(), 2, ',', '.') }}/mês</strong>{{ $combinedMonthlyAmount > 0 ? ', mais os módulos ativos' : '' }}. No cartão, o primeiro mês é cobrado imediatamente.
                            @endif
                        </flux:subheading>
                    </div>
                </div>
                @if($awaitingActivation)
                    <div class="flex justify-end gap-3 pt-1">
                        <flux:modal.close>
                            <flux:button variant="ghost" wire:click="cancelPlanChange">Cancelar</flux:button>
                        </flux:modal.close>
                        <flux:button wire:click="changePlan" variant="primary">Trocar plano</flux:button>
                    </div>
                @else
                    @include('livewire.admin.settings._payment-method-selector')
                    <div class="border rounded-lg px-4 py-3 bg-neutral-50 dark:bg-zinc-700/50 dark:border-zinc-600">
                        <label class="flex items-start gap-3 cursor-pointer">
                            <input type="checkbox" x-model="termsAccepted" class="mt-0.5 accent-[#7A00A3] shrink-0">
                            <span class="text-sm text-neutral-700 dark:text-neutral-300">
                                Li e aceito os
                                <button type="button" x-on:click="$flux.modal('terms-modal').show()"
                                        class="text-[#7A00A3] hover:underline font-medium">
                                    Termos de Responsabilidade
                                </button>
                            </span>
                        </label>
                    </div>
                    <div class="flex justify-end gap-3 pt-1">
                        <flux:modal.close>
                            <flux:button variant="ghost" wire:click="cancelPlanChange">Cancelar</flux:button>
                        </flux:modal.close>
                        <flux:button
                            x-bind:disabled="!termsAccepted"
                            x-on:click="if (!termsAccepted) return; syncToWire(); $wire.changePlan()"
                            variant="primary">
                            Continuar para pagamento
                        </flux:button>
                    </div>
                @endif
            @endif
        </div>
    </flux:modal>

    {{-- Migração do plano antigo para o VEDDI --}}
    <flux:modal name="plan-migration" class="w-full max-w-4xl">
        <div class="space-y-5">
            <flux:heading size="lg">Monte seu plano VEDDI</flux:heading>

            @if($migrationDone)
                <p role="status" class="text-sm text-neutral-700 dark:text-neutral-300">{{ $migrationDone }}</p>
                <flux:button variant="primary" x-on:click="window.location.reload()">Fechar</flux:button>
            @elseif($migration)
                <x-billing.plan-migration-grid :migration="$migration" :terms="$migrationTerms">
                    @if($migrationNeedsCard)
                        <x-slot:extra>
                            <div class="space-y-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                                <p class="text-sm text-neutral-600 dark:text-neutral-400">Confirme o cartão da assinatura. Nada é cobrado agora.</p>
                                @include('livewire.admin.settings._credit-card-fields')
                            </div>
                        </x-slot:extra>
                    @endif

                    <label class="flex items-start gap-3 cursor-pointer text-sm text-neutral-700 dark:text-neutral-300">
                        <input type="checkbox" wire:model="migrationAcceptedTerms" class="mt-0.5 accent-[#7A00A3] shrink-0">
                        <span>
                            Li e aceito os
                            <button type="button" x-on:click="$flux.modal('terms-modal').show()" class="text-[#7A00A3] hover:underline font-medium dark:text-purple-300">Termos de Responsabilidade</button>
                        </span>
                    </label>

                    @if($migrationError)
                        <p role="alert" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-400">{{ $migrationError }}</p>
                    @endif

                    <div class="flex flex-col gap-2">
                        <flux:button variant="primary" class="w-full" wire:click="migratePlan" wire:loading.attr="disabled" wire:target="migratePlan" :disabled="$migration['error'] !== null">
                            {{ $migrationNeedsCard ? 'Confirmar cartão e mudar' : 'Mudar de plano' }}
                        </flux:button>
                        <flux:modal.close>
                            <flux:button variant="ghost" class="w-full">Cancelar</flux:button>
                        </flux:modal.close>
                    </div>
                </x-billing.plan-migration-grid>
            @endif
        </div>
    </flux:modal>

    {{-- Modal de Termos de Responsabilidade --}}
    <flux:modal name="terms-modal" class="max-w-2xl">
        <div class="space-y-4">
            <flux:heading size="lg">Termos de Responsabilidade</flux:heading>
            <div class="max-h-[60vh] overflow-y-auto space-y-4 text-sm text-neutral-700 dark:text-neutral-300 pr-2">
                <p><strong>Última atualização:</strong> 10/12/2026</p>

                <p>Ao assinar um plano pago na plataforma <strong>Veddi</strong>, você declara que leu, compreendeu e concorda com os termos e condições descritos abaixo.</p>

                <div>
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-200 mb-1">1. Contratação e Pagamento</h3>
                    <p>A assinatura é cobrada mensalmente de forma recorrente, na data de vencimento estabelecida no momento da contratação. O não pagamento dentro do prazo resultará no bloqueio temporário do acesso à plataforma até a regularização do débito. Em caso de inadimplência superior a 30 dias, a conta poderá ser suspensa definitivamente.</p>
                </div>

                <div>
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-200 mb-1">2. Dados de Pagamento</h3>
                    <p>Os dados do cartão de crédito são transmitidos diretamente à operadora de pagamentos (<strong>Asaas</strong>) via checkout transparente e não são armazenados em nossos servidores. Para pagamentos via PIX ou boleto, os dados bancários são gerados pela Asaas e utilizados exclusivamente para a liquidação da cobrança. A Veddi não tem acesso aos dados sensíveis do seu instrumento de pagamento.</p>
                </div>

                <div>
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-200 mb-1">3. Limites de Uso</h3>
                    <p>Cada plano possui limites específicos de uso, incluindo quantidade de filiais e funcionalidades disponíveis. O uso além dos limites do plano contratado pode resultar no bloqueio de funcionalidades ou na necessidade de upgrade para um plano superior.</p>
                </div>

                <div>
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-200 mb-1">4. Cancelamento</h3>
                    <p>O cancelamento pode ser solicitado a qualquer momento diretamente pelo painel, na seção de <strong>Assinatura</strong>. O acesso permanece ativo até o fim do período já pago. Não há reembolso proporcional de períodos parciais utilizados.</p>
                </div>

                <div>
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-200 mb-1">5. Responsabilidades do Contratante</h3>
                    <p>É de responsabilidade exclusiva do contratante: manter os dados cadastrais e de pagamento sempre atualizados; garantir o uso adequado da plataforma dentro dos limites do plano contratado; zelar pela segurança e confidencialidade de suas credenciais de acesso; garantir que os pedidos registrados estejam em conformidade com as leis aplicáveis ao seu negócio; e não utilizar a plataforma para fins ilícitos ou que violem direitos de terceiros.</p>
                </div>

                <div>
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-200 mb-1">6. Responsabilidades da Plataforma</h3>
                    <p>A Veddi se compromete a manter a plataforma disponível e funcional, podendo realizar manutenções programadas com aviso prévio. A plataforma não se responsabiliza por interrupções decorrentes de força maior ou caso fortuito, falhas em serviços de terceiros (operadoras de pagamento, provedores de internet), uso indevido por parte do contratante ou de seus colaboradores, ou perdas financeiras decorrentes de erros operacionais do contratante.</p>
                </div>

                <div>
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-200 mb-1">7. Proteção de Dados (LGPD)</h3>
                    <p>Ao contratar o plano, você consente com o tratamento dos seus dados pessoais — incluindo nome, e-mail, CPF/CNPJ e dados de faturamento — para fins de cobrança, suporte e melhoria do serviço, conforme a <strong>Lei Geral de Proteção de Dados (Lei nº 13.709/2018)</strong>. Os dados não serão compartilhados com terceiros, salvo com parceiros essenciais à prestação do serviço (como a Asaas). Você pode solicitar a exclusão dos seus dados mediante cancelamento da conta, respeitados os prazos legais de retenção.</p>
                </div>

                <div>
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-200 mb-1">8. Alterações nos Termos</h3>
                    <p>Estes termos podem ser atualizados periodicamente. Em caso de alterações relevantes, notificaremos por e-mail com antecedência mínima de <strong>15 dias</strong>. A continuidade do uso da plataforma após o prazo de notificação implica a aceitação automática dos novos termos.</p>
                </div>

                <p class="text-xs text-neutral-600 dark:text-neutral-400 pt-2">Em caso de dúvidas, entre em contato com nosso suporte.</p>
            </div>
            <div class="flex justify-end pt-4 border-t dark:border-zinc-700">
                <flux:button x-on:click="$flux.modal('terms-modal').close()">Fechar</flux:button>
            </div>
        </div>
    </flux:modal>

</div>

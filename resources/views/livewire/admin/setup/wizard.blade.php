@php
    $intros = [
        'empresa' => 'Nome, prefixo dos pedidos e o e-mail que recebe os pagamentos. O logo é opcional; cores e destaques são dos planos pagos.',
        'filial' => 'Endereço completo e horários. Mesmo que os horários já pareçam certos, salve para confirmar.',
        'entrega' => 'Diga se a filial entrega e quanto cobra. Se não entrega, desligue a opção e salve.',
        'pagamentos' => 'Escolha o que você aceita em cada modalidade e salve. Sem salvar, tudo fica ligado.',
        'categorias' => 'Crie os grupos do cardápio, por exemplo Lanches e Bebidas.',
        'produtos' => 'Cadastre ao menos um produto com preço, categoria e esta filial marcada.',
        'operacao' => 'Ajustes de funcionamento. Faça os que fizerem sentido para a loja.',
        'impressora' => 'Para imprimir pedidos e recibos. Precisa do QZ Tray no computador.',
        'equipe' => 'Cada pessoa com o próprio login.',
        'fiscal' => 'Dados para emitir NFC-e. Confirme os códigos com o contador e o credenciamento na SEFAZ.',
        'pdv' => 'Abra o caixa, faça uma venda de teste e feche. Produtos cadastrados antes de ativar o PDV precisam ter "Disponível no PDV" marcado.',
        'maquininha' => 'Opcional: o PDV envia a cobrança direto para a maquininha.',
        'totem' => 'Cadastre o totem, libere produtos para ele e pareie o aparelho.',
        'integracoes' => 'Receba os pedidos dos marketplaces no mesmo painel.',
        'teste' => 'Antes de divulgar, faça um pedido como cliente.',
    ];

    $links = match ($step) {
        'operacao' => array_filter([
            ['Prazo de aceite e agendamento', route('admin.settings')],
            // Mesas e taxa de serviço só existem com o módulo PDV: sem ele as telas devolvem 403.
            $branch && $company->pdv_module_enabled ? ['Mesas e comandas', route('admin.branches.tables', $branch)] : null,
            $branch && $company->pdv_module_enabled ? ['Taxa de serviço e couvert', route('admin.branches.service-charges', $branch)] : null,
        ]),
        'equipe' => [['Usuários', route('admin.users.index')], ['Tipos de usuário', route('admin.roles.index')]],
        'fiscal' => [['Dados fiscais', route('admin.fiscal.config')], ['Tributação em lote (NCM e CFOP)', route('admin.fiscal.templates')]],
        'pdv' => [['Produtos', route('admin.products.index')], ['Abrir o PDV', route('admin.pdv')]],
        'maquininha' => $branch ? [['Maquininhas desta filial', route('admin.branches.card-terminals', $branch)]] : [],
        'totem' => [['Totens', route('admin.kiosks.index')]],
        'integracoes' => [['Integrações', route('admin.integrations.index')]],
        default => [],
    };
@endphp

{{-- pb-24: o botão flutuante de Suporte cobria o "Continuar" no fim da página. --}}
<div class="w-full space-y-6 pb-24">
    <style>.setup-embedded [data-setup-hide] { display: none; }</style>

    <div class="space-y-2">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Primeiros passos</h1>
        <p class="text-sm text-neutral-500 dark:text-neutral-400">
            @if ($ready)
                O essencial está pronto: sua loja já pode vender.
            @elseif ($storeReady && $branch)
                Sua loja já pode vender. A filial {{ $branch->name }} ainda não: {{ $requiredDone }} de {{ $requiredTotal }} passos obrigatórios concluídos.
            @else
                {{ $requiredDone }} de {{ $requiredTotal }} passos obrigatórios concluídos.
            @endif
        </p>
        <div class="h-1.5 w-full rounded-full bg-neutral-200 dark:bg-zinc-700" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $requiredTotal }}" aria-valuenow="{{ $requiredDone }}">
            <div class="h-1.5 rounded-full bg-[#7A00A3]" style="width: {{ $requiredTotal ? round($requiredDone / $requiredTotal * 100) : 0 }}%"></div>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-[15rem_minmax(0,1fr)] items-start">
        <nav aria-label="Passos" class="rounded-xl border bg-white p-2 dark:bg-zinc-800 dark:border-zinc-700">
            <ol class="space-y-0.5">
                @foreach ($steps as $item)
                    <li>
                        <a href="{{ $this->stepUrl($item['key']) }}" @if ($item['key'] === $step) aria-current="step" @endif
                            class="flex items-center gap-2 rounded-lg px-2 py-2 text-sm {{ $item['key'] === $step ? 'bg-purple-100 font-semibold text-purple-900 dark:bg-purple-900/40 dark:text-purple-100' : 'text-neutral-700 hover:bg-neutral-100 dark:text-neutral-300 dark:hover:bg-zinc-700' }}">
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
                                <span class="text-xs text-neutral-400">opcional</span>
                            @endunless
                        </a>
                    </li>
                @endforeach
            </ol>
        </nav>

        <div class="min-w-0 space-y-4">
            <div class="space-y-1">
                <p class="text-xs font-semibold uppercase tracking-wide text-neutral-400">Passo {{ $position }} de {{ count($steps) }}</p>
                <h2 class="text-xl font-bold text-neutral-800 dark:text-neutral-100">{{ $current['title'] }}</h2>
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ $intros[$step] }}</p>
            </div>

            <x-admin.flash-status />

            @if ($branchStep && $branches->count() > 1)
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-neutral-500">Filial:</span>
                    @foreach ($branches as $option)
                        <a href="{{ route('admin.setup', ['passo' => $step, 'filial' => $option->id]) }}" @if ($option->id === $branchId) aria-current="true" @endif
                            class="rounded-full border px-3 py-1 {{ $option->id === $branchId ? 'border-purple-600 bg-purple-600 text-white' : 'border-neutral-300 text-neutral-700 dark:border-zinc-600 dark:text-neutral-300' }}">{{ $option->name }}</a>
                    @endforeach
                </div>
            @endif

            @if ($current['done'])
                <div role="status" class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-700 dark:bg-green-900/30 dark:text-green-300">Passo concluído.</div>
            @else
                <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-700 dark:bg-amber-900/30 dark:text-amber-300">
                    <p class="font-semibold">Falta:</p>
                    <ul class="list-disc list-inside">
                        @foreach ($current['missing'] as $missing)
                            <li>{{ $missing }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($step === 'empresa' && blank($company->email))
                <p class="text-sm text-neutral-600 dark:text-neutral-400">
                    Ainda não tem conta? <a href="https://pagamentos.vindi.com.br/criar-conta-v2/" target="_blank" rel="noopener noreferrer" class="font-semibold text-purple-600 underline">Criar conta na Vindi</a>
                    e informe abaixo exatamente o mesmo e-mail. Confira letra por letra: e-mail errado retém o repasse.
                </p>
            @endif

            <div class="setup-embedded space-y-4">
                @if ($step === 'empresa')
                    @livewire(\App\Livewire\Admin\Settings\CompanySettings::class, ['setupStep' => $step], key('setup-empresa'))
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
                            <li>Faça um pedido de entrega e um de retirada, escolhendo pagar ao receber (não gera cobrança)</li>
                            <li>Confira frete, formas de pagamento e total</li>
                            <li>Aceite o pedido no painel e avance até "Entregue", ou cancele</li>
                        </ol>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">O pedido de teste aparece nos relatórios e conta no limite do plano Grátis. Cancele depois de conferir.</p>
                        <flux:button variant="primary" :href="route('admin.orders.index')">Ver pedidos</flux:button>
                    </x-admin.form-card>
                @else
                    <div class="flex flex-wrap gap-2">
                        @foreach ($links as [$label, $href])
                            <flux:button :href="$href" icon-trailing="arrow-right">{{ $label }}</flux:button>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 border-t pt-4 dark:border-zinc-700">
                <div>
                    @if ($previousStep)
                        <flux:button variant="ghost" :href="$this->stepUrl($previousStep)">Voltar</flux:button>
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    @if (! $current['required'] && ! $current['done'])
                        <flux:button variant="ghost" wire:click="skip">Fazer depois</flux:button>
                    @endif
                    @if ($current['done'] && $nextStep)
                        <flux:button variant="primary" :href="$this->stepUrl($nextStep)">Continuar</flux:button>
                    @elseif ($ready)
                        <flux:button :href="route('admin.dashboard')">Ir para o painel</flux:button>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

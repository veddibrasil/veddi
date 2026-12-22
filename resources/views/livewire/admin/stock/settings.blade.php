<div class="space-y-5">

    <x-admin.page-header title="Ajustes de estoque" description="Ligue o estoque de insumos e escolha como ele se comporta." />

    <x-admin.stock-nav current="settings" />

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if (session('error'))
        <div role="alert" class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    {{-- 1. Status e ativação do módulo Estoque Geral --}}
    <div class="bg-white border rounded-xl shadow-sm p-5 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Estoque de insumos (Estoque Geral)</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400 mt-1">
                    Ao ligar, realize uma contagem inicial antes de usar o relatório de posição.
                    Enquanto desligado, nenhum consumo é registrado.
                </p>
            </div>
            <div class="shrink-0">
                @if ($stockIncludedByBundle || auth()->user()?->isSuperAdmin())
                    @if ($stockEnabled)
                        <flux:switch
                            wire:key="stock-module-switch-on"
                            wire:click="toggleStockModule"
                            :checked="true"
                            aria-label="Ligar ou desligar estoque de insumos"
                            wire:confirm="Novos pedidos deixarão de baixar insumos e produtos pausados por falta de insumo serão desbloqueados."
                            data-confirm-title="Desligar o Estoque Geral?"
                            data-confirm-action="Desligar estoque"
                            data-confirm-variant="danger"
                        />
                    @else
                        <flux:switch
                            wire:key="stock-module-switch-off"
                            wire:click="toggleStockModule"
                            :checked="false"
                            aria-label="Ligar ou desligar estoque de insumos"
                        />
                    @endif
                @elseif ($stockEnabled)
                    <a href="{{ route('admin.billing') }}#modulo-stock" wire:navigate
                       class="inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-medium bg-neutral-100 text-neutral-700 hover:bg-neutral-200 dark:bg-zinc-700 dark:text-neutral-200 dark:hover:bg-zinc-600">
                        Gerenciar em Assinatura
                    </a>
                @else
                    <a href="{{ route('admin.billing') }}#modulo-stock" wire:navigate
                       class="inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-semibold bg-[#7A00A3] text-white hover:bg-[#5c0079]">
                        Contratar módulo
                    </a>
                @endif
            </div>
        </div>
        @if ($stockIncludedByBundle && $stockEnabled)
            <div class="mt-3 bg-green-50 border border-green-200 text-green-700 px-3 py-2 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
                Estoque ligado — <strong>incluso gratuitamente</strong> com PDV + Nota Fiscal. Os pedidos novos registrarão o consumo de insumos.
                @if ($stockItems->isEmpty())
                    <a href="{{ route('admin.stock.index') }}" wire:navigate class="font-semibold hover:underline ml-1">Cadastrar insumos primeiro →</a>
                @else
                    <a href="{{ route('admin.stock.counts') }}" wire:navigate class="font-semibold hover:underline ml-1">Abrir contagem inicial →</a>
                @endif
            </div>
        @elseif ($stockIncludedByBundle)
            <div class="mt-3 bg-emerald-50 border border-emerald-200 text-emerald-700 px-3 py-2 rounded-lg text-sm dark:bg-emerald-900/30 dark:border-emerald-700 dark:text-emerald-300">
                Seu combo <strong>PDV + Nota Fiscal</strong> dá direito gratuito ao Estoque Geral. Ative acima para iniciar o registro de insumos.
            </div>
        @elseif ($stockEnabled)
            <div class="mt-3 bg-green-50 border border-green-200 text-green-700 px-3 py-2 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
                Estoque ligado (Módulo R$ {{ number_format($stockAddonAmount, 2, ',', '.') }}/mês). Os pedidos novos registrarão o consumo de insumos.
                @if ($stockItems->isEmpty())
                    <a href="{{ route('admin.stock.index') }}" wire:navigate class="font-semibold hover:underline ml-1">Cadastrar insumos primeiro →</a>
                @else
                    <a href="{{ route('admin.stock.counts') }}" wire:navigate class="font-semibold hover:underline ml-1">Abrir contagem inicial →</a>
                @endif
            </div>
        @else
            <div class="mt-3 bg-amber-50 border border-amber-200 text-amber-800 px-3 py-2 rounded-lg text-sm dark:bg-amber-900/20 dark:border-amber-700 dark:text-amber-300">
                Módulo Estoque Geral disponível por <strong>R$ {{ number_format($stockAddonAmount, 2, ',', '.') }}/mês</strong> avulso, ou <strong>grátis ao contratar PDV + Nota Fiscal</strong>.
                <a href="{{ route('admin.billing') }}#modulo-stock" wire:navigate class="font-semibold hover:underline ml-1">Ver em Assinatura →</a>
            </div>
        @endif
    </div>

    @if ($stockEnabled)
    {{-- 2. Embalagem por pedido --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 border-b dark:border-zinc-700">
            <div>
                <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Embalagem por pedido</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">Insumos consumidos uma vez por pedido (sacola, guardanapo, talher etc.).</p>
            </div>
            <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreateRule">
                Nova regra
            </flux:button>
        </div>
        @if ($rules->isEmpty())
            <x-admin.empty-state icon="archive-box" title="Nenhuma regra de embalagem">
                Cadastre o que sai a cada pedido, como sacola ou guardanapo, para o saldo baixar sozinho.
                <x-slot:action>
                    <x-admin.button icon="plus" wire:click="openCreateRule">Cadastrar regra</x-admin.button>
                </x-slot:action>
            </x-admin.empty-state>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                        <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th scope="col" class="px-4 py-2.5 text-left">Insumo</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Qtd</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Contexto</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Filial</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($rules as $rule)
                        <tr wire:key="supply-rule-{{ $rule->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Insumo" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $rule->stockItem?->name ?? '—' }}</td>
                            <td data-label="Qtd" class="px-4 py-3 text-sm font-mono text-neutral-600 dark:text-neutral-300">{{ $rule->quantity }} {{ $rule->stockItem?->unit }}</td>
                            <td data-label="Contexto" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $contexts[$rule->context] ?? $rule->context }}</td>
                            <td data-label="Filial" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $rule->branch?->name ?? 'Todas' }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <div class="flex items-center justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" wire:click="editRule({{ $rule->id }})">
                                        Editar
                                    </flux:button>
                                    <flux:button size="sm" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                        wire:click="deleteRule({{ $rule->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="deleteRule({{ $rule->id }})"
                                        wire:confirm="A regra de embalagem será removida."
                                        data-confirm-title="Remover esta regra?"
                                        data-confirm-action="Remover"
                                        data-confirm-variant="danger">
                                        Remover
                                    </flux:button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </div>

    {{-- 3. Balcão do PDV por filial --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        <div class="px-5 py-4 border-b dark:border-zinc-700">
            <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Balcão do PDV</h2>
            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                Define se a venda no balcão usa embalagem de viagem ou de salão. Padrão: Viagem.
            </p>
        </div>
        @if ($branches->isEmpty())
            <p class="text-center py-10 text-sm text-neutral-500 dark:text-neutral-400">Nenhuma filial ativa.</p>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                        <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th scope="col" class="px-4 py-2.5 text-left">Filial</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Balcão</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($branches as $branch)
                        <tr wire:key="counter-branch-{{ $branch->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Filial" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $branch->name }}</td>
                            <td data-label="Balcão" class="px-4 py-3">
                                <flux:select
                                    aria-label="Contexto do balcão para {{ $branch->name }}"
                                    wire:change="saveCounterContext({{ $branch->id }}, $event.target.value)"
                                    class="text-sm max-w-44">
                                    <flux:select.option value="to_go" :selected="($branch->counter_supply_context ?? 'to_go') === 'to_go'">Viagem</flux:select.option>
                                    <flux:select.option value="dine_in" :selected="($branch->counter_supply_context ?? '') === 'dine_in'">Salão</flux:select.option>
                                </flux:select>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </div>

    {{-- 4. Notas recebidas pela Focus NFe (MD-e) --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        <div class="px-5 py-4 border-b dark:border-zinc-700">
            <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Notas recebidas (Focus NFe)</h2>
            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                Importa automaticamente NF-es emitidas contra o CNPJ da filial como rascunho de entrada para conferência.
            </p>
        </div>
        @if ($fiscalConfigs->isEmpty())
            <p class="text-center py-8 px-4 text-sm text-neutral-600 dark:text-neutral-400">
                @if (app('current.company')?->canUseFiscalNotes())
                    Nenhuma configuração fiscal da Focus NFe cadastrada.
                    <a href="{{ route('admin.fiscal.config') }}" wire:navigate class="font-semibold text-brand-600 hover:underline dark:text-brand-400 ml-1">Configurar dados fiscais →</a>
                @else
                    Importação automática requer o módulo de Nota Fiscal (Focus NFe). Você pode continuar importando XMLs manualmente em
                    <a href="{{ route('admin.stock.entries') }}" wire:navigate class="text-brand-600 underline dark:text-brand-400">Entradas → Importar XML NF-e</a>.
                @endif
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                        <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                            <th scope="col" class="px-4 py-2.5 text-left">Filial / CNPJ</th>
                            <th scope="col" class="px-4 py-2.5 text-left">Última sincronização</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Recebimento automático</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($fiscalConfigs as $cfg)
                            @php
                                $cnpjDigits = preg_replace('/\D/', '', (string) $cfg->issuer_cnpj);
                                $formattedCnpj = strlen($cnpjDigits) === 14
                                    ? preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $cnpjDigits)
                                    : ($cfg->issuer_cnpj ?: 'CNPJ não informado');
                            @endphp
                            <tr wire:key="fiscal-cfg-{{ $cfg->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                                <td data-label="Filial / CNPJ" class="px-4 py-3 text-sm">
                                    <div class="font-medium text-neutral-800 dark:text-neutral-100">{{ $cfg->branch?->name ?? 'Empresa (padrão)' }}</div>
                                    <div class="text-xs text-neutral-600 dark:text-neutral-400 font-mono">{{ $formattedCnpj }}</div>
                                </td>
                                <td data-label="Última sincronização" class="px-4 py-3 text-xs text-neutral-600 dark:text-neutral-400">
                                    {{ $cfg->received_nfe_synced_at ? $cfg->received_nfe_synced_at->format('d/m/Y H:i') : 'Nunca sincronizado' }}
                                </td>
                                <td data-label="Recebimento automático" class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-3">
                                        @if ($cfg->received_nfe_enabled)
                                            <flux:button size="xs" variant="ghost" wire:click="syncReceivedNfe({{ $cfg->id }})" wire:loading.attr="disabled" wire:target="syncReceivedNfe({{ $cfg->id }})">
                                                Buscar agora
                                            </flux:button>
                                        @endif
                                        @if ($cfg->isRegisteredWithFocus())
                                            <flux:checkbox
                                                aria-label="Recebimento automático de NF-e para {{ $cfg->branch?->name ?? 'Empresa' }}"
                                                wire:click="toggleReceivedNfe({{ $cfg->id }})"
                                                wire:loading.attr="disabled"
                                                wire:target="toggleReceivedNfe({{ $cfg->id }})"
                                                :checked="(bool) $cfg->received_nfe_enabled"
                                            />
                                        @else
                                            <span class="text-xs text-neutral-500 dark:text-neutral-400">Registre na Focus primeiro</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if (($receivedNfeErrors ?? collect())->isNotEmpty())
            <div class="border-t dark:border-zinc-700 p-4 space-y-3 bg-amber-50/40 dark:bg-amber-950/10">
                <div>
                    <h3 class="text-sm font-semibold text-amber-900 dark:text-amber-200">
                        Notas com erro na importação ({{ $receivedNfeErrors->count() }})
                    </h3>
                    <p class="text-xs text-amber-800 dark:text-amber-300">
                        Corrija o CNPJ ou a configuração fiscal da filial e clique em "Reprocessar" para tentar importar novamente.
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="table-stack min-w-full divide-y divide-amber-200/70 dark:divide-zinc-700 text-xs">
                        <thead>
                            <tr class="text-left uppercase text-amber-900/80 dark:text-amber-300/80">
                                <th scope="col" class="py-2 pr-3">Filial / Chave NF-e</th>
                                <th scope="col" class="py-2 pr-3">Erro</th>
                                <th scope="col" class="py-2 pr-3 text-right">Tentativas</th>
                                <th scope="col" class="py-2 text-right">Ações</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-amber-200/50 dark:divide-zinc-700">
                            @foreach ($receivedNfeErrors as $nfeErr)
                                <tr wire:key="nfe-err-{{ $nfeErr->id }}">
                                    <td data-label="Chave NF-e" class="py-2 pr-3">
                                        <div class="font-medium text-neutral-800 dark:text-neutral-100">{{ $nfeErr->fiscalConfig?->branch?->name ?? 'Empresa' }}</div>
                                        <div class="font-mono text-[11px] text-neutral-600 dark:text-neutral-400 break-all">{{ $nfeErr->access_key }}</div>
                                    </td>
                                    <td data-label="Erro" class="py-2 pr-3 text-red-700 dark:text-red-400">{{ $nfeErr->error_message }}</td>
                                    <td data-label="Tentativas" class="py-2 pr-3 text-right font-mono">{{ $nfeErr->attempts }}</td>
                                    <td class="py-2 text-right whitespace-nowrap">
                                        <div class="inline-flex items-center gap-1.5">
                                            <flux:button size="xs" variant="outline" wire:click="reprocessReceivedNfeError({{ $nfeErr->id }})" wire:loading.attr="disabled" wire:target="reprocessReceivedNfeError({{ $nfeErr->id }})">
                                                Reprocessar
                                            </flux:button>
                                            <flux:button size="xs" variant="ghost" wire:click="dismissReceivedNfeError({{ $nfeErr->id }})" wire:loading.attr="disabled" wire:target="dismissReceivedNfeError({{ $nfeErr->id }})">
                                                Dispensar
                                            </flux:button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
    @else
        <x-admin.alert variant="info" heading="Ative o Estoque Geral para configurar regras avançadas">
            Embalagem por pedido, contexto do balcão do PDV e recebimento automático de NF-e (Focus NFe) ficam disponíveis assim que o módulo Estoque Geral estiver ligado.
        </x-admin.alert>
    @endif

    {{-- 5. Leitor de código de barras (guia + teste rápido) --}}
    <div
        x-data="{
            testCode: '',
            lastRead: '',
            submitTest() {
                const v = this.testCode.trim();
                if (!v) return;
                this.lastRead = v;
                this.testCode = '';
            }
        }"
        class="bg-white border rounded-xl shadow-sm p-5 space-y-4 dark:bg-zinc-800 dark:border-zinc-700"
    >
        <div>
            <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Leitor de código de barras</h2>
            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                Não é necessário cadastrar o aparelho leitor no Veddi. Ele funciona direto no navegador.
            </p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs text-neutral-600 dark:text-neutral-300">
            <div class="rounded-lg border border-neutral-200 dark:border-zinc-700 p-3 space-y-1">
                <p class="font-semibold text-neutral-800 dark:text-neutral-100">1. Leitor USB (pistola)</p>
                <p>Conecte na porta USB do computador. Funciona automaticamente em segundo plano nas telas de Itens, Entradas, Contagem, Perdas e Revenda — sem driver.</p>
            </div>
            <div class="rounded-lg border border-neutral-200 dark:border-zinc-700 p-3 space-y-1">
                <p class="font-semibold text-neutral-800 dark:text-neutral-100">2. Leitor Bluetooth</p>
                <p>Pareie uma única vez no Bluetooth do celular, tablet ou PC em <strong>modo teclado (HID)</strong>. Depois basta bipar direto nas telas do estoque.</p>
            </div>
            <div class="rounded-lg border border-neutral-200 dark:border-zinc-700 p-3 space-y-1">
                <p class="font-semibold text-neutral-800 dark:text-neutral-100">3. Câmera do celular</p>
                <p>Não abre sozinha para não atrapalhar o uso. Toque no botão <strong>Câmera</strong> quando quiser ler, com opção de modo único ou contínuo.</p>
            </div>
        </div>

        <div class="rounded-lg bg-neutral-50 dark:bg-zinc-900/40 border border-neutral-200 dark:border-zinc-700 p-3.5 space-y-2">
            <label for="scanner-quick-test" class="block text-xs font-medium text-neutral-700 dark:text-neutral-200">
                Testar leitor agora (não altera nenhum dado do estoque)
            </label>
            <div class="flex flex-wrap items-center gap-2">
                <input
                    id="scanner-quick-test"
                    type="text"
                    x-model="testCode"
                    x-on:keydown.enter.prevent="submitTest()"
                    placeholder="Clique aqui e bipe qualquer produto..."
                    autocomplete="off"
                    class="flex-1 min-w-[220px] min-h-10 px-3 py-1.5 text-sm border border-neutral-300 rounded-lg bg-white text-neutral-800 dark:bg-zinc-800 dark:border-zinc-600 dark:text-neutral-100"
                />
                <flux:button type="button" variant="ghost" x-on:click="submitTest()">
                    Testar
                </flux:button>
            </div>
            <template x-if="lastRead">
                <p role="status" class="text-xs text-emerald-700 dark:text-emerald-300">
                    Leitura recebida com sucesso: <code class="font-mono font-semibold" x-text="lastRead"></code>. Seu leitor está pronto para uso!
                </p>
            </template>
            <p class="text-[11px] text-neutral-500 dark:text-neutral-400">
                Onde cadastrar os códigos de cada produto: em <a href="{{ route('admin.stock.index') }}" wire:navigate class="text-brand-600 underline dark:text-brand-400">Itens → Novo/Editar</a>, importando XML NF-e ou bipando um código novo em Entradas/Contagem.
            </p>
        </div>
    </div>

    {{-- Modal: regra de embalagem --}}
    @if ($stockEnabled)
    <flux:modal name="rule-form" class="w-full max-w-md">
        <div x-enter-next="$wire.saveRule()" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingRuleId ? 'Editar regra' : 'Nova regra de embalagem' }}</flux:heading>
                <flux:subheading class="mt-1">Define um insumo baixado automaticamente a cada pedido no contexto escolhido.</flux:subheading>
            </div>

            <div class="space-y-4">
                <div>
                    <div class="flex items-center justify-between gap-2 mb-1.5">
                        <label for="rule-stock-item-select" class="text-sm font-medium text-neutral-800 dark:text-neutral-200">Insumo *</label>
                        <button
                            type="button"
                            wire:click="toggleInlineItemForm"
                            class="text-xs font-medium text-brand-600 hover:text-brand-700 hover:underline dark:text-brand-400"
                        >
                            {{ $showInlineItemForm ? 'Fechar cadastro rápido' : '+ Novo insumo' }}
                        </button>
                    </div>
                    <flux:select id="rule-stock-item-select" aria-label="Insumo" wire:model="rule_stock_item_id">
                        <flux:select.option value="">— Selecione —</flux:select.option>
                        @foreach ($stockItems as $item)
                            <flux:select.option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</flux:select.option>
                        @endforeach
                    </flux:select>
                    @error('rule_stock_item_id') <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p> @enderror

                    @if ($showInlineItemForm)
                        <div x-reveal x-enter-next="$wire.saveInlineItem()" class="mt-2.5 rounded-xl border border-amber-200 bg-amber-50/50 dark:bg-zinc-900/50 dark:border-amber-800/50 p-3 space-y-2.5">
                            <p class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Cadastrar embalagem rápida</p>
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                <div class="sm:col-span-2">
                                    <flux:input size="sm" wire:model="quickItemName" aria-label="Nome da embalagem rápida" placeholder="Ex: Sacola kraft M *" />
                                    @error('quickItemName') <p class="text-[11px] text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                </div>
                                <flux:select size="sm" wire:model="quickItemUnit" aria-label="Unidade">
                                    <flux:select.option value="un">un</flux:select.option>
                                    <flux:select.option value="g">g</flux:select.option>
                                    <flux:select.option value="ml">ml</flux:select.option>
                                </flux:select>
                            </div>
                            <div class="flex justify-end gap-2">
                                <flux:button type="button" size="xs" variant="ghost" wire:click="toggleInlineItemForm">Cancelar</flux:button>
                                <flux:button type="button" size="xs" variant="primary" wire:click="saveInlineItem" wire:loading.attr="disabled" wire:target="saveInlineItem">
                                    Salvar insumo
                                </flux:button>
                            </div>
                        </div>
                    @endif
                </div>

                <flux:input wire:model="rule_quantity" label="Quantidade *" type="number" step="0.001" min="0.001" />

                <flux:select wire:model="rule_context" label="Contexto *">
                    <flux:select.option value="always">Sempre</flux:select.option>
                    <flux:select.option value="to_go">Viagem</flux:select.option>
                    <flux:select.option value="dine_in">Salão</flux:select.option>
                </flux:select>

                <flux:select wire:model="rule_branch_id" label="Filial (vazio = todas)">
                    <flux:select.option value="">Todas as filiais</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="saveRule" wire:loading.attr="disabled" wire:target="saveRule">
                    <span wire:loading.remove wire:target="saveRule">Salvar regra</span>
                    <span wire:loading wire:target="saveRule">Salvando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
    @endif
</div>

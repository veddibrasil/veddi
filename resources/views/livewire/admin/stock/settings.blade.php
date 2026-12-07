<div class="space-y-6">
    <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Configurações de estoque</h1>

    @if (session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if (session('error'))
        <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    {{-- 1. Ligar/desligar --}}
    <div class="bg-white border rounded-xl shadow-sm p-5 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Estoque de insumos</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400 mt-1">
                    Ao ligar, realize uma contagem inicial antes de usar o relatório de posição.
                    Enquanto desligado, nenhum consumo é registrado.
                </p>
            </div>
            <div class="shrink-0">
                <flux:checkbox wire:click="toggleStockModule" :checked="$stockEnabled" id="stock-enabled" />
                <label for="stock-enabled" class="sr-only">Ligar estoque de insumos</label>
            </div>
        </div>
        @if ($stockEnabled)
            <div class="mt-3 bg-green-50 border border-green-200 text-green-700 px-3 py-2 rounded text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
                Estoque ligado. Os pedidos novos registrarão o consumo de insumos.
            </div>
        @endif
    </div>

    {{-- 2. Embalagem por pedido --}}
    <div class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex items-center justify-between px-5 py-4 border-b dark:border-zinc-700">
            <div>
                <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Embalagem por pedido</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">Insumos consumidos uma vez por pedido (sacola, guardanapo, talher etc.).</p>
            </div>
            <flux:button size="sm" icon="plus"
                x-on:click="$wire.openCreateRule(); $flux.modal('rule-form').show()">
                Nova regra
            </flux:button>
        </div>
        @if ($rules->isEmpty())
            <p class="text-center py-10 text-sm text-neutral-400 dark:text-neutral-500">Nenhuma regra cadastrada.</p>
        @else
            <table class="min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2 text-left">Insumo</th>
                        <th class="px-4 py-2 text-left">Qtd</th>
                        <th class="px-4 py-2 text-left">Contexto</th>
                        <th class="px-4 py-2 text-left">Filial</th>
                        <th class="px-4 py-2 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($rules as $rule)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $rule->stockItem?->name ?? '—' }}</td>
                            <td class="px-4 py-3 text-sm font-mono text-neutral-600 dark:text-neutral-300">{{ $rule->quantity }} {{ $rule->stockItem?->unit }}</td>
                            <td class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $contexts[$rule->context] ?? $rule->context }}</td>
                            <td class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $rule->branch?->name ?? 'Todas' }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <flux:button size="sm" variant="ghost"
                                    x-on:click="$wire.editRule({{ $rule->id }}); $flux.modal('rule-form').show()">
                                    Editar
                                </flux:button>
                                <flux:button size="sm" variant="ghost" class="text-red-500"
                                    wire:click="deleteRule({{ $rule->id }})"
                                    wire:confirm="Remover esta regra?">
                                    Remover
                                </flux:button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- 3. Balcão do PDV por filial --}}
    <div class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
        <div class="px-5 py-4 border-b dark:border-zinc-700">
            <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Balcão do PDV</h2>
            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                Define se a venda no balcão usa embalagem de viagem ou de salão. Padrão: Viagem.
            </p>
        </div>
        @if ($branches->isEmpty())
            <p class="text-center py-10 text-sm text-neutral-400 dark:text-neutral-500">Nenhuma filial ativa.</p>
        @else
            <table class="min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2 text-left">Filial</th>
                        <th class="px-4 py-2 text-left">Balcão</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($branches as $branch)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $branch->name }}</td>
                            <td class="px-4 py-3">
                                <flux:select
                                    wire:change="saveCounterContext({{ $branch->id }}, $event.target.value)"
                                    class="text-sm max-w-40">
                                    <flux:select.option value="to_go" :selected="($branch->counter_supply_context ?? 'to_go') === 'to_go'">Viagem</flux:select.option>
                                    <flux:select.option value="dine_in" :selected="($branch->counter_supply_context ?? '') === 'dine_in'">Salão</flux:select.option>
                                </flux:select>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- 4. Notas recebidas pela Focus NFe (MD-e) --}}
    <div class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700">
        <div class="px-5 py-4 border-b dark:border-zinc-700">
            <h2 class="text-base font-semibold text-neutral-700 dark:text-neutral-200">Notas recebidas (Focus NFe)</h2>
            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                Importa automaticamente NF-es emitidas contra o CNPJ da filial como rascunho de entrada para conferência.
            </p>
        </div>
        @if ($fiscalConfigs->isEmpty())
            <p class="text-center py-8 px-4 text-sm text-neutral-400 dark:text-neutral-500">
                Nenhuma configuração fiscal da Focus NFe cadastrada. Cadastre o certificado em Notas Fiscais primeiro.
            </p>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-400 uppercase tracking-wide">
                        <th class="px-4 py-2 text-left">Filial / CNPJ</th>
                        <th class="px-4 py-2 text-left">Última sincronização</th>
                        <th class="px-4 py-2 text-right">Recebimento automático</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($fiscalConfigs as $cfg)
                        <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Filial / CNPJ" class="px-4 py-3 text-sm">
                                <div class="font-medium text-neutral-800 dark:text-neutral-100">{{ $cfg->branch?->name ?? 'Empresa (padrão)' }}</div>
                                <div class="text-xs text-neutral-500 dark:text-neutral-400 font-mono">{{ $cfg->issuer_cnpj ?: 'CNPJ não informado' }}</div>
                            </td>
                            <td data-label="Última sincronização" class="px-4 py-3 text-xs text-neutral-500 dark:text-neutral-400">
                                {{ $cfg->received_nfe_synced_at ? $cfg->received_nfe_synced_at->format('d/m/Y H:i') : 'Nunca sincronizado' }}
                            </td>
                            <td data-label="Recebimento automático" class="px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-3">
                                    @if ($cfg->received_nfe_enabled)
                                        <flux:button size="xs" variant="ghost" wire:click="syncReceivedNfe({{ $cfg->id }})" wire:loading.attr="disabled">
                                            Buscar agora
                                        </flux:button>
                                    @endif
                                    @if ($cfg->isRegisteredWithFocus())
                                        <flux:checkbox wire:click="toggleReceivedNfe({{ $cfg->id }})" :checked="(bool) $cfg->received_nfe_enabled" />
                                    @else
                                        <span class="text-xs text-neutral-400">Registre na Focus primeiro</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- Modal: regra de embalagem --}}
    <flux:modal name="rule-form" class="max-w-md">
        <div class="space-y-4 p-4">
            <h3 class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">
                {{ $editingRuleId ? 'Editar regra' : 'Nova regra de embalagem' }}
            </h3>
            <div class="space-y-3">
                <div>
                    <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Insumo *</label>
                    <flux:select wire:model="rule_stock_item_id">
                        <flux:select.option value="">— Selecione —</flux:select.option>
                        @foreach ($stockItems as $item)
                            <flux:select.option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</flux:select.option>
                        @endforeach
                    </flux:select>
                    @error('rule_stock_item_id') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <flux:input wire:model="rule_quantity" label="Quantidade *" type="number" step="0.001" min="0.001" />
                    @error('rule_quantity') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Contexto *</label>
                    <flux:select wire:model="rule_context">
                        <flux:select.option value="always">Sempre</flux:select.option>
                        <flux:select.option value="to_go">Viagem</flux:select.option>
                        <flux:select.option value="dine_in">Salão</flux:select.option>
                    </flux:select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial (vazio = todas)</label>
                    <flux:select wire:model="rule_branch_id">
                        <flux:select.option value="">Todas as filiais</flux:select.option>
                        @foreach ($branches as $branch)
                            <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            </div>
            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" x-on:click="$flux.modal('rule-form').close()">Cancelar</flux:button>
                <flux:button wire:click="saveRule" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="saveRule">Salvar</span>
                    <span wire:loading wire:target="saveRule">Salvando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>

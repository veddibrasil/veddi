@php
    $credential = $this->credentialData;
    $statusBadge = [
        'sent' => ['green', 'Entregue'],
        'pending' => ['amber', 'Na fila'],
        'failed' => ['red', 'Falhou'],
    ];
@endphp

<div class="w-full space-y-6">
    <x-admin.unsaved-guard :save="['saveWebhook', 'selectBranch']" />
    <x-admin.page-header
        :back-route="route('admin.integrations.index')"
        back-label="Voltar para integrações"
        title="API de pedidos (WhatsApp)"
        description="Cada filial tem sua própria chave. O bot de WhatsApp usa a chave da filial que atende — sem precisar informar branch_id em cada chamada." />

    <x-admin.flash-status :hide-in-setup="false" />
    <x-admin.flash-error />

    {{-- Seletor de filial --}}
    @if($this->branches->count() > 1)
    <x-admin.form-card padding="p-4">
        <div class="flex flex-wrap items-center gap-3">
            <span class="text-sm font-medium text-neutral-700 dark:text-neutral-300">Filial:</span>
            @foreach($this->branches as $branch)
                <flux:button
                    size="sm"
                    :variant="$selectedBranchId === $branch->id ? 'primary' : 'ghost'"
                    :disabled="$selectedBranchId === $branch->id"
                    data-saved-webhook="{{ $credential['webhook_url'] ?? '' }}"
                    x-on:click.capture="if ($wire.webhookUrl.trim() !== $el.dataset.savedWebhook && !confirm('Descartar a alteração do webhook e trocar de filial?')) { $event.stopImmediatePropagation(); $event.preventDefault() }"
                    wire:click="selectBranch({{ $branch->id }})"
                    class="max-w-full !h-auto min-h-8 whitespace-normal text-left max-sm:min-h-11"
                >
                    {{ $branch->name }}
                </flux:button>
            @endforeach
        </div>
    </x-admin.form-card>
    @endif

    {{-- Chave --}}
    <x-admin.form-card padding="p-6 space-y-5">
        <div class="flex items-start justify-between gap-4">
            <div class="min-w-0">
                <h2 class="font-semibold text-neutral-800 dark:text-neutral-100">Chave de acesso</h2>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    Chave da filial <strong>{{ $this->branches->firstWhere('id', $selectedBranchId)?->name }}</strong>.
                    Envie no header <code class="font-mono break-words">Authorization: Bearer …</code> de cada chamada.
                    A filial já é identificada pela chave — não é preciso informar <code class="font-mono">branch_id</code>.
                </p>
            </div>
            @if($credential)
                <flux:badge color="green" class="shrink-0">Ativa</flux:badge>
            @else
                <flux:badge color="zinc" class="shrink-0">Sem chave</flux:badge>
            @endif
        </div>

        @if($plainToken)
            <x-admin.alert variant="warning" icon="key" heading="Copie a chave agora" role="alert">
                Ela não aparece de novo. Guarde no sistema externo como segredo; quem tiver a chave consegue criar pedidos na sua loja.
            </x-admin.alert>
            <x-admin.copy-field label="Chave da API" :value="$plainToken" data-test="api-plain-token" />
        @endif

        @if($credential)
            <dl class="grid gap-3 text-sm sm:grid-cols-3">
                <div>
                    <dt class="text-neutral-500 dark:text-neutral-400">Começa com</dt>
                    <dd class="font-mono text-neutral-800 dark:text-neutral-100">{{ $credential['key_prefix'] }}…</dd>
                </div>
                <div>
                    <dt class="text-neutral-500 dark:text-neutral-400">Criada em</dt>
                    <dd class="text-neutral-800 dark:text-neutral-100">{{ $credential['created_at']?->format('d/m/Y H:i') }}</dd>
                </div>
                <div>
                    <dt class="text-neutral-500 dark:text-neutral-400">Último uso</dt>
                    <dd class="text-neutral-800 dark:text-neutral-100">{{ $credential['last_used_at']?->format('d/m/Y H:i') ?? 'Nunca usada' }}</dd>
                </div>
            </dl>
        @endif

        <div class="flex flex-wrap gap-2">
            @if($credential)
                <flux:button wire:click="generate" wire:target="generate"
                    wire:confirm="Gerar uma chave nova? A atual para de funcionar na hora e o sistema externo precisa receber a nova.">
                    Gerar chave nova
                </flux:button>
                <flux:button wire:click="revoke" wire:target="revoke" variant="ghost" class="text-red-600 dark:text-red-400"
                    wire:confirm="Revogar a chave? O sistema externo deixa de acessar a loja e de criar pedidos.">
                    Revogar chave
                </flux:button>
            @else
                <flux:button wire:click="generate" wire:target="generate" variant="primary">Gerar chave</flux:button>
            @endif
        </div>
    </x-admin.form-card>

    {{-- Webhook --}}
    <x-admin.form-card padding="p-6 space-y-5">
        <div>
            <h2 class="font-semibold text-neutral-800 dark:text-neutral-100">Webhook</h2>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                Avisamos o sistema externo a cada etapa do pedido (aceito, em preparo, saiu para entrega, cancelado…) e quando o cardápio, um cupom ou a loja mudam. Cada envio é assinado com HMAC-SHA256 no header <code class="font-mono">X-Veddi-Signature</code>.
            </p>
        </div>

        <form wire:submit="saveWebhook" class="space-y-3">
            <flux:input wire:model="webhookUrl" label="URL do webhook (https)" placeholder="https://seu-sistema.com/webhooks/veddi" :disabled="! $credential" />
            <div class="flex flex-wrap gap-2">
                <flux:button type="submit" variant="primary" wire:target="saveWebhook" :disabled="! $credential">Salvar webhook</flux:button>
                @if($credential['webhook_url'] ?? null)
                    <flux:button type="button" wire:click="sendPing" wire:target="sendPing">Testar conexão</flux:button>
                    <flux:button type="button" wire:click="rotateSecret" wire:target="rotateSecret" variant="ghost"
                        wire:confirm="Gerar um segredo novo? O atual deixa de valer e as assinaturas só conferem com o novo.">
                        Gerar segredo novo
                    </flux:button>
                @endif
            </div>
        </form>

        @if($plainSecret)
            <x-admin.alert variant="warning" icon="key" heading="Copie o segredo do webhook agora" role="alert">
                Use para conferir a assinatura de cada envio. Ele não aparece de novo.
            </x-admin.alert>
            <x-admin.copy-field label="Segredo do webhook" :value="$plainSecret" data-test="api-plain-secret" />
        @endif
    </x-admin.form-card>

    {{-- Documentação --}}
    <x-admin.form-card padding="p-6 space-y-4">
        <h2 class="font-semibold text-neutral-800 dark:text-neutral-100">Para o desenvolvedor do sistema externo</h2>
        <x-admin.copy-field label="Endereço da API" :value="$baseUrl" />
        <x-admin.copy-field label="Servidor MCP (para agentes de IA)" :value="$mcpUrl" />
        <div class="flex flex-wrap gap-2">
            <flux:button :href="$docsUrl" target="_blank" icon="book-open">Documentação</flux:button>
            <flux:button :href="$openapiUrl" target="_blank" variant="ghost" icon="document-text">OpenAPI (YAML)</flux:button>
        </div>
    </x-admin.form-card>

    {{-- Envios --}}
    <x-admin.form-card padding="p-6 space-y-4">
        <div class="flex items-center justify-between gap-4">
            <h2 class="font-semibold text-neutral-800 dark:text-neutral-100">Últimos envios do webhook</h2>
            <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="refreshDeliveries" wire:target="refreshDeliveries">Atualizar</flux:button>
        </div>

        @if($this->deliveries->isEmpty())
            <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum envio ainda.</p>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="text-left text-neutral-500 dark:text-neutral-400">
                        <tr>
                            <th class="py-2 pr-4 font-medium">Quando</th>
                            <th class="py-2 pr-4 font-medium">Evento</th>
                            <th class="py-2 pr-4 font-medium">Pedido</th>
                            <th class="py-2 pr-4 font-medium">Situação</th>
                            <th class="py-2 pr-4 font-medium">Tentativas</th>
                            <th class="py-2 font-medium"><span class="sr-only">Ações</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach($this->deliveries as $delivery)
                            @php([$color, $label] = $statusBadge[$delivery->status] ?? ['zinc', $delivery->status])
                            <tr wire:key="delivery-{{ $delivery->id }}">
                                <td data-label="Quando" class="py-2 pr-4 whitespace-nowrap">{{ $delivery->created_at?->format('d/m H:i:s') }}</td>
                                <td data-label="Evento" class="py-2 pr-4 font-mono">{{ $delivery->event }}</td>
                                <td data-label="Pedido" class="py-2 pr-4">
                                    @if($delivery->order_id)
                                        <a href="{{ route('admin.orders.show', $delivery->order_id) }}" class="font-medium text-brand-600 hover:underline dark:text-brand-400" wire:navigate>#{{ $delivery->order_id }}</a>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td data-label="Situação" class="py-2 pr-4">
                                    <flux:badge size="sm" :color="$color">{{ $label }}</flux:badge>
                                    @if($delivery->response_code)
                                        <span class="ml-1 text-xs text-neutral-500">HTTP {{ $delivery->response_code }}</span>
                                    @endif
                                    @if($delivery->status !== 'sent' && $delivery->last_error)
                                        <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ $delivery->last_error }}</p>
                                    @endif
                                </td>
                                <td data-label="Tentativas" class="py-2 pr-4">{{ $delivery->attempts }}</td>
                                <td class="py-2 text-right">
                                    @if($delivery->status === 'failed')
                                        <flux:button size="sm" wire:click="retry({{ $delivery->id }})" wire:target="retry({{ $delivery->id }})">Reenviar</flux:button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-admin.form-card>
</div>

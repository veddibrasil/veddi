<div class="w-full space-y-6">
    <x-admin.page-header title="Notas Fiscais" description="NF-e e NFC-e já emitidas: consultar, imprimir, cancelar ou reemitir." />

    @if(session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 rounded-lg px-4 py-3 text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 text-red-700 rounded-lg px-4 py-3 text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    @if($canIssue)
        <flux:dropdown>
            <flux:button icon:trailing="chevron-down">Ações fiscais</flux:button>
            <flux:menu>
                <flux:menu.item wire:click="openInvalidation">Inutilizar numeração de NF-e</flux:menu.item>
            </flux:menu>
        </flux:dropdown>
    @endif
    <p class="text-sm text-neutral-500 dark:text-neutral-400">
        Histórico das notas emitidas.
        {{-- Controle de notas e exportação exigem fiscal.view; quem só emite cairia em 403. --}}
        @if($canView)
            Para emitir notas de pedidos sem nota ou com erro, use o
            <a href="{{ route('admin.fiscal.control') }}" class="text-brand-700 underline dark:text-brand-400" wire:navigate>Controle de notas</a>.
        @endif
    </p>
    {{-- Filters --}}
    @if($canView)
        <details class="rounded-xl border px-4 dark:border-zinc-700">
            <summary class="cursor-pointer py-3 font-medium">Lote mensal para o escritório</summary>
            <livewire:admin.fiscal.monthly-export />
        </details>
    @endif

    <section class="space-y-4 rounded-xl border border-neutral-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-800" aria-labelledby="notes-filters-title">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h2 id="notes-filters-title" class="font-semibold text-neutral-800 dark:text-neutral-100">Filtrar notas</h2>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $notes->total() }} {{ $notes->total() === 1 ? 'nota encontrada' : 'notas encontradas' }}
                </p>
            </div>
            @if($hasFilters)
                <flux:button wire:click="clearFilters" variant="ghost" size="sm" icon="x-mark">Limpar filtros</flux:button>
            @endif
        </div>

        {{-- Busca em linha cheia no celular, com pedido e status lado a lado. --}}
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div class="col-span-2">
                <flux:input wire:model.live.debounce.300ms="search" label="Buscar" placeholder="Chave ou referência" icon="magnifying-glass" clearable />
            </div>
            <div class="min-w-0">
                <flux:input wire:model.live.debounce.300ms="orderNumber" label="Nº do pedido" placeholder="Número" clearable />
            </div>
            <flux:select wire:model.live="statusFilter" label="Status">
                <option value="">Todos</option>
                <option value="pending">Pendente</option>
                <option value="authorized">Autorizada</option>
                <option value="rejected">Rejeitada</option>
                <option value="cancelled">Cancelada</option>
                <option value="error">Erro</option>
            </flux:select>
        <details class="col-span-full rounded-lg border border-zinc-200 px-3 dark:border-zinc-700" @if ($customerDocument || $customerName || $modelFilter) open @endif>
            @php
                $criteria = collect([
                    filled($customerDocument) ? 'Documento informado' : null,
                    $customerName,
                    ['55' => 'NF-e', '65' => 'NFC-e'][$modelFilter] ?? null,
                ])->filter(fn ($value) => filled($value));
            @endphp
            <summary class="cursor-pointer py-3 text-sm font-medium">Mais filtros ({{ $criteria->count() }})
                @if ($criteria->isNotEmpty())
                    <span class="break-words font-normal">· {{ $criteria->implode(' · ') }}</span>
                @endif
            </summary>
            <div class="grid gap-3 pb-4 grid-cols-2 lg:grid-cols-4">
                <div class="col-span-2 sm:col-span-1">
                    <flux:input wire:model.live.debounce.300ms="customerDocument" label="CPF ou CNPJ" placeholder="Com ou sem pontuação" clearable />
                </div>
                <div class="col-span-2">
                    <flux:input wire:model.live.debounce.300ms="customerName" label="Cliente" placeholder="Nome do cliente" clearable />
                </div>
                <flux:select wire:model.live="modelFilter" label="Modelo">
                    <option value="">Todos</option><option value="55">NF-e</option><option value="65">NFC-e</option>
                </flux:select>
            </div>
        </details>
        </div>
    </section>

    {{-- Table --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
            <thead class="bg-neutral-50 dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Pedido</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Status</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Chave de Acesso</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Emitida em</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                @forelse($notes as $note)
                    @php
                        $statusColors = [
                            'pending'    => 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/40 dark:text-yellow-300',
                            'authorized' => 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
                            'rejected'   => 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
                            'cancelled'  => 'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-400',
                            'error'      => 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300',
                        ];
                        $statusLabels = [
                            'pending'    => 'Pendente',
                            'authorized' => 'Autorizada',
                            'rejected'   => 'Rejeitada',
                            'cancelled'  => 'Cancelada',
                            'error'      => 'Erro',
                        ];
                    @endphp
                    <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-750 transition-colors">
                        <td data-label="Pedido" class="px-4 py-3 text-sm text-neutral-700 dark:text-neutral-200">
                            @if($note->order && $canOpenOrders)
                                <a href="{{ route('admin.orders.show', $note->order) }}" class="tap font-medium hover:underline" wire:navigate>
                                    {{ $note->order->order_number }} · {{ $note->model_label }}
                                </a>
                            @elseif($note->order)
                                {{-- Quem só emite notas (sem orders.view) levaria 403 no pedido. --}}
                                <span class="font-medium">{{ $note->order->order_number }} · {{ $note->model_label }}</span>
                            @else
                                <span class="text-neutral-500 dark:text-neutral-400">—</span>
                            @endif
                        </td>
                        <td data-label="Status" class="px-4 py-3">
                            <span class="px-2 py-1 rounded-full text-xs font-medium {{ $statusColors[$note->status] ?? '' }}">
                                {{ $statusLabels[$note->status] ?? $note->status }}
                            </span>
                        </td>
                        <td data-label="Chave de Acesso" class="px-4 py-3 text-xs text-neutral-500 dark:text-neutral-400 font-mono">
                            <span class="block max-w-48 truncate" title="{{ $note->access_key }}">{{ $note->access_key ?? '—' }}</span>
                        </td>
                        <td data-label="Emitida em" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">
                            {{ $note->created_at->format('d/m/Y H:i') }}
                        </td>
                        <td class="px-4 py-3 text-right text-sm">
                            <div class="flex justify-end gap-2 flex-wrap">
                                @include('livewire.admin.fiscal._print-button', [
                                    'note' => $note,
                                    'class' => 'inline-flex min-h-8 max-sm:min-h-11 items-center rounded-md px-2 text-xs font-medium text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-900/20',
                                ])
                                @if($canIssue && $note->order_id && in_array($note->status, ['error', 'rejected']))
                                    <button type="button" wire:click="openReissueModal({{ $note->id }})" class="inline-flex min-h-8 max-sm:min-h-11 items-center rounded-md px-2 text-xs font-medium text-brand-700 hover:bg-brand-50 dark:text-brand-400 dark:hover:bg-brand-900/20">Reemitir</button>
                                @endif
                                @if($canIssue || $note->danfe_url || $note->xml_url || $note->error_message)
                                    <x-admin.row-menu label="Mais ações da nota">
                                        @if($canIssue)
                                            <flux:menu.item icon="arrow-path" wire:click="consult({{ $note->id }})">Consultar</flux:menu.item>
                                            @if($note->model === '55' && $note->status === 'authorized')
                                                <flux:menu.item icon="pencil-square" wire:click="openCorrection({{ $note->id }})">Carta de correção</flux:menu.item>
                                            @endif
                                        @endif
                                        @if($note->danfe_url)
                                            <flux:menu.item icon="document-text" :href="route('admin.fiscal.document', ['note' => $note->id, 'type' => 'danfe'])" target="_blank">DANFE</flux:menu.item>
                                        @endif
                                        @if($note->xml_url)
                                            <flux:menu.item icon="code-bracket" :href="route('admin.fiscal.document', ['note' => $note->id, 'type' => 'xml'])" target="_blank">XML</flux:menu.item>
                                        @endif
                                        @if($note->error_message)
                                            <flux:menu.item icon="exclamation-circle" wire:click="openErrorModal({{ $note->id }})">Ver erro</flux:menu.item>
                                        @endif
                                        @if($canIssue && $note->isCancellable())
                                            <flux:menu.item icon="x-circle" variant="danger" wire:click="openCancelModal({{ $note->id }})">Cancelar nota</flux:menu.item>
                                        @endif
                                    </x-admin.row-menu>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-sm text-neutral-500 dark:text-neutral-400">
                            Nenhuma nota fiscal encontrada.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if($notes->hasPages())
            <div class="px-4 py-3 border-t dark:border-zinc-700">
                {{ $notes->links() }}
            </div>
        @endif
    </div>

    {{-- Error detail modal --}}
    @if($showErrorModal && $errorNote)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div class="bg-white dark:bg-zinc-800 rounded-xl shadow-xl p-6 max-w-2xl w-full mx-4 max-h-[85vh] overflow-y-auto">
                <h3 class="text-lg font-semibold text-neutral-800 dark:text-neutral-100 mb-4">Detalhe do erro — Nota #{{ $errorNote->id }}</h3>

                <div class="space-y-4">
                    <div>
                        <h4 class="text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400 mb-1">Mensagem</h4>
                        <p class="text-sm text-red-600 dark:text-red-400 whitespace-pre-wrap">{{ $errorNote->error_message ?? '—' }}</p>
                    </div>

                    @if(!empty($errorNote->request_payload))
                        <div>
                            <h4 class="text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400 mb-1">Parâmetros enviados à Focus NFe</h4>
                            <pre class="text-xs bg-neutral-50 dark:bg-zinc-900 border dark:border-zinc-700 rounded-lg p-3 overflow-x-auto">{{ json_encode($errorNote->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </div>
                    @endif

                    @if(!empty($errorNote->raw_response))
                        <div>
                            <h4 class="text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400 mb-1">Resposta bruta da Focus NFe</h4>
                            <pre class="text-xs bg-neutral-50 dark:bg-zinc-900 border dark:border-zinc-700 rounded-lg p-3 overflow-x-auto">{{ json_encode($errorNote->raw_response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </div>
                    @endif

                    @if(empty($errorNote->request_payload) && empty($errorNote->raw_response))
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                            Sem parâmetros/resposta registrados para esta tentativa (falha ocorreu antes do envio à Focus NFe).
                        </p>
                    @endif
                </div>

                <div class="flex justify-end mt-6">
                    <flux:button wire:click="closeErrorModal" variant="ghost">Fechar</flux:button>
                </div>
            </div>
        </div>
    @endif

    {{-- Reissue modal --}}
    @if($showReissueModal && $reissueNote)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div class="max-h-[85vh] w-full max-w-lg space-y-4 overflow-y-auto rounded-xl bg-white p-6 shadow-xl dark:bg-zinc-800">
                <h3 class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">Reemitir nota fiscal</h3>

                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                    <dt class="text-neutral-500 dark:text-neutral-400">Pedido</dt>
                    <dd class="font-medium text-neutral-800 dark:text-neutral-100">{{ $reissueNote->order?->order_number ?? '—' }} · {{ $reissueNote->model_label }}</dd>
                    <dt class="text-neutral-500 dark:text-neutral-400">Última tentativa</dt>
                    <dd class="text-neutral-700 dark:text-neutral-200">{{ $reissueNote->created_at->format('d/m/Y H:i') }} · {{ $reissueNote->status === 'rejected' ? 'Rejeitada' : 'Erro' }}</dd>
                </dl>

                @include('livewire.admin.fiscal._issue-warnings', [
                    'errorMessage' => $reissueNote->error_message,
                    'sefazStatus' => $reissueNote->raw_response['status_sefaz'] ?? null,
                    'orderDate' => $reissueNote->order?->created_at,
                ])

                <p class="text-sm text-neutral-600 dark:text-neutral-300">
                    Uma nova tentativa de emissão será enviada à SEFAZ. Se a anterior já tiver sido processada, só o status é atualizado.
                </p>

                <div class="flex justify-end gap-3">
                    <flux:button wire:click="closeReissueModal" variant="ghost">Voltar</flux:button>
                    <flux:button wire:click="confirmReissue" wire:loading.attr="disabled" wire:target="confirmReissue" variant="primary">Reemitir nota</flux:button>
                </div>
            </div>
        </div>
    @endif

    @if($fiscalEvents->isNotEmpty())
        <details class="border rounded-xl p-4">
            <summary class="cursor-pointer">Histórico de eventos fiscais</summary>
            @foreach($fiscalEvents as $event)
                <p class="text-xs mt-2">#{{ $event->id }} · {{ ['correction' => 'Carta de correção', 'invalidation' => 'Inutilização', 'cancellation' => 'Cancelamento'][$event->type] ?? $event->type }} · {{ $event->status }} · {{ $event->created_at->format('d/m/Y H:i') }}</p>
                @if($canIssue && $event->status === 'pending')<button wire:click="consultEvent({{ $event->id }})" class="text-xs text-brand-700">Consultar evento</button>@endif
                <p class="text-xs text-neutral-500">{{ $event->data['response']['mensagem_sefaz'] ?? $event->data['response']['mensagem'] ?? $event->data['error'] ?? '' }}</p>
            @endforeach
        </details>
    @endif
    @if($showCorrectionModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div class="bg-white dark:bg-zinc-800 rounded-xl p-6 w-full max-w-lg space-y-3">
                <h2 class="font-semibold">Carta de correção da NF-e</h2>
                <p class="text-xs text-neutral-500">Use apenas para alterações permitidas. Mudanças de valores, impostos e identidade do destinatário exigem outro procedimento fiscal.</p>
                <flux:textarea wire:model="correctionText" label="Correção" rows="4" />
                <flux:button wire:click="$set('showCorrectionModal', false)">Voltar</flux:button>
                <flux:button wire:click="confirmCorrection" wire:loading.attr="disabled" variant="primary">Enviar correção</flux:button>
            </div>
        </div>
    @endif
    @if($showInvalidationModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div class="bg-white dark:bg-zinc-800 rounded-xl p-6 w-full max-w-lg space-y-3">
                <h2 class="font-semibold">Inutilizar numeração de NF-e</h2>
                <flux:select wire:model="invalidationConfigId" label="Emitente">
                    <option value="">Selecione</option>
                    @foreach($emitterConfigs as $emitter)<option value="{{ $emitter->id }}">{{ $emitter->branch?->name }} · {{ $emitter->branch?->cnpj }}</option>@endforeach
                </flux:select>
                @foreach(['serie' => 'Série', 'numero_inicial' => 'Número inicial', 'numero_final' => 'Número final', 'justificativa' => 'Justificativa'] as $field => $label)
                    <flux:input wire:model="invalidation.{{ $field }}" :label="$label" />
                    @error($field) <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                @endforeach
                <flux:button wire:click="$set('showInvalidationModal', false)">Voltar</flux:button>
                <flux:button wire:click="confirmInvalidation" wire:loading.attr="disabled" variant="danger">Confirmar inutilização</flux:button>
            </div>
        </div>
    @endif

    {{-- Cancel modal --}}
    @if($showCancelModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50">
            <div class="bg-white dark:bg-zinc-800 rounded-xl shadow-xl p-6 max-w-md w-full mx-4">
                <h3 class="text-lg font-semibold text-neutral-800 dark:text-neutral-100 mb-4">Cancelar Nota Fiscal</h3>
                <p class="text-sm text-neutral-500 dark:text-neutral-400 mb-4">
                    Informe a justificativa do cancelamento (mínimo 15 caracteres, conforme exigência da SEFAZ).
                </p>
                <flux:textarea wire:model="cancelJustification" label="Justificativa" rows="3" placeholder="Descreva o motivo do cancelamento..." />
                <div class="flex justify-end gap-3 mt-4">
                    <flux:button wire:click="closeCancelModal" variant="ghost">Voltar</flux:button>
                    <flux:button wire:click="confirmCancel" variant="danger">Confirmar Cancelamento</flux:button>
                </div>
            </div>
        </div>
    @endif
</div>

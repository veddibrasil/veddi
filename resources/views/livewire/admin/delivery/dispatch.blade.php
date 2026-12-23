<div class="space-y-6" wire:poll.20s.visible
    x-on:scroll-to-driver-form.window="$nextTick(() => { const el = document.getElementById('driver-form-card'); el?.scrollIntoView({ behavior: 'smooth', block: 'start' }); el?.querySelector('input')?.focus(); })">
    <x-admin.unsaved-guard
        :dirty-on="['editDriver']"
        :save="['saveDriver', 'cancelEdit', 'closeShift', 'sendRun', 'updatedBranchId']"
        :ignore="['branchId', 'ids', 'driverId', 'advances']"
    />
    <x-admin.page-header title="Despacho" description="Monte rotas de até {{ \App\Services\Delivery\DispatchService::MAX_STOPS }} entregas, acompanhe quem está na rua e feche o acerto do entregador." />

    <x-admin.flash-status />

    @if (! $branch)
        <x-admin.empty-state title="Nenhuma filial com o módulo Entregas" icon="truck">
            Contrate o módulo Entregas na filial (Faturamento → Módulos) para usar o despacho.
            @if ($canManageBilling ?? false)
                <x-slot:action>
                    <x-admin.button :href="route('admin.billing')" wire:navigate>Ir para Faturamento</x-admin.button>
                </x-slot:action>
            @endif
        </x-admin.empty-state>
    @else
        @if ($branches->count() > 1)
            <div class="max-w-sm" data-unsaved-ignore data-setup-hide>
                <flux:select wire:model.live="branchId" label="Filial">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            </div>
        @endif

        @if ($externalQuote && $externalQuoteOrderId)
            <div role="region" aria-live="polite" class="rounded-xl border border-brand-300 bg-brand-50/60 p-4 flex flex-wrap items-center justify-between gap-3 dark:border-brand-700 dark:bg-brand-950/30">
                <div class="text-sm">
                    <strong>Cotação de entrega parceira ({{ $orders->firstWhere('id', $externalQuoteOrderId)?->displayNumber() ?? 'pedido' }}):</strong>
                    <span class="num font-semibold">R$ {{ number_format(($externalQuote['fee_cents'] ?? 0) / 100, 2, ',', '.') }}</span>
                    · Coleta em {{ $externalQuote['eta_pickup_minutes'] ?? 10 }} min · Entrega em {{ $externalQuote['eta_delivery_minutes'] ?? 30 }} min
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:button variant="ghost" wire:click="cancelExternalQuote">Cancelar</flux:button>
                    <x-admin.button wire:click="confirmExternalDelivery" wire:confirm="Confirmar chamada de entregador parceiro por R$ {{ number_format(($externalQuote['fee_cents'] ?? 0) / 100, 2, ',', '.') }}?" wire:loading.attr="disabled" wire:target="confirmExternalDelivery">
                        <span wire:loading.remove wire:target="confirmExternalDelivery">Chamar entregador parceiro</span>
                        <span wire:loading wire:target="confirmExternalDelivery">Chamando...</span>
                    </x-admin.button>
                </div>
            </div>
        @endif

        @if ($externalDeliveries->isNotEmpty())
            @php $extLabels = ['requested' => 'Procurando entregador', 'driver_assigned' => 'Entregador a caminho da loja', 'picked_up' => 'Em rota de entrega']; @endphp
            <x-admin.form-card title="Entregas com parceiro ({{ $externalDeliveries->count() }})">
                <ul class="divide-y divide-neutral-200 dark:divide-zinc-700" data-unsaved-ignore>
                    @foreach ($externalDeliveries as $ext)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-3 text-sm" wire:key="ext-{{ $ext->id }}">
                            <span class="min-w-0">
                                <a class="font-medium text-brand-700 underline-offset-2 hover:underline dark:text-brand-300" href="{{ route('admin.orders.show', $ext->order_id) }}" wire:navigate>{{ $this->orderLabel($ext->order) }}</a>
                                <span class="text-neutral-600 dark:text-neutral-400">· {{ $extLabels[$ext->status] ?? $ext->status }}@if ($ext->driver_name) · {{ $ext->driver_name }}@endif</span>
                                @if (($ext->raw_meta['simulated'] ?? false))
                                    <flux:badge size="sm" color="amber">Simulado</flux:badge>
                                @endif
                                <span class="block text-xs text-neutral-600 dark:text-neutral-400">Frete do parceiro: {{ \App\Support\Money::format((int) ($ext->final_fee_cents ?? $ext->quoted_fee_cents)) }}</span>
                            </span>
                            <span class="flex flex-wrap items-center gap-2">
                                @if ($ext->tracking_url && preg_match('#^https?://#i', $ext->tracking_url))
                                    <a href="{{ $ext->tracking_url }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center text-brand-700 underline-offset-2 hover:underline sm:min-h-8 dark:text-brand-300">Acompanhar</a>
                                @endif
                                <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="cancelExternalDelivery({{ $ext->id }})" wire:confirm="Cancelar a entrega com o parceiro?">Cancelar</flux:button>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </x-admin.form-card>
        @endif

        <div class="grid gap-6 lg:grid-cols-2">
            {{-- Prontos para sair --}}
            <x-admin.form-card title="Prontos para sair ({{ $orders->count() }})">
                @if ($orders->isEmpty())
                    <x-admin.empty-state title="Nenhum pedido de entrega pronto" icon="check-circle">
                        Quando a cozinha marcar um pedido de entrega como pronto, ele aparece aqui.
                    </x-admin.empty-state>
                @else
                    @if ($canSuggest)
                        <flux:button icon="sparkles" class="max-sm:min-h-11" wire:click="suggestGroup" wire:loading.attr="disabled" wire:target="suggestGroup">
                            <span wire:loading.remove wire:target="suggestGroup">Agrupar pedidos próximos</span>
                            <span wire:loading wire:target="suggestGroup">Agrupando...</span>
                        </flux:button>
                    @endif

                    <ul class="divide-y divide-neutral-200 dark:divide-zinc-700" data-test="ready-orders" data-unsaved-ignore>
                        @foreach ($orders as $order)
                            <li wire:key="ready-order-{{ $order->id }}">
                                <label class="flex cursor-pointer items-start gap-3 py-3">
                                    <input type="checkbox" wire:model.live="ids" value="{{ $order->id }}" class="mt-1 size-5 rounded border-neutral-400 text-brand-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:border-zinc-500 dark:bg-zinc-800" />
                                    <span class="min-w-0 flex-1 text-sm">
                                        <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ $order->displayNumber() }}</span>
                                        <span class="block truncate text-neutral-600 dark:text-neutral-400">{{ $order->deliveryFullAddress() ?: 'Endereço não informado' }}</span>
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">Pronto {{ $order->ready_at?->diffForHumans() ?? 'agora' }}</span>
                                    </span>
                                </label>
                                @if ($externalEnabled)
                                    <div class="pb-3 pl-8">
                                        <button type="button" wire:click="quoteExternalDelivery({{ $order->id }})" wire:loading.attr="disabled" wire:target="quoteExternalDelivery({{ $order->id }})"
                                            class="inline-flex min-h-11 items-center gap-1 rounded-lg border border-neutral-300 px-3 text-sm font-medium text-neutral-800 hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 sm:min-h-9 dark:border-zinc-600 dark:text-neutral-100 dark:hover:bg-zinc-800">
                                            <span wire:loading.remove wire:target="quoteExternalDelivery({{ $order->id }})">Cotar entregador parceiro</span>
                                            <span wire:loading wire:target="quoteExternalDelivery({{ $order->id }})">Cotando...</span>
                                        </button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                    @error('ids')
                        <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror

                    @php
                        $available = $drivers->where('active', true)->where('status', 'available');
                    @endphp
                    @if ($available->isEmpty())
                        <p class="text-sm text-neutral-600 dark:text-neutral-400">Nenhum entregador disponível agora. Cadastre um abaixo ou aguarde quem está em rota.</p>
                    @else
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-end" data-unsaved-ignore>
                            <div class="flex-1">
                                <flux:select wire:model="driverId" label="Entregador">
                                    <option value="0">Selecione</option>
                                    @foreach ($available as $d)
                                        <option value="{{ $d->id }}">{{ $d->name }}{{ $d->user_id ? '' : ' (avulso)' }}</option>
                                    @endforeach
                                </flux:select>
                            </div>
                            <x-admin.button icon="truck" class="max-sm:min-h-11" wire:click="sendRun" wire:loading.attr="disabled" wire:target="sendRun" :disabled="empty($ids)">
                                <span wire:loading.remove wire:target="sendRun">Despachar rota{{ count($ids) ? ' ('.count($ids).')' : '' }}</span>
                                <span wire:loading wire:target="sendRun">Despachando...</span>
                            </x-admin.button>
                        </div>
                        @error('driverId')
                            <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    @endif
                @endif
            </x-admin.form-card>

            {{-- Na rua --}}
            <x-admin.form-card title="Na rua ({{ $openRuns->count() }})">
                @error('stop')
                    <div role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-700 dark:bg-red-900/30 dark:text-red-400">{{ $message }}</div>
                @enderror
                @forelse ($openRuns as $run)
                    @php
                        $driver = $drivers->firstWhere('id', $run->driver_id);
                        $firstOpenStop = $run->stops->whereIn('status', \App\Models\DeliveryRunStop::OPEN_STATUSES)->first();
                    @endphp
                    <div wire:key="run-{{ $run->id }}" class="rounded-lg border border-neutral-200 p-3 dark:border-zinc-700" data-test="open-run">
                        <div class="flex items-center justify-between gap-2 text-sm">
                            <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ $driver?->name ?? 'Entregador removido' }}</span>
                            <span class="text-xs text-neutral-500 dark:text-neutral-400">saiu {{ $run->dispatched_at?->format('H:i') }}@if ((float) $run->total_distance_km > 0) · {{ number_format((float) $run->total_distance_km, 1, ',', '.') }} km @endif</span>
                        </div>
                        <ol class="mt-2 space-y-2">
                            @foreach ($run->stops as $stop)
                                @php
                                    $isFirstOpen = $firstOpenStop?->is($stop) ?? false;
                                    $isCancelled = (bool) $stop->order?->isClosed();
                                @endphp
                                <li wire:key="stop-{{ $stop->id }}" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                                    <span class="min-w-0 flex-1">
                                        <span class="flex flex-wrap items-center gap-1.5">
                                            <a class="tap font-medium text-brand-600 underline-offset-2 hover:underline dark:text-brand-300" href="{{ route('admin.orders.show', $stop->order_id) }}" wire:navigate>{{ $this->orderLabel($stop->order) }}</a>
                                            <span class="text-neutral-600 dark:text-neutral-400">· {{ ['pending' => 'Na fila', 'en_route' => 'Chegou no local', 'delivered' => 'Entregue', 'failed' => 'Não entregue'][$stop->status] ?? $stop->status }}</span>
                                            @if ($isCancelled && in_array($stop->status, \App\Models\DeliveryRunStop::OPEN_STATUSES, true))
                                                <flux:badge size="sm" color="red">Cancelado</flux:badge>
                                            @endif
                                        </span>
                                        @if ($stop->order && ($stopAddress = $stop->order->deliveryFullAddress()))
                                            <span class="block break-words text-xs text-neutral-600 dark:text-neutral-300">{{ $stopAddress }}</span>
                                        @endif
                                    </span>
                                    @if ($driver && $isFirstOpen)
                                        @if (! $driver->user_id)
                                            <div class="flex flex-wrap gap-1.5">
                                                @if ($isCancelled)
                                                    <flux:button class="max-sm:min-h-11" wire:click="completeStop({{ $driver->id }}, {{ $stop->id }})" wire:confirm="Registrar o retorno do pedido cancelado {{ $this->orderLabel($stop->order) }}?" wire:loading.attr="disabled" wire:target="completeStop({{ $driver->id }}, {{ $stop->id }})">Registrar retorno</flux:button>
                                                @else
                                                    <flux:button class="max-sm:min-h-11" wire:click="completeStop({{ $driver->id }}, {{ $stop->id }})" wire:confirm="Confirmar que {{ $driver->name }} entregou o pedido {{ $this->orderLabel($stop->order) }}?" wire:loading.attr="disabled" wire:target="completeStop({{ $driver->id }}, {{ $stop->id }})">Marcar entregue</flux:button>
                                                    <flux:button class="max-sm:min-h-11" variant="ghost" wire:click="failStop({{ $driver->id }}, {{ $stop->id }})" wire:confirm="Registrar que {{ $driver->name }} não conseguiu entregar o pedido {{ $this->orderLabel($stop->order) }}?" wire:loading.attr="disabled" wire:target="failStop({{ $driver->id }}, {{ $stop->id }})">Registrar falha</flux:button>
                                                @endif
                                            </div>
                                        @else
                                            <flux:button size="sm" variant="ghost" class="max-sm:min-h-11 text-red-700! dark:text-red-400!" wire:click="forceFailStop({{ $driver->id }}, {{ $stop->id }})" wire:confirm="Encerrar esta parada por contingência? Use apenas se {{ $driver->name }} perdeu acesso ao app ou não consegue finalizar." wire:loading.attr="disabled" wire:target="forceFailStop({{ $driver->id }}, {{ $stop->id }})">Encerrar parada</flux:button>
                                        @endif
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @empty
                    <x-admin.empty-state title="Nenhuma rota em andamento" icon="map" />
                @endforelse

                @if ($failures->isNotEmpty())
                    <div class="space-y-2 border-t border-neutral-200 pt-4 dark:border-zinc-700">
                        <h3 class="text-sm font-semibold text-red-700 dark:text-red-400">Não entregues ({{ $failures->count() }})</h3>
                        @foreach ($failures as $stop)
                            <div wire:key="failure-{{ $stop->id }}" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm dark:border-red-800 dark:bg-red-900/20" data-test="failed-stop">
                                <p>
                                    <a class="tap font-medium text-brand-600 underline-offset-2 hover:underline dark:text-brand-300" href="{{ route('admin.orders.show', $stop->order_id) }}" wire:navigate>{{ $this->orderLabel($stop->order) }}</a>
                                    · {{ $stop->run?->driver?->name }}
                                </p>
                                <p class="text-neutral-700 dark:text-neutral-300">{{ $stop->failure_reason ?: 'Sem motivo informado.' }}</p>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @if ($stop->order && $stop->order->status === 'out_for_delivery' && ! $stop->order->isMarketplaceOrder())
                                        <flux:button class="max-sm:min-h-11" wire:click="resolveFailure({{ $stop->id }}, true)" wire:loading.attr="disabled" wire:target="resolveFailure({{ $stop->id }}, true)">Devolver à fila</flux:button>
                                    @endif
                                    <flux:button class="max-sm:min-h-11" variant="ghost" wire:click="resolveFailure({{ $stop->id }}, false)" wire:confirm="Marcar a ocorrência como tratada? O pedido não volta para a fila." wire:loading.attr="disabled" wire:target="resolveFailure({{ $stop->id }}, false)">Marcar tratada</flux:button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-admin.form-card>
        </div>

        {{-- Entregadores e acerto --}}
        <x-admin.form-card title="Entregadores e acerto">
            @error('drivers')
                <div role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-700 dark:bg-red-900/30 dark:text-red-400">{{ $message }}</div>
            @enderror
            @if ($drivers->isEmpty())
                <x-admin.empty-state title="Nenhum entregador cadastrado" icon="user-plus">
                    Cadastre abaixo. Ligue a um usuário com o papel Entrega para ele usar o app em /entregador; sem usuário, o despacho marca a entrega.
                </x-admin.empty-state>
            @else
                <div class="overflow-x-auto" data-unsaved-ignore>
                    <table class="table-stack w-full text-sm">
                        <thead class="text-left text-xs uppercase text-neutral-500 dark:text-neutral-400">
                            <tr>
                                <th class="py-2 pr-3">Entregador</th>
                                <th class="py-2 pr-3">Situação</th>
                                <th class="py-2 pr-3 text-right">A acertar</th>
                                <th class="py-2 pr-3">Vales (R$)</th>
                                <th class="py-2 text-right"><span class="sr-only">Ações</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                            @foreach ($drivers as $d)
                                @php
                                    $due = $pending->get($d->id);
                                    $fixedCents = ($due && in_array($d->payout_model, ['shift_fixed', 'hybrid'], true)) ? (int) $d->payout_fixed_cents : 0;
                                    $grossDueCents = $due ? ((int) $due->fees + $fixedCents) : 0;
                                    $financeConfirmNote = ($hasFinanceModule ?? false)
                                        ? ' As rotas concluídas viram uma conta a pagar no financeiro.'
                                        : '';
                                @endphp
                                <tr wire:key="driver-{{ $d->id }}">
                                    <td data-label="Entregador" class="py-2 pr-3">
                                        <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ $d->name }}</span>
                                        <span class="block text-xs text-neutral-600 dark:text-neutral-400">{{ \App\Models\DeliveryDriver::VEHICLES[$d->vehicle_type] ?? $d->vehicle_type }} · {{ $d->user ? 'app: '.$d->user->name : 'avulso' }}</span>
                                    </td>
                                    <td data-label="Situação" class="py-2 pr-3">
                                        @if ($d->active)
                                            {{ $d->statusLabel() }}
                                        @else
                                            <flux:badge size="sm" color="zinc">Inativo</flux:badge>
                                        @endif
                                    </td>
                                    <td data-label="A acertar" @class(['py-2 pr-3 text-right num', 'max-sm:hidden' => ! $due])>
                                        @if ($due)
                                            {{ $due->runs }} {{ $due->runs === 1 ? 'rota' : 'rotas' }} · {{ \App\Support\Money::format($grossDueCents) }}
                                        @else
                                            <span class="text-neutral-500">—</span>
                                        @endif
                                    </td>
                                    <td data-label="Vales (R$)" @class(['py-2 pr-3', 'max-sm:hidden' => ! $due])>
                                        @if ($due)
                                            <flux:input size="sm" inputmode="decimal" placeholder="0,00" wire:model="advances.{{ $d->id }}" aria-label="Vales de {{ $d->name }}" class="max-w-28" />
                                            @error('advances.'.$d->id)
                                                <p role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                                            @enderror
                                        @endif
                                    </td>
                                    <td data-label="Ações" class="py-2 text-right">
                                        <div class="flex flex-wrap items-center justify-end gap-2">
                                            @if ($due)
                                                <x-admin.button class="max-sm:min-h-11" wire:click="closeShift({{ $d->id }})" wire:confirm="Fechar o acerto de {{ $d->name }} ({{ \App\Support\Money::format($grossDueCents) }} bruto)?{{ $financeConfirmNote }}" wire:loading.attr="disabled" wire:target="closeShift({{ $d->id }})">
                                                    <span wire:loading.remove wire:target="closeShift({{ $d->id }})">Fechar acerto</span>
                                                    <span wire:loading wire:target="closeShift({{ $d->id }})">Fechando...</span>
                                                </x-admin.button>
                                            @endif
                                            <flux:dropdown align="end">
                                                <flux:button variant="ghost" icon="ellipsis-horizontal" class="max-sm:min-h-11" aria-label="Ações de {{ $d->name }}" />
                                                <flux:menu>
                                                    <flux:menu.item icon="pencil-square" wire:click="editDriver({{ $d->id }})">Editar</flux:menu.item>
                                                    @if ($d->active)
                                                        <flux:menu.item icon="no-symbol" variant="danger" wire:click="toggleDriver({{ $d->id }})" wire:confirm="Desativar {{ $d->name }}? Ele deixa de aparecer para despacho.">Desativar</flux:menu.item>
                                                    @else
                                                        <flux:menu.item icon="check-circle" wire:click="toggleDriver({{ $d->id }})">Ativar</flux:menu.item>
                                                    @endif
                                                </flux:menu>
                                            </flux:dropdown>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($settlements->isNotEmpty())
                <details class="text-sm" wire:ignore.self>
                    <summary class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg font-medium text-neutral-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:text-neutral-300">
                        Últimos acertos ({{ $settlements->count() }})
                    </summary>
                    <ul class="mt-2 space-y-1 text-neutral-700 dark:text-neutral-300">
                        @foreach ($settlements as $s)
                            <li wire:key="settlement-{{ $s->id }}">
                                {{ $s->created_at->format('d/m H:i') }} · {{ $s->driver?->name }} · {{ $s->deliveries_count }} entrega(s) · bruto {{ \App\Support\Money::format($s->gross_cents) }} · vales {{ \App\Support\Money::format($s->advances_cents) }} · <strong>a pagar {{ \App\Support\Money::format($s->net_cents) }}</strong>
                                @if (($hasFinanceModule ?? false) && $s->net_cents > 0 && ! $s->finance_entry_id)
                                    <flux:badge size="sm" color="amber">Sem lançamento no Financeiro</flux:badge>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </x-admin.form-card>

        <div id="driver-form-card">
            <x-admin.form-card :title="$editingDriverId ? 'Editar entregador' : 'Cadastrar entregador'">
                <form class="grid items-end gap-4 md:grid-cols-3" wire:submit="saveDriver">
                    <flux:input label="Nome" wire:model="form.name" required />
                    <flux:input
                        label="Telefone"
                        wire:model="form.phone"
                        mask-dynamic="$input.replace(/\D/g,'').length <= 10 ? '(99) 9999-9999' : '(99) 99999-9999'"
                        inputmode="tel"
                        placeholder="(44) 99999-0000"
                        required
                    />
                    <flux:select label="Veículo" wire:model="form.vehicle_type">
                        @foreach (\App\Models\DeliveryDriver::VEHICLES as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select label="Usuário do app (papel Entrega)" wire:model="form.user_id" description="Com usuário, o entregador acompanha e conclui rotas pelo app em /entregador.">
                        <option value="">Sem app (avulso)</option>
                        @foreach ($users as $u)
                            <option value="{{ $u->id }}">{{ $u->name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select label="Forma de pagamento" wire:model.live="form.payout_model" description="Define como o acerto de cada turno será calculado.">
                        @foreach (\App\Models\DeliveryDriver::PAYOUT_MODELS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </flux:select>
                    @if (in_array($form['payout_model'], ['shift_fixed', 'hybrid'], true))
                        <flux:input label="Valor do turno (R$)" wire:model="form.payout_fixed" inputmode="decimal" placeholder="0,00" description="Valor fixo somado ao fechar o acerto do turno. Ex.: 60,00." />
                    @endif
                    @if (in_array($form['payout_model'], ['per_delivery', 'hybrid'], true))
                        <flux:input label="Por entrega (R$)" wire:model="form.payout_per_delivery" inputmode="decimal" placeholder="0,00" description="Valor pago por pedido entregue na rota. Ex.: 7,00." />
                    @endif
                    @if (in_array($form['payout_model'], ['per_km', 'hybrid'], true))
                        <flux:input label="Por km (R$)" wire:model="form.payout_per_km" inputmode="decimal" placeholder="0,00" description="Calculado pela distância entre a filial e os endereços. Ex.: 1,50." />
                    @endif
                    <div class="flex items-end gap-2 md:col-span-3">
                        <x-admin.button type="submit" wire:loading.attr="disabled" wire:target="saveDriver">
                            <span wire:loading.remove wire:target="saveDriver">{{ $editingDriverId ? 'Salvar alterações' : 'Cadastrar entregador' }}</span>
                            <span wire:loading wire:target="saveDriver">Salvando...</span>
                        </x-admin.button>
                        @if ($editingDriverId)
                            <flux:button type="button" variant="ghost" wire:click="cancelEdit">Cancelar</flux:button>
                        @endif
                    </div>
                </form>
            </x-admin.form-card>
        </div>
    @endif
</div>

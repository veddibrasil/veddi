<div class="space-y-6" wire:poll.20s.visible>
    <x-admin.page-header title="Despacho" description="Monte rotas de até {{ \App\Services\Delivery\DispatchService::MAX_STOPS }} entregas, acompanhe quem está na rua e feche o acerto do entregador." />

    <x-admin.flash-status />

    @if (! $branch)
        <x-admin.empty-state title="Nenhuma filial com o módulo Entregas" icon="truck">
            Contrate o módulo Entregas na filial (Faturamento → Módulos) para usar o despacho.
        </x-admin.empty-state>
    @else
        @if ($branches->count() > 1)
            <div class="max-w-xs">
                <flux:select wire:model.live="branchId" label="Filial">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            </div>
        @endif

        @error('drivers')
            <div role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-700 dark:bg-red-900/30 dark:text-red-400">{{ $message }}</div>
        @enderror

        <div class="grid gap-6 lg:grid-cols-2">
            {{-- Prontos para sair --}}
            <x-admin.form-card title="Prontos para sair ({{ $orders->count() }})">
                @if ($orders->isEmpty())
                    <x-admin.empty-state title="Nenhum pedido de entrega pronto" icon="check-circle">
                        Quando a cozinha marcar um pedido de entrega como pronto, ele aparece aqui.
                    </x-admin.empty-state>
                @else
                    @if ($canSuggest)
                        <flux:button size="sm" icon="sparkles" wire:click="suggestGroup">Agrupar pedidos próximos</flux:button>
                    @endif

                    <ul class="divide-y divide-neutral-200 dark:divide-zinc-700" data-test="ready-orders">
                        @foreach ($orders as $order)
                            <li>
                                <label class="flex cursor-pointer items-start gap-3 py-3">
                                    <input type="checkbox" wire:model.live="ids" value="{{ $order->id }}" class="mt-1 size-4 rounded border-neutral-300 text-brand-500 focus:ring-brand-500" />
                                    <span class="min-w-0 flex-1 text-sm">
                                        <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ $order->displayNumber() }}</span>
                                        <span class="block truncate text-neutral-600 dark:text-neutral-400">{{ $order->deliveryFullAddress() ?: 'Endereço não informado' }}</span>
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">Pronto {{ $order->ready_at?->diffForHumans() ?? 'agora' }}</span>
                                    </span>
                                </label>
                            </li>
                        @endforeach
                    </ul>

                    @error('ids')
                        <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror

                    @php($available = $drivers->where('active', true)->where('status', 'available'))
                    @if ($available->isEmpty())
                        <p class="text-sm text-neutral-600 dark:text-neutral-400">Nenhum entregador disponível agora. Cadastre um abaixo ou aguarde quem está em rota.</p>
                    @else
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                            <div class="flex-1">
                                <flux:select wire:model="driverId" label="Entregador">
                                    <option value="0">Selecione</option>
                                    @foreach ($available as $d)
                                        <option value="{{ $d->id }}">{{ $d->name }}{{ $d->user_id ? '' : ' (avulso)' }}</option>
                                    @endforeach
                                </flux:select>
                            </div>
                            <flux:button variant="primary" icon="truck" wire:click="sendRun" wire:loading.attr="disabled" wire:target="sendRun">
                                Despachar {{ count($ids) ?: '' }}
                            </flux:button>
                        </div>
                        @error('driverId')
                            <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    @endif
                @endif
            </x-admin.form-card>

            {{-- Na rua --}}
            <x-admin.form-card title="Na rua ({{ $openRuns->count() }})">
                @forelse ($openRuns as $run)
                    @php($driver = $drivers->firstWhere('id', $run->driver_id))
                    <div class="rounded-lg border border-neutral-200 p-3 dark:border-zinc-700" data-test="open-run">
                        <div class="flex items-center justify-between gap-2 text-sm">
                            <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ $driver?->name ?? 'Entregador removido' }}</span>
                            <span class="text-xs text-neutral-500 dark:text-neutral-400">saiu {{ $run->dispatched_at?->format('H:i') }}@if ((float) $run->total_distance_km > 0) · {{ number_format((float) $run->total_distance_km, 1, ',', '.') }} km @endif</span>
                        </div>
                        <ol class="mt-2 space-y-2">
                            @foreach ($run->stops as $stop)
                                <li class="flex items-center justify-between gap-2 text-sm">
                                    <span class="min-w-0">
                                        <a class="font-medium text-brand-600 underline-offset-2 hover:underline dark:text-brand-400" href="{{ route('admin.orders.show', $stop->order_id) }}" wire:navigate>{{ $this->orderLabel($stop->order) }}</a>
                                        <span class="text-neutral-600 dark:text-neutral-400">· {{ ['pending' => 'Na fila', 'en_route' => 'Chegou no local', 'delivered' => 'Entregue', 'failed' => 'Não entregue'][$stop->status] ?? $stop->status }}</span>
                                    </span>
                                    @if ($driver && ! $driver->user_id && in_array($stop->status, \App\Models\DeliveryRunStop::OPEN_STATUSES, true) && $run->stops->whereIn('status', \App\Models\DeliveryRunStop::OPEN_STATUSES)->first()?->is($stop))
                                        <flux:button size="sm" wire:click="completeStop({{ $driver->id }}, {{ $stop->id }})" wire:confirm="Confirmar que {{ $driver->name }} entregou este pedido?">Entregue</flux:button>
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
                            <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm dark:border-red-800 dark:bg-red-900/20" data-test="failed-stop">
                                <p>
                                    <a class="font-medium text-brand-600 underline-offset-2 hover:underline dark:text-brand-400" href="{{ route('admin.orders.show', $stop->order_id) }}" wire:navigate>{{ $this->orderLabel($stop->order) }}</a>
                                    · {{ $stop->run?->driver?->name }}
                                </p>
                                <p class="text-neutral-700 dark:text-neutral-300">{{ $stop->failure_reason ?: 'Sem motivo informado.' }}</p>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @if ($stop->order && ! $stop->order->isClosed() && ! $stop->order->isMarketplaceOrder())
                                        <flux:button size="sm" wire:click="resolveFailure({{ $stop->id }}, true)">Devolver à fila</flux:button>
                                    @endif
                                    <flux:button size="sm" variant="ghost" wire:click="resolveFailure({{ $stop->id }}, false)" wire:confirm="Marcar a ocorrência como tratada? O pedido não volta para a fila.">Marcar tratada</flux:button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-admin.form-card>
        </div>

        {{-- Entregadores e acerto --}}
        <x-admin.form-card title="Entregadores e acerto">
            @if ($drivers->isEmpty())
                <x-admin.empty-state title="Nenhum entregador cadastrado" icon="user-plus">
                    Cadastre abaixo. Ligue a um usuário com o papel Entrega para ele usar o app em /entregador; sem usuário, o despacho marca a entrega.
                </x-admin.empty-state>
            @else
                <div class="overflow-x-auto">
                    <table class="table-stack w-full text-sm">
                        <thead class="text-left text-xs uppercase text-neutral-500 dark:text-neutral-400">
                            <tr>
                                <th class="py-2 pr-3">Entregador</th>
                                <th class="py-2 pr-3">Situação</th>
                                <th class="py-2 pr-3">A acertar</th>
                                <th class="py-2 pr-3">Vales (R$)</th>
                                <th class="py-2"><span class="sr-only">Ações</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                            @foreach ($drivers as $d)
                                @php($due = $pending->get($d->id))
                                <tr wire:key="driver-{{ $d->id }}" @class(['opacity-60' => ! $d->active])>
                                    <td data-label="Entregador" class="py-2 pr-3">
                                        <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ $d->name }}</span>
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ \App\Models\DeliveryDriver::VEHICLES[$d->vehicle_type] ?? $d->vehicle_type }} · {{ $d->user ? 'app: '.$d->user->name : 'avulso' }}</span>
                                    </td>
                                    <td data-label="Situação" class="py-2 pr-3">{{ $d->active ? $d->statusLabel() : 'Inativo' }}</td>
                                    <td data-label="A acertar" class="py-2 pr-3">
                                        @if ($due)
                                            {{ $due->runs }} rota(s) · {{ \App\Support\Money::format((int) $due->fees) }}
                                        @else
                                            <span class="text-neutral-500">—</span>
                                        @endif
                                    </td>
                                    <td data-label="Vales (R$)" class="py-2 pr-3">
                                        @if ($due)
                                            <flux:input size="sm" inputmode="decimal" placeholder="0,00" wire:model="advances.{{ $d->id }}" aria-label="Vales de {{ $d->name }}" class="max-w-28" />
                                            @error('advances.'.$d->id)
                                                <p role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                                            @enderror
                                        @endif
                                    </td>
                                    <td data-label="Ações" class="py-2">
                                        <div class="flex flex-wrap justify-end gap-2">
                                            @if ($due)
                                                <flux:button size="sm" variant="primary" wire:click="closeShift({{ $d->id }})" wire:confirm="Fechar o acerto de {{ $d->name }}? As rotas concluídas viram uma conta a pagar no financeiro.">Fechar acerto</flux:button>
                                            @endif
                                            <flux:button size="sm" variant="ghost" wire:click="editDriver({{ $d->id }})">Editar</flux:button>
                                            @if ($d->active)
                                                <flux:button size="sm" variant="ghost" wire:click="toggleDriver({{ $d->id }})" wire:confirm="Desativar {{ $d->name }}? Ele deixa de aparecer para despacho.">Desativar</flux:button>
                                            @else
                                                <flux:button size="sm" variant="ghost" wire:click="toggleDriver({{ $d->id }})">Ativar</flux:button>
                                            @endif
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
                    <summary class="cursor-pointer font-medium text-neutral-700 dark:text-neutral-300">Últimos acertos</summary>
                    <ul class="mt-2 space-y-1 text-neutral-700 dark:text-neutral-300">
                        @foreach ($settlements as $s)
                            <li>{{ $s->created_at->format('d/m H:i') }} · {{ $s->driver?->name }} · {{ $s->deliveries_count }} entrega(s) · bruto {{ \App\Support\Money::format($s->gross_cents) }} · vales {{ \App\Support\Money::format($s->advances_cents) }} · <strong>a pagar {{ \App\Support\Money::format($s->net_cents) }}</strong></li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </x-admin.form-card>

        <x-admin.form-card :title="$editingDriverId ? 'Editar entregador' : 'Cadastrar entregador'">
            <form class="grid gap-4 md:grid-cols-3" wire:submit="saveDriver">
                <flux:input label="Nome" wire:model="form.name" required />
                <flux:input label="Telefone" wire:model="form.phone" inputmode="tel" placeholder="(44) 99999-0000" required />
                <flux:select label="Veículo" wire:model="form.vehicle_type">
                    @foreach (\App\Models\DeliveryDriver::VEHICLES as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </flux:select>
                <flux:select label="Usuário do app (papel Entrega)" wire:model="form.user_id">
                    <option value="">Sem app (avulso)</option>
                    @foreach ($users as $u)
                        <option value="{{ $u->id }}">{{ $u->name }}</option>
                    @endforeach
                </flux:select>
                <flux:select label="Forma de pagamento" wire:model.live="form.payout_model">
                    @foreach (\App\Models\DeliveryDriver::PAYOUT_MODELS as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </flux:select>
                @if (in_array($form['payout_model'], ['shift_fixed', 'hybrid'], true))
                    <flux:input label="Valor do turno (R$)" wire:model="form.payout_fixed" inputmode="decimal" placeholder="0,00" />
                @endif
                @if (in_array($form['payout_model'], ['per_delivery', 'hybrid'], true))
                    <flux:input label="Por entrega (R$)" wire:model="form.payout_per_delivery" inputmode="decimal" placeholder="0,00" />
                @endif
                @if (in_array($form['payout_model'], ['per_km', 'hybrid'], true))
                    <flux:input label="Por km (R$)" wire:model="form.payout_per_km" inputmode="decimal" placeholder="0,00" />
                @endif
                <div class="flex items-end gap-2 md:col-span-3">
                    <flux:button type="submit" variant="primary">{{ $editingDriverId ? 'Salvar' : 'Cadastrar' }}</flux:button>
                    @if ($editingDriverId)
                        <flux:button type="button" variant="ghost" wire:click="cancelEdit">Cancelar</flux:button>
                    @endif
                </div>
            </form>
        </x-admin.form-card>
    @endif

    @if ($externalQuote && $externalQuoteOrderId)
        <div class="rounded-xl border border-brand-300 bg-brand-50/60 p-4 flex flex-wrap items-center justify-between gap-3 dark:border-brand-700 dark:bg-brand-950/30">
            <div class="text-sm">
                <strong>Cotação de entrega parceira (Pedido #{{ $externalQuoteOrderId }}):</strong>
                <span class="num font-semibold">R$ {{ number_format(($externalQuote['fee_cents'] ?? 0) / 100, 2, ',', '.') }}</span>
                · Coleta em {{ $externalQuote['eta_pickup_minutes'] ?? 10 }} min · Entrega em {{ $externalQuote['eta_delivery_minutes'] ?? 30 }} min
            </div>
            <div class="flex gap-2">
                <flux:button size="sm" variant="ghost" wire:click="$set('externalQuote', null)">Cancelar</flux:button>
                <flux:button size="sm" variant="primary" wire:click="confirmExternalDelivery">Chamar entregador parceiro</flux:button>
            </div>
        </div>
    @endif
</div>

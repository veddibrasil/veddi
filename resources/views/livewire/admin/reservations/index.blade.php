@php
    $resStatus = ['pending' => ['Aguardando', 'amber'], 'confirmed' => ['Confirmada', 'emerald'], 'seated' => ['Sentada', 'sky'], 'cancelled' => ['Cancelada', 'zinc'], 'no_show' => ['Não veio', 'red'], 'completed' => ['Concluída', 'zinc']];
    $waitStatus = ['waiting' => ['Aguardando', 'amber'], 'notified' => ['Chamado', 'sky']];
    $tone = fn (string $c) => match ($c) {
        'amber' => 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200',
        'emerald' => 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-200',
        'sky' => 'bg-sky-100 text-sky-900 dark:bg-sky-900/40 dark:text-sky-200',
        'red' => 'bg-red-100 text-red-900 dark:bg-red-900/40 dark:text-red-200',
        default => 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
    };
    $wa = function (?string $phone) {
        $d = preg_replace('/\D/', '', (string) $phone);

        return $d === '' ? null : 'https://wa.me/'.(strlen($d) <= 11 ? '55'.$d : $d);
    };
@endphp
<div class="space-y-6" x-data="{ dirty: false, queue: false }" x-on:reservation-settings-saved="dirty = false">
    <x-admin.page-header
        title="Reservas e fila"
        description="Gerencie reservas por horário, fila de espera e alocação direta nas mesas do salão."
    >
        <x-slot:actions>
            <flux:button variant="ghost" :href="route('public.reservations', ['company' => $company->slug])" target="_blank">
                Abrir página pública
            </flux:button>
        </x-slot:actions>
    </x-admin.page-header>

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        @if ($branches->count() > 1)
            <div x-on:change.capture="if (dirty && !confirm('Descartar alterações e trocar de filial?')) { $event.stopImmediatePropagation(); $event.target.value = $wire.branchId } else { dirty = false }">
                <flux:select wire:model.live="branchId" label="Filial" wire:loading.attr="disabled">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            </div>
        @else
            <strong>{{ $branch?->name }}</strong>
        @endif
        <p class="text-sm">Reservas {{ $reservationsEnabled ? 'abertas' : 'fechadas' }} · Fila {{ $waitlistEnabled ? 'aberta' : 'fechada' }}</p>
    </div>
    @if (! $branch)
        <p>Selecione uma filial ativa para consultar as reservas.</p>
    @elseif (! $canManage)
        <p class="text-sm">Somente leitura. Peça ao administrador permissão para atualizar pedidos e gerenciar reservas.</p>
    @else
    <details wire:key="settings-{{ $branchId }}" class="rounded-xl border bg-white px-4 dark:border-zinc-700 dark:bg-zinc-900"
        x-on:input="dirty = true" x-on:change="dirty = true">
        <summary class="cursor-pointer py-3 font-semibold">Configurar filial <span x-show="dirty" x-cloak class="text-sm font-normal">· Alterações pendentes</span></summary>
        <div class="space-y-4 pb-4">
        <div class="grid gap-4 sm:grid-cols-3">
            <flux:switch wire:model="reservationsEnabled" label="Reservas abertas" />
            <flux:switch wire:model="waitlistEnabled" label="Fila de espera aberta" />
            <flux:switch wire:model="autoConfirm" label="Confirmar automaticamente" />
        </div>

        <div class="grid gap-3 sm:grid-cols-4">
            <flux:input wire:model="maxPartySize" type="number" min="1" max="100" label="Máx. pessoas por reserva" />
            <flux:input wire:model="maxCoversPerSlot" type="number" min="1" max="500" label="Lugares por faixa" />
            <flux:input wire:model="slotIntervalMinutes" type="number" min="15" max="180" label="Intervalo (min)" />
            <flux:input wire:model="holdMinutes" type="number" min="5" max="120" label="Tolerância de atraso (min)" />
        </div>

        <p class="text-xs text-zinc-600 dark:text-zinc-400">
            Sem confirmação automática, cada pedido de reserva fica "Aguardando" até você confirmar.
            Lugares por faixa = total de pessoas aceitas no mesmo intervalo de horário.
        </p>

        <x-admin.button wire:click="saveSettings" wire:loading.attr="disabled" wire:target="saveSettings,branchId">Salvar configurações</x-admin.button>
        </div>
    </details>
    @endif

    <div class="flex gap-2 lg:hidden">
        <button type="button" class="min-h-11 rounded-lg px-3 aria-pressed:bg-brand-600 aria-pressed:text-white" :aria-pressed="(!queue).toString()" @click="queue = false">Reservas ({{ $reservations->count() }})</button>
        <button type="button" class="min-h-11 rounded-lg px-3 aria-pressed:bg-brand-600 aria-pressed:text-white" :aria-pressed="queue.toString()" @click="queue = true">Fila ({{ $waitlist->count() }})</button>
    </div>
    <div class="grid gap-6 lg:grid-cols-2">
        <div :class="{ 'max-lg:hidden': queue }" class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="border-b border-zinc-200 px-4 py-3 font-semibold dark:border-zinc-700">Próximas reservas ({{ $reservations->count() }})</div>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-600 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-2">Cliente</th>
                        <th class="px-4 py-2">Horário</th>
                        <th class="px-4 py-2">Status</th>
                        <th class="px-4 py-2 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($reservations as $res)
                        @php [$stLabel, $stColor] = $resStatus[$res->status] ?? [$res->status, 'zinc']; $link = $wa($res->guest_phone); @endphp
                        <tr wire:key="res-{{ $res->id }}">
                            <td class="px-4 py-2" data-label="Cliente">
                                <div class="font-medium">{{ $res->guest_name }} <span class="text-xs font-normal text-zinc-600 dark:text-zinc-400">({{ $res->party_size }} {{ $res->party_size === 1 ? 'pessoa' : 'pessoas' }})</span></div>
                                <div class="text-xs text-zinc-600 dark:text-zinc-400">
                                    {{ $res->code }}
                                    @if ($link) · <a href="{{ $link }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-8 items-center font-medium text-brand-700 underline-offset-2 hover:underline dark:text-brand-300">WhatsApp</a>@endif
                                </div>
                                @if ($res->notes)
                                    <div class="mt-0.5 text-xs italic text-zinc-600 dark:text-zinc-400">"{{ $res->notes }}"</div>
                                @endif
                            </td>
                            <td class="px-4 py-2 num" data-label="Horário">
                                {{ $res->reserved_for?->isToday() ? 'Hoje' : $res->reserved_for?->format('d/m') }} {{ $res->reserved_for?->format('H:i') }}
                                @if ($res->table)<div class="text-xs text-zinc-600 dark:text-zinc-400">Mesa {{ $res->table->number }}</div>@endif
                            </td>
                            <td class="px-4 py-2" data-label="Status">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $tone($stColor) }}">{{ $stLabel }}</span>
                                @if ($reservationSettings && app(\App\Services\Reservations\ReservationService::class)->isPastHold($res, $reservationSettings))
                                    <div class="mt-1 text-xs font-medium text-red-700 dark:text-red-300">Passou da tolerância de {{ $reservationSettings->hold_minutes }} min</div>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right" data-label="Ações">
                                @if ($canManage && in_array($res->status, ['pending', 'confirmed'], true))
                                    <div class="flex flex-wrap items-center justify-end gap-1.5">
                                        @if ($tables->isNotEmpty())
                                            <select wire:model="selectedTableByReservation.{{ $res->id }}" aria-label="Mesa para {{ $res->guest_name }}" class="min-h-11 rounded-lg border border-zinc-300 bg-white px-2 text-sm sm:min-h-8 sm:text-xs dark:border-zinc-700 dark:bg-zinc-800">
                                                <option value="">Mesa...</option>
                                                @foreach ($tables as $t)
                                                    <option value="{{ $t->id }}">Mesa {{ $t->number }}</option>
                                                @endforeach
                                            </select>
                                        @endif
                                        @if ($res->status === 'pending')
                                            <flux:button size="sm" class="max-sm:min-h-11" variant="primary" wire:click="confirmReservation({{ $res->id }})">Confirmar</flux:button>
                                        @endif
                                        <flux:button size="sm" :variant="$res->status === 'pending' ? 'outline' : 'primary'" class="max-sm:min-h-11" wire:click="seatReservation({{ $res->id }}, true)">Sentar</flux:button>
                                        <x-admin.row-menu label="Mais ações de {{ $res->guest_name }}">
                                            <flux:menu.item variant="danger" wire:click="cancelReservation({{ $res->id }}, 'no_show')" wire:confirm="Marcar {{ $res->guest_name }} como não compareceu?">Faltou</flux:menu.item>
                                            <flux:menu.item variant="danger" wire:click="cancelReservation({{ $res->id }})" wire:confirm="Cancelar a reserva de {{ $res->guest_name }}?">Cancelar</flux:menu.item>
                                        </x-admin.row-menu>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-6 text-center text-zinc-600 dark:text-zinc-400">Nenhuma reserva agendada. Compartilhe a página pública para receber pedidos de reserva.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div :class="{ 'max-lg:hidden': !queue }" class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="border-b border-zinc-200 px-4 py-3 font-semibold dark:border-zinc-700">Fila de espera ({{ $waitlist->count() }})</div>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-600 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-2">#</th>
                        <th class="px-4 py-2">Cliente</th>
                        <th class="px-4 py-2">Status</th>
                        <th class="px-4 py-2 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($waitlist as $entry)
                        @php [$stLabel, $stColor] = $waitStatus[$entry->status] ?? [$entry->status, 'zinc']; $link = $wa($entry->guest_phone); @endphp
                        <tr wire:key="wait-{{ $entry->id }}">
                            <td class="px-4 py-2 num font-semibold" data-label="#">#{{ $loop->iteration }}</td>
                            <td class="px-4 py-2" data-label="Cliente">
                                <div class="font-medium">{{ $entry->guest_name }} <span class="text-xs font-normal text-zinc-600 dark:text-zinc-400">({{ $entry->party_size }} {{ $entry->party_size === 1 ? 'pessoa' : 'pessoas' }})</span></div>
                                <div class="text-xs text-zinc-600 dark:text-zinc-400">
                                    Entrou {{ $entry->created_at?->format('H:i') }}
                                    @if ($link) · <a href="{{ $link }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-8 items-center font-medium text-brand-700 underline-offset-2 hover:underline dark:text-brand-300">WhatsApp</a>@endif
                                </div>
                            </td>
                            <td class="px-4 py-2" data-label="Status"><span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $tone($stColor) }}">{{ $stLabel }}</span></td>
                            <td class="px-4 py-2 text-right" data-label="Ações">
                                @if ($canManage)
                                    <div class="flex flex-wrap items-center justify-end gap-1.5">
                                        @if ($tables->isNotEmpty())
                                            <select wire:model="selectedTableByWaitlist.{{ $entry->id }}" aria-label="Mesa para {{ $entry->guest_name }}" class="min-h-11 rounded-lg border border-zinc-300 bg-white px-2 text-sm sm:min-h-8 sm:text-xs dark:border-zinc-700 dark:bg-zinc-800">
                                                <option value="">Mesa...</option>
                                                @foreach ($tables as $t)
                                                    <option value="{{ $t->id }}">Mesa {{ $t->number }}</option>
                                                @endforeach
                                            </select>
                                        @endif
                                        @if ($entry->status === 'waiting')
                                            <flux:button size="sm" class="max-sm:min-h-11" wire:click="notifyNext({{ $entry->id }})">Chamar</flux:button>
                                        @endif
                                        <flux:button size="sm" variant="primary" class="max-sm:min-h-11" wire:click="seatWaitlist({{ $entry->id }}, true)">Sentar</flux:button>
                                        <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="removeWaitlist({{ $entry->id }})" wire:confirm="Remover {{ $entry->guest_name }} da fila?">Remover</flux:button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-6 text-center text-zinc-600 dark:text-zinc-400">Fila vazia no momento.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

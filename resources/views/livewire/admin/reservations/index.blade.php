<div class="space-y-6">
    <x-admin.page-header
        title="Reservas e fila"
        subtitle="Gerencie reservas por horário, fila de espera e alocação direta nas mesas do salão."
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

    <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-base font-semibold">Configuração da filial</h2>
            @if ($branches->count() > 1)
                <flux:select wire:model.live="branchId" class="w-56">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            @endif
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
            <flux:switch wire:model="reservationsEnabled" label="Reservas abertas" />
            <flux:switch wire:model="waitlistEnabled" label="Fila de espera aberta" />
            <flux:switch wire:model="autoConfirm" label="Confirmar automaticamente" />
        </div>

        <div class="grid gap-3 sm:grid-cols-4">
            <flux:input wire:model="maxPartySize" type="number" min="1" max="100" label="Máx. pessoas/mesa" />
            <flux:input wire:model="maxCoversPerSlot" type="number" min="1" max="500" label="Lugares por faixa" />
            <flux:input wire:model="slotIntervalMinutes" type="number" min="15" max="180" label="Intervalo (min)" />
            <flux:input wire:model="holdMinutes" type="number" min="5" max="120" label="Tolerância (min)" />
        </div>

        <flux:button variant="primary" wire:click="saveSettings">Salvar configurações</flux:button>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="border-b border-zinc-200 px-4 py-3 font-semibold dark:border-zinc-700">Próximas reservas</div>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-500 dark:bg-zinc-800/50">
                    <tr>
                        <th class="px-4 py-2">Cliente</th>
                        <th class="px-4 py-2">Horário</th>
                        <th class="px-4 py-2">Status</th>
                        <th class="px-4 py-2 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($reservations as $res)
                        <tr>
                            <td class="px-4 py-2" data-label="Cliente">
                                <div class="font-medium">{{ $res->guest_name }} ({{ $res->party_size }}p)</div>
                                <div class="text-xs text-zinc-500">{{ $res->code }}</div>
                            </td>
                            <td class="px-4 py-2 num" data-label="Horário">{{ $res->reserved_for?->format('d/m H:i') }}</td>
                            <td class="px-4 py-2" data-label="Status">{{ $res->status }}</td>
                            <td class="px-4 py-2 text-right space-y-1" data-label="Ações">
                                @if (in_array($res->status, ['pending', 'confirmed'], true))
                                    <div class="flex items-center justify-end gap-1">
                                        @if ($tables->isNotEmpty())
                                            <select wire:model="selectedTableByReservation.{{ $res->id }}" class="rounded border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800">
                                                <option value="">Mesa...</option>
                                                @foreach ($tables as $t)
                                                    <option value="{{ $t->id }}">Mesa {{ $t->number }}</option>
                                                @endforeach
                                            </select>
                                        @endif
                                        <flux:button size="xs" variant="primary" wire:click="seatReservation({{ $res->id }}, true)">Sentar</flux:button>
                                        <flux:button size="xs" variant="ghost" wire:click="cancelReservation({{ $res->id }}, 'no_show')">Faltou</flux:button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-6 text-center text-zinc-500">Nenhuma reserva agendada.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="border-b border-zinc-200 px-4 py-3 font-semibold dark:border-zinc-700">Fila de espera</div>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-500 dark:bg-zinc-800/50">
                    <tr>
                        <th class="px-4 py-2">#</th>
                        <th class="px-4 py-2">Cliente</th>
                        <th class="px-4 py-2">Status</th>
                        <th class="px-4 py-2 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($waitlist as $entry)
                        <tr>
                            <td class="px-4 py-2 num font-semibold" data-label="#">#{{ $entry->position }}</td>
                            <td class="px-4 py-2" data-label="Cliente">{{ $entry->guest_name }} ({{ $entry->party_size }}p)</td>
                            <td class="px-4 py-2" data-label="Status">{{ $entry->status }}</td>
                            <td class="px-4 py-2 text-right" data-label="Ações">
                                <div class="flex items-center justify-end gap-1">
                                    @if ($entry->status === 'waiting')
                                        <flux:button size="xs" variant="ghost" wire:click="notifyNext({{ $entry->id }})">Chamar</flux:button>
                                    @endif
                                    <flux:button size="xs" variant="primary" wire:click="seatWaitlist({{ $entry->id }}, true)">Sentar</flux:button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-6 text-center text-zinc-500">Fila vazia no momento.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

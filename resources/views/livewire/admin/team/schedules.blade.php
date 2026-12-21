<div class="space-y-6">
    <x-admin.page-header
        title="Escalas da equipe"
        subtitle="Planeje turnos operacionais com base no movimento histórico e registre quem está no turno para o rateio de gorjetas."
    />

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-base font-semibold">Novo turno</h2>
            <div class="flex gap-2">
                @if ($branches->count() > 1)
                    <flux:select wire:model.live="branchId" class="w-48">
                        @foreach ($branches as $b)
                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </flux:select>
                @endif
                <flux:input wire:model.live="weekStart" type="date" />
            </div>
        </div>

        <form wire:submit="addShift" class="grid gap-3 sm:grid-cols-6">
            <flux:select wire:model="userId" label="Colaborador" required>
                <option value="">Escolha...</option>
                @foreach ($members as $m)
                    <option value="{{ $m->id }}">{{ $m->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="role" label="Função">
                <option value="garcom">Garçom</option>
                <option value="cozinha">Cozinha</option>
                <option value="bar">Bar</option>
                <option value="caixa">Caixa</option>
                <option value="entrega">Entrega</option>
            </flux:select>
            <flux:input wire:model="shiftDate" type="date" label="Data" required />
            <flux:input wire:model="startsAt" type="time" label="Início" required />
            <flux:input wire:model="endsAt" type="time" label="Fim" required />
            <div class="flex items-end">
                <flux:button type="submit" variant="primary" class="w-full">Agendar</flux:button>
            </div>
        </form>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="border-b border-zinc-200 px-4 py-3 font-semibold dark:border-zinc-700">Turnos da semana</div>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-500 dark:bg-zinc-800/50">
                    <tr>
                        <th class="px-4 py-2">Data</th>
                        <th class="px-4 py-2">Colaborador</th>
                        <th class="px-4 py-2">Horário</th>
                        <th class="px-4 py-2 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($shifts as $shift)
                        <tr>
                            <td class="px-4 py-2 num" data-label="Data">{{ $shift->shift_date?->format('d/m') }}</td>
                            <td class="px-4 py-2" data-label="Colaborador">{{ $shift->user?->name }} <span class="text-xs text-zinc-500">({{ $shift->role }})</span></td>
                            <td class="px-4 py-2 num" data-label="Horário">{{ substr($shift->starts_at, 0, 5) }}–{{ substr($shift->ends_at, 0, 5) }}</td>
                            <td class="px-4 py-2 text-right space-x-2" data-label="Ações">
                                <button type="button" wire:click="checkIn({{ $shift->user_id }})" class="text-brand-600 hover:underline">Check-in</button>
                                <button type="button" wire:click="deleteShift({{ $shift->id }})" wire:confirm="Remover esta escala?" class="text-red-600 hover:underline">Remover</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-6 text-center text-zinc-500">Nenhum turno agendado nesta semana.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="border-b border-zinc-200 px-4 py-3 font-semibold dark:border-zinc-700">No turno agora (check-in operacional)</div>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-500 dark:bg-zinc-800/50">
                    <tr>
                        <th class="px-4 py-2">Colaborador</th>
                        <th class="px-4 py-2">Entrada</th>
                        <th class="px-4 py-2 text-right">Ação</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($activeCheckins as $ck)
                        <tr>
                            <td class="px-4 py-2 font-medium" data-label="Colaborador">{{ $ck->user?->name }}</td>
                            <td class="px-4 py-2 num" data-label="Entrada">{{ $ck->checked_in_at?->format('H:i') }}</td>
                            <td class="px-4 py-2 text-right" data-label="Ação">
                                <flux:button size="xs" variant="ghost" wire:click="checkOut({{ $ck->id }})">Encerrar turno</flux:button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-4 py-6 text-center text-zinc-500">Ninguém com check-in aberto agora.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($heatmap && $heatmap['max'] > 0)
        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="mb-3 text-base font-semibold">Demanda média de pedidos por hora (últimas 8 semanas)</h2>
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-center text-xs">
                    <thead>
                        <tr>
                            <th class="px-2 py-1 text-left">Dia</th>
                            @foreach ($heatmap['hours'] as $hour)
                                <th class="px-1.5 py-1 num">{{ sprintf('%02d', $hour) }}h</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($heatmap['days'] as $dayNum => $dayLabel)
                            <tr>
                                <td class="px-2 py-1 text-left font-medium" data-label="Dia">{{ $dayLabel }}</td>
                                @foreach ($heatmap['hours'] as $hour)
                                    @php
                                        $val = $heatmap['matrix'][$dayNum][$hour] ?? 0;
                                        $ratio = $heatmap['max'] > 0 ? $val / $heatmap['max'] : 0;
                                        $bg = $ratio >= 0.7 ? 'bg-brand-500 text-white' : ($ratio >= 0.35 ? 'bg-brand-200 text-brand-900' : 'bg-zinc-50 text-zinc-500 dark:bg-zinc-800');
                                    @endphp
                                    <td class="px-1.5 py-1 num {{ $bg }}">{{ $val > 0 ? number_format($val, 1) : '–' }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

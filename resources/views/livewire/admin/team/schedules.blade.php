@php $roleLabels = ['garcom' => 'Garçom', 'cozinha' => 'Cozinha', 'bar' => 'Bar', 'caixa' => 'Caixa', 'entrega' => 'Entrega']; @endphp
<div class="space-y-6">
    <x-admin.page-header
        title="Escalas da equipe"
        description="Planeje turnos operacionais com base no movimento histórico e registre quem está no turno para o rateio de gorjetas."
    />

    @error('shift') <x-admin.alert type="danger">{{ $message }}</x-admin.alert> @enderror
    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-base font-semibold">Novo turno</h2>
            @if ($branches->count() > 1)
                <flux:select wire:model.live="branchId" class="w-full sm:w-56" aria-label="Filial">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            @endif
        </div>

        <form wire:submit="addShift" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
            <flux:select wire:model="userId" label="Colaborador" required>
                <option value="">Escolha...</option>
                @foreach ($members as $m)
                    <option value="{{ $m->id }}">{{ $m->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="role" label="Função">
                @foreach ($roleLabels as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="shiftDate" type="date" label="Data" required />
            <flux:input wire:model="startsAt" type="time" label="Início" required />
            <flux:input wire:model="endsAt" type="time" label="Fim" required />
            <div class="flex items-end">
                <flux:button type="submit" variant="primary" class="w-full max-sm:min-h-11" wire:loading.attr="disabled" wire:target="addShift">Agendar</flux:button>
            </div>
        </form>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
                <div>
                    <h2 class="font-semibold">Turnos da semana</h2>
                    <p class="num text-xs text-zinc-600 dark:text-zinc-400">{{ $weekFrom->format('d/m') }} a {{ $weekTo->format('d/m/Y') }}</p>
                </div>
                <div class="flex items-center gap-1" data-unsaved-ignore>
                    <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="shiftWeek(-1)" aria-label="Semana anterior">&larr;</flux:button>
                    <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="thisWeek">Esta semana</flux:button>
                    <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="shiftWeek(1)" aria-label="Próxima semana">&rarr;</flux:button>
                </div>
            </div>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-600 dark:bg-zinc-800/50 dark:text-zinc-400">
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
                            <td class="px-4 py-2 num" data-label="Data">{{ $shift->shift_date?->locale('pt_BR')->isoFormat('ddd DD/MM') }}</td>
                            <td class="px-4 py-2" data-label="Colaborador">{{ $shift->user?->name }} <span class="text-xs text-zinc-600 dark:text-zinc-400">({{ $roleLabels[$shift->role] ?? $shift->role }})</span></td>
                            <td class="px-4 py-2 num" data-label="Horário">{{ substr($shift->starts_at, 0, 5) }}–{{ substr($shift->ends_at, 0, 5) }}</td>
                            <td class="px-4 py-2 text-right space-x-2" data-label="Ações">
                                @if ($shift->shift_date?->isToday())
                                    <button type="button" wire:click="checkIn({{ $shift->user_id }}, {{ $shift->id }})" class="inline-flex min-h-11 items-center px-2 text-brand-700 hover:underline sm:min-h-8 dark:text-brand-300">Check-in</button>
                                @endif
                                <button type="button" wire:click="deleteShift({{ $shift->id }})" wire:confirm="Remover esta escala?" class="inline-flex min-h-11 items-center px-2 text-red-700 hover:underline sm:min-h-8 dark:text-red-400">Remover</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-6 text-center text-zinc-600 dark:text-zinc-400">Nenhum turno agendado nesta semana. Use "Novo turno" acima.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="border-b border-zinc-200 px-4 py-3 font-semibold dark:border-zinc-700">No turno agora (check-in operacional)</h2>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-600 dark:bg-zinc-800/50 dark:text-zinc-400">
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
                                <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="checkOut({{ $ck->id }})">Encerrar turno</flux:button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-4 py-6 text-center text-zinc-600 dark:text-zinc-400">Ninguém com check-in aberto agora. Quem faz check-in entra no rateio de gorjetas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($heatmap && $heatmap['max'] > 0)
        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">Demanda média de pedidos por hora (últimas 8 semanas)</h2>
            <p class="mb-3 text-xs text-zinc-600 dark:text-zinc-400">Quanto mais escuro, mais pedidos por hora. Use para dimensionar a equipe de cada dia.</p>
            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Mapa de calor de demanda por dia e hora">
                <table class="w-full min-w-[40rem] border-separate border-spacing-0.5 text-center text-xs">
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
                                <td class="px-2 py-1 text-left font-medium">{{ $dayLabel }}</td>
                                @foreach ($heatmap['hours'] as $hour)
                                    @php
                                        $val = $heatmap['matrix'][$dayNum][$hour] ?? 0;
                                        $ratio = $heatmap['max'] > 0 ? $val / $heatmap['max'] : 0;
                                        $bg = $ratio >= 0.7 ? 'bg-brand-700 text-white' : ($ratio >= 0.35 ? 'bg-brand-200 text-brand-950' : 'bg-zinc-50 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300');
                                    @endphp
                                    <td class="rounded px-1.5 py-1 num {{ $bg }}">{{ $val > 0 ? number_format($val, 1) : '–' }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

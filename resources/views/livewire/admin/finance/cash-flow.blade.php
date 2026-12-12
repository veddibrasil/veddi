@php
    use App\Support\Money;
    $fmt = fn (int $c) => Money::format($c);
@endphp
<div class="space-y-4">
    <x-admin.page-header title="Fluxo de caixa" description="O que entrou e saiu (realizado) e o que vem pela frente (previsto), com o saldo dia a dia.">
        <x-slot:actions>
            <x-admin.button icon="arrow-down-tray" wire:click="exportCsv">Exportar CSV</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <section class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700" aria-label="Filtros">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <flux:input wire:model.live="from" type="date" label="De" />
            <flux:input wire:model.live="to" type="date" label="Até" />
            <flux:select wire:model.live="granularity" label="Agrupar por">
                <flux:select.option value="day">Dia</flux:select.option>
                <flux:select.option value="week">Semana</flux:select.option>
                <flux:select.option value="month">Mês</flux:select.option>
            </flux:select>
            <flux:select wire:model.live="accountFilter" label="Conta">
                <flux:select.option value="">Todas as contas</flux:select.option>
                @foreach ($accounts as $account)
                    <flux:select.option value="{{ $account->id }}">{{ $account->name }}</flux:select.option>
                @endforeach
            </flux:select>
            @if (! $locked && $branches->count() > 1)
                <flux:select wire:model.live="branchFilter" label="Filial">
                    <flux:select.option value="">Todas</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
        </div>
    </section>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="text-sm text-zinc-500">Saldo inicial</div>
            <div class="mt-1 text-xl font-semibold">{{ $fmt($flow['opening']) }}</div>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="text-sm text-zinc-500">Saldo final previsto</div>
            <div class="mt-1 text-xl font-semibold {{ $flow['closing'] < 0 ? 'text-red-600 dark:text-red-400' : '' }}">{{ $fmt($flow['closing']) }}</div>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="text-sm text-zinc-500">Menor saldo no período</div>
            <div class="mt-1 text-xl font-semibold {{ $flow['min_balance'] < 0 ? 'text-red-600 dark:text-red-400' : '' }}">{{ $fmt($flow['min_balance']) }}</div>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="text-sm text-zinc-500">Atrasados em aberto</div>
            <div class="mt-1 text-sm">A receber {{ $fmt($flow['overdue_in']) }}</div>
            <div class="text-sm">A pagar {{ $fmt($flow['overdue_out']) }}</div>
        </div>
    </div>

    @if ($flow['first_negative'])
        <flux:callout variant="warning" icon="exclamation-triangle">
            <flux:callout.text>O saldo previsto fica negativo a partir de {{ \Illuminate\Support\Carbon::parse($flow['first_negative'])->format('d/m/Y') }}. Antecipe recebíveis ou renegocie vencimentos.</flux:callout.text>
        </flux:callout>
    @endif

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
            <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                    <th class="px-4 py-2.5 text-left">Período</th>
                    <th class="px-4 py-2.5 text-right">Entrou</th>
                    <th class="px-4 py-2.5 text-right">Saiu</th>
                    <th class="px-4 py-2.5 text-right">A entrar</th>
                    <th class="px-4 py-2.5 text-right">A sair</th>
                    <th class="px-4 py-2.5 text-right">Saldo</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                @foreach ($flow['rows'] as $row)
                    <tr wire:key="cf-{{ $row['start'] }}" class="{{ $row['is_future'] ? 'bg-neutral-50/60 dark:bg-zinc-800/60' : '' }}">
                        <td data-label="Período" class="px-4 py-2.5 text-sm whitespace-nowrap">{{ $row['label'] }}</td>
                        <td data-label="Entrou" class="px-4 py-2.5 text-sm text-right whitespace-nowrap">{{ $row['realized_in'] ? $fmt($row['realized_in']) : '-' }}</td>
                        <td data-label="Saiu" class="px-4 py-2.5 text-sm text-right whitespace-nowrap">{{ $row['realized_out'] ? $fmt($row['realized_out']) : '-' }}</td>
                        <td data-label="A entrar" class="px-4 py-2.5 text-sm text-right whitespace-nowrap text-neutral-500">{{ $row['projected_in'] ? $fmt($row['projected_in']) : '-' }}</td>
                        <td data-label="A sair" class="px-4 py-2.5 text-sm text-right whitespace-nowrap text-neutral-500">{{ $row['projected_out'] ? $fmt($row['projected_out']) : '-' }}</td>
                        <td data-label="Saldo" class="px-4 py-2.5 text-sm text-right whitespace-nowrap font-medium {{ $row['negative'] ? 'text-red-600 dark:text-red-400' : '' }}">{{ $fmt($row['balance']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="text-xs text-neutral-500">Títulos atrasados em aberto entram no dia de hoje. Recebíveis de cartão e marketplace entram pelo líquido previsto.</p>
</div>

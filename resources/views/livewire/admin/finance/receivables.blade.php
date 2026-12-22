<div class="space-y-4">
    <x-admin.page-header title="Recebíveis" description="O que as vendas já geraram a receber, por conta e data prevista.">
        <x-slot:actions>
            @if ($vindiPortalUrl)
                <x-admin.button icon="arrow-top-right-on-square" :href="$vindiPortalUrl" target="_blank" rel="noopener noreferrer">Ver saldo na Vindi</x-admin.button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.finance-nav current="sales-receivables" />

    <p class="text-sm text-neutral-600 dark:text-neutral-300">Pendências da conta selecionada, independentemente da situação e das datas da lista. Os próximos períodos incluem hoje.</p>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ([['Vencidos em aberto', $summary['overdue']], ['Hoje', $summary['today']], ['Próximos 7 dias', $summary['week']], ['Próximos 30 dias', $summary['month']]] as [$label, $cents])
            <x-admin.stat-card wire:key="sum-{{ $loop->index }}" :label="$label" :value="\App\Support\Money::format($cents)" hint="líquido previsto" />
        @endforeach
    </div>

    <x-admin.filter-card cols="sm:grid-cols-2 lg:grid-cols-4" :count="$entries->total()">
        <flux:select wire:model.live="statusFilter" label="Situação">
            <flux:select.option value="open">A receber</flux:select.option>
            <flux:select.option value="received">Recebidos</flux:select.option>
            <flux:select.option value="all">Todos</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="accountFilter" label="Conta">
            <flux:select.option value="">Todas</flux:select.option>
            @foreach ($accounts as $account)
                <flux:select.option value="{{ $account->id }}">{{ $account->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:input wire:model.live="dueFrom" type="date" label="Previsto de" />
        <flux:input wire:model.live="dueTo" type="date" label="Previsto até" />
    </x-admin.filter-card>

    @if ($periodError)
        <p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $periodError }}</p>
    @else

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($entries->isEmpty())
            <x-admin.empty-state icon="banknotes" title="Nenhum recebível neste filtro">
                As vendas pagas pelo sistema aparecem aqui sozinhas, agrupadas por dia e conta. Ajuste a situação ou o período para ver outros.
            </x-admin.empty-state>
        @else
            <table aria-label="Recebíveis das vendas" class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th scope="col" class="px-4 py-2.5 text-left">Previsto para</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Descrição</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Conta</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Bruto</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Taxa</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Líquido</th>
                        <th scope="col" class="px-4 py-2.5 text-left">Situação</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($entries as $entry)
                        @php
                            $late = in_array($entry->status, ['open', 'partial'], true) && $entry->due_date->toDateString() < $today;
                            $noFee = (bool) data_get($entry->meta, 'fee_rule_missing');
                        @endphp
                        <tr wire:key="rec-{{ $entry->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Previsto para" class="px-4 py-3 text-sm whitespace-nowrap {{ $late ? 'text-red-600 font-medium dark:text-red-400' : '' }}">{{ $entry->due_date->format('d/m/Y') }}</td>
                            <td data-label="Descrição" class="px-4 py-3 text-sm">
                                {{ $entry->description }}
                                @if ($entry->branch)<span class="block text-xs text-neutral-500">{{ $entry->branch->name }}</span>@endif
                            </td>
                            <td data-label="Conta" class="px-4 py-3 text-sm">{{ $entry->account?->name ?? '-' }}</td>
                            <td data-label="Bruto" class="px-4 py-3 text-sm text-right whitespace-nowrap">{{ \App\Support\Money::format($entry->amountCents()) }}</td>
                            <td data-label="Taxa" class="px-4 py-3 text-sm text-right whitespace-nowrap">
                                {{ \App\Support\Money::format(\App\Support\Money::toCents($entry->expected_fee)) }}
                                @if ($noFee)<span class="block text-xs text-brand-600" title="Sem taxa cadastrada: o líquido está sem desconto">sem taxa cadastrada</span>@endif
                            </td>
                            <td data-label="Líquido" class="px-4 py-3 text-sm text-right whitespace-nowrap font-medium">{{ \App\Support\Money::format(\App\Support\Money::toCents($entry->expected_net)) }}</td>
                            <td data-label="Situação" class="px-4 py-3 text-sm">{{ $late ? 'Vencido' : (\App\Models\FinanceEntry::STATUSES[$entry->status] ?? $entry->status) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($entries->hasPages())
                <div class="px-4 py-3 border-t dark:border-zinc-700">{{ $entries->links() }}</div>
            @endif
        @endif
    </div>
    @endif
</div>

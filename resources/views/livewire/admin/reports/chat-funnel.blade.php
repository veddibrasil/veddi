<div class="space-y-4">
    <x-admin.page-header title="Funil do chat" description="Conversão por data da primeira visita." />

    <x-admin.filter-card cols="sm:grid-cols-2 lg:grid-cols-4">
        <flux:input type="date" label="De" wire:model.live="from" />
        <flux:input type="date" label="Até" wire:model.live="to" />
        @unless($locked)
            <flux:select label="Filial" wire:model.live="branch">
                <flux:select.option value="">Todas as filiais</flux:select.option>
                @foreach($branches as $unit)
                    <flux:select.option value="{{ $unit->id }}">{{ $unit->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endunless
    </x-admin.filter-card>

    <section class="space-y-4 rounded-xl border bg-white p-4 shadow-sm num dark:border-zinc-700 dark:bg-zinc-800" aria-label="Etapas do funil">
        @php($previous = null)
        @foreach($steps as $field => $label)
            @php($value = $days->sum($field))
            <div>
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 text-sm">
                    <span class="font-semibold text-neutral-900 dark:text-neutral-100">{{ $label }}</span>
                    <span class="text-neutral-600 dark:text-neutral-300">{{ $value }} @if($previous) <span class="text-neutral-500 dark:text-neutral-400">· {{ number_format(100*$value/$previous,1,',','.') }}% da etapa anterior</span> @endif</span>
                </div>
                <div class="mt-1 h-2 overflow-hidden rounded-full bg-neutral-100 dark:bg-zinc-700">
                    <div class="h-full rounded-full bg-brand-600 dark:bg-brand-400" style="width:{{ min(100,100*$value/max(1,$days->sum('visits'))) }}%"></div>
                </div>
            </div>
            @php($previous = $value)
        @endforeach
    </section>

    @php($abandonedCount = (int) $days->sum('abandoned_count'))
    <x-admin.stat-card label="Carrinhos sem pedido há mais de 30 minutos" :value="'R$ '.number_format($days->sum('abandoned')/100,2,',','.')" :hint="$abandonedCount > 0 ? $abandonedCount.' carrinho(s) parado(s) no período.' : 'Valor que ficou parado no carrinho no período.'" />

    <div class="overflow-x-auto rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
        @if($days->isEmpty())
            <x-admin.empty-state icon="funnel" title="Nenhuma visita no período">Ajuste as datas ou a filial. As visitas aparecem aqui assim que alguém abre o chat da loja.</x-admin.empty-state>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                <thead>
                    <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                        <th class="px-4 py-3">Dia</th>
                        @foreach($steps as $label)<th class="px-4 py-3 text-right">{{ $label }}</th>@endforeach
                        <th class="px-4 py-3 text-right">Abandono (R$)</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                    @foreach($days as $day)
                        <tr wire:key="funnel-{{ $day->day }}">
                            <td data-label="Dia" class="px-4 py-3">{{ \Carbon\Carbon::parse($day->day)->format('d/m/Y') }}</td>
                            @foreach($steps as $field => $label)<td data-label="{{ $label }}" class="px-4 py-3 text-right num">{{ $day->$field }}</td>@endforeach
                            <td data-label="Abandono (R$)" class="px-4 py-3 text-right num">{{ number_format($day->abandoned/100,2,',','.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>

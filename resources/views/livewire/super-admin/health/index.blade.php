<div class="space-y-6">
    <x-admin.page-header
        title="Saúde das Empresas"
        subtitle="Risco de churn baseado em volume de pedidos, uso de módulos pagos, pendências fiscais e faturas."
    >
        <x-slot:actions>
            <flux:button variant="primary" wire:click="recalculateAll" wire:loading.attr="disabled">
                Recalcular agora
            </flux:button>
        </x-slot:actions>
    </x-admin.page-header>

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-xs text-zinc-500">Saudáveis</p>
            <p class="num mt-1 text-2xl font-bold text-emerald-600">{{ $summary['healthy'] }}</p>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-xs text-zinc-500">Atenção</p>
            <p class="num mt-1 text-2xl font-bold text-amber-600">{{ $summary['attention'] }}</p>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-xs text-zinc-500">Em risco</p>
            <p class="num mt-1 text-2xl font-bold text-orange-600">{{ $summary['at_risk'] }}</p>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-xs text-zinc-500">Crítico (Churn)</p>
            <p class="num mt-1 text-2xl font-bold text-red-600">{{ $summary['churning'] }}</p>
        </div>
    </div>

    <div class="flex flex-wrap gap-3">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="Buscar empresa..." class="w-64" />
        <flux:select wire:model.live="risk" class="w-48">
            <option value="">Todos os riscos</option>
            <option value="churning">Crítico</option>
            <option value="at_risk">Em risco</option>
            <option value="attention">Atenção</option>
            <option value="healthy">Saudável</option>
        </flux:select>
        <flux:select wire:model.live="plan" class="w-40">
            <option value="">Todos os planos</option>
            <option value="veddi">Veddi</option>
            <option value="pro">Pro</option>
            <option value="essencial">Essencial</option>
        </flux:select>
    </div>

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="table-stack w-full text-left text-sm">
            <thead class="border-b border-zinc-200 bg-zinc-50 text-xs uppercase text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50">
                <tr>
                    <th class="px-4 py-3">Empresa</th>
                    <th class="px-4 py-3">Score</th>
                    <th class="px-4 py-3">Pedidos 7d</th>
                    <th class="px-4 py-3">Sinais</th>
                    <th class="px-4 py-3 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                @forelse ($snapshots as $snap)
                    <tr>
                        <td class="px-4 py-3 font-medium" data-label="Empresa">
                            {{ $snap->company?->name ?? '#'.$snap->company_id }}
                            <div class="text-xs text-zinc-500">{{ $snap->snapshot_date?->format('d/m/Y') }}</div>
                        </td>
                        <td class="px-4 py-3 num" data-label="Score">
                            <span class="font-semibold">{{ $snap->score }}/100</span>
                            <span class="ml-1 text-xs uppercase text-zinc-500">({{ $snap->risk_level }})</span>
                        </td>
                        <td class="px-4 py-3 num" data-label="Pedidos 7d">
                            {{ $snap->orders_last_7d }}
                            @if ($snap->volume_delta_pct !== null)
                                <span class="text-xs text-zinc-500">({{ $snap->volume_delta_pct > 0 ? '+' : '' }}{{ number_format((float) $snap->volume_delta_pct, 0) }}%)</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs text-zinc-600 dark:text-zinc-300" data-label="Sinais">
                            @forelse ((array) $snap->signals as $signal)
                                <div>• {{ $signal['message'] ?? '' }}</div>
                            @empty
                                <span class="text-emerald-600">Sem sinais de risco</span>
                            @endforelse
                        </td>
                        <td class="px-4 py-3 text-right" data-label="Ações">
                            @if ($snap->company)
                                <a href="{{ route('superadmin.companies.show', $snap->company) }}" class="text-brand-600 hover:underline">Abrir</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-zinc-500">
                            Nenhum snapshot calculado ainda. Clique em "Recalcular agora".
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

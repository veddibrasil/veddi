<div class="space-y-6">
    <x-admin.page-header
        title="Saúde das Empresas"
        description="Risco de churn baseado em volume de pedidos, uso de módulos pagos, pendências fiscais e faturas."
    >
        <x-slot:actions>
            <flux:button variant="primary" class="max-sm:min-h-11" wire:click="recalculateAll" wire:loading.attr="disabled" wire:target="recalculateAll">
                <span wire:loading.remove wire:target="recalculateAll">Recalcular agora</span>
                <span wire:loading wire:target="recalculateAll">Recalculando...</span>
            </flux:button>
        </x-slot:actions>
    </x-admin.page-header>

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-xs text-zinc-600 dark:text-zinc-400">Saudáveis</p>
            <p class="num mt-1 text-2xl font-bold text-emerald-700 dark:text-emerald-400">{{ $summary['healthy'] }}</p>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-xs text-zinc-600 dark:text-zinc-400">Atenção</p>
            <p class="num mt-1 text-2xl font-bold text-amber-700 dark:text-amber-400">{{ $summary['attention'] }}</p>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-xs text-zinc-600 dark:text-zinc-400">Em risco</p>
            <p class="num mt-1 text-2xl font-bold text-orange-700 dark:text-orange-400">{{ $summary['at_risk'] }}</p>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-xs text-zinc-600 dark:text-zinc-400">Crítico (Churn)</p>
            <p class="num mt-1 text-2xl font-bold text-red-700 dark:text-red-400">{{ $summary['churning'] }}</p>
        </div>
    </div>

    <div class="flex flex-wrap gap-3">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="Buscar empresa..." aria-label="Buscar empresa" class="w-full sm:w-64" />
        <flux:select wire:model.live="risk" aria-label="Filtrar por risco" class="w-full sm:w-48">
            <option value="">Todos os riscos</option>
            <option value="churning">Crítico</option>
            <option value="at_risk">Em risco</option>
            <option value="attention">Atenção</option>
            <option value="healthy">Saudável</option>
        </flux:select>
        <flux:select wire:model.live="plan" aria-label="Filtrar por plano" class="w-full sm:w-40">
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
                            @php [$riskLabel, $riskClass] = [
                                'healthy' => ['Saudável', 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-200'],
                                'attention' => ['Atenção', 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200'],
                                'at_risk' => ['Em risco', 'bg-orange-100 text-orange-900 dark:bg-orange-900/40 dark:text-orange-200'],
                                'churning' => ['Crítico', 'bg-red-100 text-red-900 dark:bg-red-900/40 dark:text-red-200'],
                            ][$snap->risk_level] ?? [$snap->risk_level, 'bg-zinc-100 text-zinc-700']; @endphp
                            <span class="ml-1 inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $riskClass }}">{{ $riskLabel }}</span>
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
                                <span class="text-emerald-700 dark:text-emerald-400">Sem sinais de risco</span>
                            @endforelse
                        </td>
                        <td class="px-4 py-3 text-right" data-label="Ações">
                            @if ($snap->company)
                                <a href="{{ route('superadmin.companies.show', $snap->company) }}" class="inline-flex min-h-11 items-center px-2 text-brand-700 hover:underline sm:min-h-8 dark:text-brand-300">Abrir</a>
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

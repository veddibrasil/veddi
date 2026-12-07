<div class="space-y-4">
    <x-admin.stock-nav current="counts" />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Contagens</h1>
        @if ($canCount)
            <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreate">
                Nova contagem
            </flux:button>
        @endif
    </div>

    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Painel da contagem ativa --}}
    @if ($countOpen && $activeCount)
        <div class="bg-white border-2 border-amber-500 rounded-xl shadow-sm p-5 space-y-4 dark:bg-zinc-800 dark:border-amber-400">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="font-semibold text-neutral-800 dark:text-neutral-100">
                        Contagem #{{ $activeCount->id }} — {{ $activeCount->branch?->name }}
                    </h2>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                        {{ $activeCount->blind ? 'Contagem cega (esperado oculto)' : 'Contagem aberta' }}
                        @if ($activeCount->scope)
                            — Local: {{ $activeCount->scope }}
                        @endif
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:button size="sm" variant="ghost" wire:click="closeCountPanel">
                        Fechar painel
                    </flux:button>
                    @if ($canCount)
                        <flux:button size="sm" variant="primary"
                                     wire:click="closeCount"
                                     wire:confirm="Fechar a contagem? Os saldos serão ajustados pela diferença contada.">
                            Fechar contagem
                        </flux:button>
                    @endif
                </div>
            </div>

            @if ($activeCountLines && $activeCountLines->isNotEmpty())
                <div class="border rounded-xl overflow-x-auto dark:border-zinc-700">
                    <table class="table-stack w-full text-sm">
                        <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                            <tr>
                                <th class="text-left px-3 py-2.5">Item</th>
                                <th class="text-left px-3 py-2.5 w-16">Unid.</th>
                                @if (!$activeCount->blind)
                                    <th class="text-right px-3 py-2.5 w-28">Esperado</th>
                                @endif
                                <th class="text-right px-3 py-2.5 w-32">Contado</th>
                                @if (!$activeCount->blind)
                                    <th class="text-right px-3 py-2.5 w-28">Diferença</th>
                                @endif
                                <th class="w-20"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($activeCountLines as $line)
                                <tr class="{{ $line->counted_at ? 'bg-green-50 dark:bg-green-900/10' : '' }}">
                                    <td data-label="Item" class="px-3 py-2 font-medium dark:text-neutral-200">
                                        {{ $line->stockItem?->name ?? '—' }}
                                        @if ($line->counted_at)
                                            <flux:icon.check-circle class="inline w-3.5 h-3.5 text-green-500 ml-1" />
                                        @endif
                                    </td>
                                    <td data-label="Unid." class="px-3 py-2 text-neutral-500 dark:text-neutral-400 text-xs">
                                        {{ $line->stockItem?->unit ?? '' }}
                                    </td>
                                    @if (!$activeCount->blind)
                                        <td data-label="Esperado" class="px-3 py-2 text-right text-neutral-500 dark:text-neutral-400">
                                            {{ number_format($line->expected ?? 0, 3, ',', '.') }}
                                        </td>
                                    @endif
                                    <td data-label="Contado" class="px-3 py-2">
                                        <flux:input type="number" step="0.001" min="0" size="sm"
                                                    aria-label="Quantidade contada de {{ $line->stockItem?->name }}"
                                                    wire:model="counted.{{ $line->id }}"
                                                    class="text-right w-full"
                                                    placeholder="0,000" />
                                    </td>
                                    @if (!$activeCount->blind)
                                        @php
                                            $lineCounted = isset($counted[$line->id]) && $counted[$line->id] !== ''
                                                ? (float) $counted[$line->id]
                                                : null;
                                            $diff = $lineCounted !== null ? $lineCounted - (float)($line->expected ?? 0) : null;
                                        @endphp
                                        <td data-label="Diferença" class="px-3 py-2 text-right text-xs font-medium
                                            {{ $diff === null ? 'text-neutral-400' : ($diff > 0 ? 'text-green-600 dark:text-green-400' : ($diff < 0 ? 'text-red-600 dark:text-red-400' : 'text-neutral-500')) }}">
                                            {{ $diff !== null ? number_format($diff, 3, ',', '.') : '—' }}
                                        </td>
                                    @endif
                                    <td class="px-3 py-2 text-right">
                                        @if ($canCount)
                                            <flux:button size="xs" variant="ghost"
                                                         wire:click="saveLine({{ $line->id }})">
                                                Salvar
                                            </flux:button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-neutral-400 dark:text-neutral-500 text-center py-6">
                    Nenhum item encontrado para esta filial/local.
                </p>
            @endif
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700" aria-labelledby="counts-filters-title">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 id="counts-filters-title" class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Filtrar contagens</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" aria-live="polite">
                    {{ $counts->total() }} {{ $counts->total() === 1 ? 'contagem registrada' : 'contagens registradas' }}
                </p>
            </div>
            @if ($hasFilters)
                <flux:button wire:click="resetFilters" variant="ghost" size="sm" icon="x-mark">
                    Limpar filtros
                </flux:button>
            @endif
        </div>

        <div class="max-w-xs">
            <flux:select wire:model.live="branchFilter" label="Filial">
                <flux:select.option value="">Todas as filiais</flux:select.option>
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </section>

    {{-- Lista de contagens --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        @if ($counts->isEmpty())
            <div class="text-center text-neutral-400 dark:text-neutral-500 py-10 text-sm">
                Nenhuma contagem registrada.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="text-left px-4 py-3">#</th>
                            <th class="text-left px-4 py-3">Filial</th>
                            <th class="text-left px-4 py-3">Local</th>
                            <th class="text-center px-4 py-3">Cega</th>
                            <th class="text-center px-4 py-3">Status</th>
                            <th class="text-left px-4 py-3">Fechada em</th>
                            <th class="text-right px-4 py-3">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($counts as $count)
                            <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td data-label="#" class="px-4 py-3 text-neutral-500 dark:text-neutral-400">#{{ $count->id }}</td>
                                <td data-label="Filial" class="px-4 py-3 dark:text-neutral-200">{{ $count->branch?->name ?? '—' }}</td>
                                <td data-label="Local" class="px-4 py-3 text-neutral-500 dark:text-neutral-400">{{ $count->scope ?? '—' }}</td>
                                <td data-label="Cega" class="px-4 py-3 text-center">
                                    {{ $count->blind ? 'Sim' : 'Não' }}
                                </td>
                                <td data-label="Status" class="px-4 py-3 text-center">
                                    @if ($count->status === 'open')
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400">
                                            Em andamento
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-400">
                                            Fechada
                                        </span>
                                    @endif
                                </td>
                                <td data-label="Fechada em" class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs">
                                    {{ $count->closed_at?->format('d/m/Y H:i') ?? '—' }}
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex gap-1 justify-end">
                                        @if ($count->status === 'open')
                                            <flux:button size="xs" variant="ghost"
                                                         wire:click="openCount({{ $count->id }})">
                                                Continuar
                                            </flux:button>
                                            @if ($canCount)
                                                <flux:button size="xs" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                                             wire:click="discardCount({{ $count->id }})"
                                                             wire:confirm="Descartar esta contagem em andamento?">
                                                    Descartar
                                                </flux:button>
                                            @endif
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($counts->hasPages())
                <div class="px-4 py-3 border-t dark:border-zinc-700">
                    {{ $counts->links() }}
                </div>
            @endif
        @endif
    </div>

    {{-- Modal nova contagem --}}
    <flux:modal name="new-count" class="w-full max-w-md">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Nova contagem</flux:heading>
                <flux:subheading class="mt-1">Abre um inventário físico para conciliar os saldos dos insumos da filial.</flux:subheading>
            </div>

            <div class="space-y-4">
                <flux:select wire:model="new_branch_id" label="Filial *">
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="new_scope" label="Local / escopo (opcional)" placeholder="Ex: Freezer 1, Prateleira A..." />

                <div class="flex items-center gap-2">
                    <flux:checkbox wire:model="new_blind" id="new_blind" />
                    <label for="new_blind" class="text-sm text-neutral-700 dark:text-neutral-300 cursor-pointer">
                        Contagem cega (ocultar saldo esperado)
                    </label>
                </div>
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="createCount" wire:loading.attr="disabled" wire:target="createCount">
                    <span wire:loading.remove wire:target="createCount">Iniciar contagem</span>
                    <span wire:loading wire:target="createCount">Iniciando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>

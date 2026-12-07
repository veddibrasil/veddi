<div class="space-y-4">
    <div class="flex items-center justify-between">
        <h1 class="text-2xl font-bold text-neutral-800 dark:text-neutral-100">Contagens</h1>
        @if ($canCount)
            <flux:button size="sm" icon="plus" x-on:click="$flux.modal('new-count').show()">
                Nova contagem
            </flux:button>
        @endif
    </div>

    @if (session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    {{-- Painel da contagem ativa --}}
    @if ($countOpen && $activeCount)
        <div class="bg-white border-2 border-blue-500 rounded-xl shadow-sm p-5 space-y-4 dark:bg-zinc-800 dark:border-blue-600">
            <div class="flex items-center justify-between">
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
                <div class="flex gap-2">
                    <flux:button size="sm" variant="ghost" wire:click="closeCountPanel">
                        Fechar painel
                    </flux:button>
                    @if ($canCount)
                        <flux:button size="sm" variant="filled"
                                     wire:click="closeCount"
                                     wire:confirm="Fechar a contagem? Os saldos serão ajustados pela diferença contada.">
                            Fechar contagem
                        </flux:button>
                    @endif
                </div>
            </div>

            @if ($activeCountLines && $activeCountLines->isNotEmpty())
                <div class="border rounded-lg overflow-x-auto dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs">
                            <tr>
                                <th class="text-left px-3 py-2">Item</th>
                                <th class="text-left px-3 py-2 w-16">Unid.</th>
                                @if (!$activeCount->blind)
                                    <th class="text-right px-3 py-2 w-28">Esperado</th>
                                @endif
                                <th class="text-right px-3 py-2 w-32">Contado</th>
                                @if (!$activeCount->blind)
                                    <th class="text-right px-3 py-2 w-28">Diferença</th>
                                @endif
                                <th class="w-20"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($activeCountLines as $line)
                                <tr class="{{ $line->counted_at ? 'bg-green-50 dark:bg-green-900/10' : '' }}">
                                    <td class="px-3 py-2 font-medium dark:text-neutral-200">
                                        {{ $line->stockItem?->name ?? '—' }}
                                        @if ($line->counted_at)
                                            <flux:icon.check-circle class="inline w-3.5 h-3.5 text-green-500 ml-1" />
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 text-neutral-500 dark:text-neutral-400 text-xs">
                                        {{ $line->stockItem?->unit ?? '' }}
                                    </td>
                                    @if (!$activeCount->blind)
                                        <td class="px-3 py-2 text-right text-neutral-500 dark:text-neutral-400">
                                            {{ number_format($line->expected ?? 0, 3, ',', '.') }}
                                        </td>
                                    @endif
                                    <td class="px-3 py-2">
                                        <flux:input type="number" step="0.001" min="0" size="sm"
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
                                        <td class="px-3 py-2 text-right text-xs font-medium
                                            {{ $diff === null ? 'text-neutral-400' : ($diff > 0 ? 'text-green-600 dark:text-green-400' : ($diff < 0 ? 'text-red-600 dark:text-red-400' : 'text-neutral-500')) }}">
                                            {{ $diff !== null ? number_format($diff, 3, ',', '.') : '—' }}
                                        </td>
                                    @endif
                                    <td class="px-3 py-2">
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
    <div class="bg-white border rounded-xl shadow-sm p-4 dark:bg-zinc-800 dark:border-zinc-700">
        <div class="flex flex-wrap gap-3 items-end">
            <div class="flex-1 min-w-36">
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial</label>
                <flux:select wire:model.live="branchFilter">
                    <flux:select.option value="">Todas</flux:select.option>
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </div>
    </div>

    {{-- Lista de contagens --}}
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
        @if ($counts->isEmpty())
            <div class="text-center text-neutral-400 dark:text-neutral-500 py-10 text-sm">
                Nenhuma contagem registrada.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs">
                        <tr>
                            <th class="text-left px-4 py-3">#</th>
                            <th class="text-left px-4 py-3">Filial</th>
                            <th class="text-left px-4 py-3">Local</th>
                            <th class="text-center px-4 py-3">Cega</th>
                            <th class="text-center px-4 py-3">Status</th>
                            <th class="text-left px-4 py-3">Fechada em</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($counts as $count)
                            <tr class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
                                <td class="px-4 py-3 text-neutral-500 dark:text-neutral-400">{{ $count->id }}</td>
                                <td class="px-4 py-3 dark:text-neutral-200">{{ $count->branch?->name ?? '—' }}</td>
                                <td class="px-4 py-3 text-neutral-500 dark:text-neutral-400">{{ $count->scope ?? '—' }}</td>
                                <td class="px-4 py-3 text-center">
                                    {{ $count->blind ? 'Sim' : 'Não' }}
                                </td>
                                <td class="px-4 py-3 text-center">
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
                                <td class="px-4 py-3 text-neutral-500 dark:text-neutral-400 text-xs">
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
                                                <flux:button size="xs" variant="ghost" class="text-red-600"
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
            <div class="px-4 py-3 border-t dark:border-zinc-700">
                {{ $counts->links() }}
            </div>
        @endif
    </div>

    {{-- Modal nova contagem --}}
    <flux:modal name="new-count" class="w-full max-w-md">
        <div class="p-5 space-y-4">
            <h2 class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">Nova contagem</h2>
            <div>
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Filial *</label>
                <flux:select wire:model="new_branch_id">
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div>
                <label class="block text-xs font-medium text-neutral-500 mb-1 dark:text-neutral-400">Local / escopo (opcional)</label>
                <flux:input wire:model="new_scope" placeholder="Ex: Freezer 1, Prateleira A..." />
            </div>
            <div class="flex items-center gap-2">
                <flux:checkbox wire:model="new_blind" id="new_blind" />
                <label for="new_blind" class="text-sm text-neutral-700 dark:text-neutral-300">
                    Contagem cega (ocultar saldo esperado)
                </label>
            </div>
            <div class="flex justify-end gap-2">
                <flux:button variant="ghost" x-on:click="$flux.modal('new-count').close()">Cancelar</flux:button>
                <flux:button variant="filled"
                             wire:click="createCount"
                             x-on:click="$flux.modal('new-count').close()">
                    Iniciar contagem
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>

<div class="space-y-4">
    <x-admin.unsaved-guard
        :save="['saveLine', 'adjustLineBy', 'confirmExpected', 'closeCount', 'closeCountPanel']"
        :ignore="['branchFilter', 'openFilter', 'activeSearch', 'activeFilter', 'scanMode', 'showViewModal', 'viewingCountId', 'new_branch_id', 'new_scope', 'new_blind']"
    />

    <div class="print:hidden space-y-4">
        <x-admin.page-header title="Contagens" description="Conte o estoque físico e acerte o saldo do sistema.">
            <x-slot:actions>
                @if ($canCount)
                    <flux:button variant="primary" icon="plus" wire:click="openCreate" data-stock-new-btn>
                        Nova contagem
                    </flux:button>
                @endif
            </x-slot:actions>
        </x-admin.page-header>

        <x-admin.stock-nav current="counts" />

        @if ($setupStep !== null && $canCount)
            <div class="flex flex-wrap items-center justify-end gap-2">
                <flux:button variant="primary" icon="plus" wire:click="openCreate" data-stock-new-btn>
                    Nova contagem
                </flux:button>
            </div>
        @endif

        @if (session('status'))
            <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
                {{ session('status') }}
            </div>
        @endif
    </div>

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
                <div class="flex flex-wrap gap-2 print:hidden">
                    <flux:button size="sm" variant="ghost" icon="printer" type="button" x-on:click="window.print()">
                        Imprimir folha
                    </flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="closeCountPanel">
                        Fechar painel
                    </flux:button>
                    @if ($canCount)
                        <flux:button size="sm" variant="primary"
                                     wire:click="closeCount"
                                     wire:loading.attr="disabled"
                                     wire:target="closeCount"
                                     wire:confirm="Os saldos serão ajustados pela diferença contada."
                                     data-confirm-title="Fechar a contagem?"
                                     data-confirm-action="Fechar contagem"
                                     data-confirm-variant="primary">
                            <span wire:loading.remove wire:target="closeCount">Fechar contagem</span>
                            <span wire:loading wire:target="closeCount">Fechando...</span>
                        </flux:button>
                    @endif
                </div>
            </div>

            @if ($canCount)
                <div class="space-y-2 print:hidden">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-xs font-medium text-neutral-600 dark:text-neutral-300">Modo do leitor:</span>
                        <div class="inline-flex rounded-lg border border-neutral-200 dark:border-zinc-700 p-0.5 bg-neutral-50 dark:bg-zinc-900">
                            <button
                                type="button"
                                wire:click="$set('scanMode', 'increment')"
                                aria-pressed="{{ $scanMode === 'increment' ? 'true' : 'false' }}"
                                class="min-h-9 px-3 rounded-md text-xs font-medium transition-colors {{ $scanMode === 'increment' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}"
                            >
                                Somar (+1 por bip)
                            </button>
                            <button
                                type="button"
                                wire:click="$set('scanMode', 'locate')"
                                aria-pressed="{{ $scanMode === 'locate' ? 'true' : 'false' }}"
                                class="min-h-9 px-3 rounded-md text-xs font-medium transition-colors {{ $scanMode === 'locate' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}"
                            >
                                Localizar e digitar
                            </button>
                        </div>
                    </div>
                    <x-admin.barcode-bar
                        :continuous-camera="true"
                        :compact="true"
                        placeholder="Bipe um item para {{ $scanMode === 'increment' ? 'somar +1 automaticamente' : 'localizar na lista' }}..."
                    />
                </div>
            @endif

            {{-- Progresso e filtros rápidos da contagem ativa --}}
            @if ($totalActiveLines > 0)
                @php $progressPct = (int) round(($countedActiveLines / max(1, $totalActiveLines)) * 100); @endphp
                <div class="space-y-2.5 print:hidden">
                    <div class="flex items-center justify-between text-xs text-neutral-600 dark:text-neutral-300">
                        <span class="font-medium">Progresso: {{ $countedActiveLines }} / {{ $totalActiveLines }} contados ({{ $progressPct }}%)</span>
                        <span class="text-neutral-500 dark:text-neutral-400">Salva automaticamente ao sair do campo</span>
                    </div>
                    <div
                        role="progressbar"
                        aria-label="Progresso da contagem"
                        aria-valuenow="{{ $progressPct }}"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        class="w-full h-2 rounded-full bg-neutral-100 dark:bg-zinc-700 overflow-hidden"
                    >
                        <div class="h-full bg-brand-500 transition-all duration-200" style="width: {{ $progressPct }}%"></div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1 print:hidden">
                        <div data-unsaved-ignore class="inline-flex flex-wrap rounded-lg border border-neutral-200 dark:border-zinc-700 p-0.5 bg-neutral-50 dark:bg-zinc-900">
                            <button type="button" wire:click="$set('activeFilter', 'all')"
                                aria-pressed="{{ $activeFilter === 'all' ? 'true' : 'false' }}"
                                class="min-h-9 max-sm:min-h-11 px-3 rounded-md text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $activeFilter === 'all' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}">
                                Todos ({{ $totalActiveLines }})
                            </button>
                            <button type="button" wire:click="$set('activeFilter', 'pending')"
                                aria-pressed="{{ $activeFilter === 'pending' ? 'true' : 'false' }}"
                                class="min-h-9 max-sm:min-h-11 px-3 rounded-md text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $activeFilter === 'pending' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}">
                                Pendentes ({{ $totalActiveLines - $countedActiveLines }})
                            </button>
                            @if (! $activeCount->blind)
                                <button type="button" wire:click="$set('activeFilter', 'divergent')"
                                    aria-pressed="{{ $activeFilter === 'divergent' ? 'true' : 'false' }}"
                                    class="min-h-9 max-sm:min-h-11 px-3 rounded-md text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $activeFilter === 'divergent' ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300' }}">
                                    Com divergência
                                </button>
                            @endif
                        </div>

                        <div data-unsaved-ignore class="w-full sm:w-64">
                            <flux:input wire:model.live.debounce.200ms="activeSearch" size="sm" icon="magnifying-glass" aria-label="Filtrar item na contagem" placeholder="Filtrar item na contagem..." clearable />
                        </div>
                    </div>
                </div>
            @endif

            @if ($activeCountLines && $activeCountLines->isNotEmpty())
                <div class="border rounded-xl overflow-x-auto dark:border-zinc-700">
                    <table class="table-stack w-full text-sm">
                        <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                            <tr>
                                <th scope="col" class="text-left px-3 py-2.5">Item</th>
                                <th scope="col" class="text-left px-3 py-2.5 w-16">Unid.</th>
                                @if (!$activeCount->blind)
                                    <th scope="col" class="text-right px-3 py-2.5 w-28">Esperado</th>
                                @endif
                                <th scope="col" class="text-right px-3 py-2.5 w-32">Contado</th>
                                @if (!$activeCount->blind)
                                    <th scope="col" class="text-right px-3 py-2.5 w-28">Diferença</th>
                                @endif
                                <th scope="col" class="w-20 print:hidden"><span class="sr-only">Ações</span></th>
                            </tr>
                        </thead>
                        <tbody x-enter-next="document.activeElement?.blur()" class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($activeCountLines as $line)
                                <tr id="count-line-{{ $line->id }}" wire:key="count-line-{{ $line->id }}" class="{{ $line->counted_at ? 'bg-green-50 dark:bg-green-900/10' : '' }}">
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
                                        @php
                                            $si = $line->stockItem;
                                            $hasPurchaseUnit = $si && $si->purchase_unit_name && (float) $si->purchase_unit_factor > 1;
                                        @endphp
                                        <div class="hidden print:block text-right font-mono text-xs text-neutral-900">
                                            @if (isset($counted[$line->id]) && $counted[$line->id] !== '')
                                                {{ number_format((float) $counted[$line->id], 3, ',', '.') }}
                                            @else
                                                __________
                                            @endif
                                        </div>
                                        <div class="flex items-center gap-1 print:hidden">
                                            @if ($canCount)
                                                <button type="button" wire:click="adjustLineBy({{ $line->id }}, -1)"
                                                    aria-label="Subtrair 1 de {{ $si?->name }}"
                                                    class="inline-flex items-center justify-center min-h-11 min-w-11 sm:min-h-8 sm:min-w-8 rounded-lg border border-neutral-200 text-neutral-600 hover:bg-neutral-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-zinc-600 dark:text-neutral-300 dark:hover:bg-zinc-700 text-sm font-semibold">
                                                    -
                                                </button>
                                            @endif
                                            <flux:input id="count-input-{{ $line->id }}" type="number" step="0.001" min="0" size="sm"
                                                        aria-label="Quantidade contada de {{ $si?->name }}"
                                                        wire:model.blur="counted.{{ $line->id }}"
                                                        class="text-right w-full min-w-[76px]"
                                                        placeholder="0,000" />
                                            @if ($canCount)
                                                <button type="button" wire:click="adjustLineBy({{ $line->id }}, 1)"
                                                    aria-label="Somar 1 em {{ $si?->name }}"
                                                    class="inline-flex items-center justify-center min-h-11 min-w-11 sm:min-h-8 sm:min-w-8 rounded-lg border border-neutral-200 text-neutral-600 hover:bg-neutral-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-zinc-600 dark:text-neutral-300 dark:hover:bg-zinc-700 text-sm font-semibold">
                                                    +
                                                </button>
                                            @endif
                                        </div>
                                        @error("counted.{$line->id}")
                                            <p role="alert" class="text-[11px] text-red-600 dark:text-red-400 mt-1 text-right">{{ $message }}</p>
                                        @enderror
                                        @if ($canCount && $hasPurchaseUnit)
                                            <div class="mt-1 flex justify-end print:hidden">
                                                <button type="button"
                                                    wire:click="adjustLineBy({{ $line->id }}, {{ (float) $si->purchase_unit_factor }})"
                                                    class="inline-flex items-center max-sm:min-h-11 px-2.5 py-0.5 rounded text-[11px] font-medium bg-brand-50 text-brand-800 border border-brand-200 hover:bg-brand-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:bg-brand-900/30 dark:text-brand-300 dark:border-brand-800">
                                                    +1 {{ $si->purchase_unit_name }} ({{ (float) $si->purchase_unit_factor }} {{ $si->unit }})
                                                </button>
                                            </div>
                                        @endif
                                    </td>
                                    @if (!$activeCount->blind)
                                        @php
                                            $lineCounted = isset($counted[$line->id]) && $counted[$line->id] !== ''
                                                ? (float) $counted[$line->id]
                                                : null;
                                            $diff = $lineCounted !== null ? $lineCounted - (float)($line->expected ?? 0) : null;
                                        @endphp
                                        <td data-label="Diferença" class="px-3 py-2 text-right text-xs font-medium
                                            {{ $diff === null ? 'text-neutral-500 dark:text-neutral-400' : ($diff > 0 ? 'text-green-700 dark:text-green-400' : ($diff < 0 ? 'text-red-600 dark:text-red-400' : 'text-neutral-600 dark:text-neutral-400')) }}">
                                            {{ $diff !== null ? ($diff > 0 ? '+' : '').number_format($diff, 3, ',', '.') : '—' }}
                                        </td>
                                    @endif
                                    <td class="px-3 py-2 text-right whitespace-nowrap print:hidden">
                                        @if ($canCount)
                                            <div class="inline-flex items-center gap-1.5">
                                                @if (! $activeCount->blind)
                                                    <button type="button"
                                                        wire:click="confirmExpected({{ $line->id }})"
                                                        wire:loading.attr="disabled"
                                                        wire:target="confirmExpected({{ $line->id }})"
                                                        title="Confirmar igual ao esperado"
                                                        aria-label="Confirmar {{ $line->stockItem?->name }} igual ao esperado"
                                                        class="inline-flex items-center justify-center gap-1 min-h-9 max-sm:min-h-11 px-2.5 sm:min-h-8 rounded-md border border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:bg-emerald-900/30 dark:border-emerald-700 dark:text-emerald-300 text-xs font-medium disabled:opacity-50">
                                                        ✓ <span>Igual</span>
                                                    </button>
                                                @endif
                                                <span wire:loading wire:target="counted.{{ $line->id }},saveLine({{ $line->id }}),adjustLineBy({{ $line->id }}),confirmExpected({{ $line->id }})" class="text-[11px] text-neutral-500 dark:text-neutral-400 px-1.5">Salvando...</span>
                                                <span wire:loading.remove wire:target="counted.{{ $line->id }},saveLine({{ $line->id }}),adjustLineBy({{ $line->id }}),confirmExpected({{ $line->id }})">
                                                    @if ($lastSavedLineId === $line->id)
                                                        <span role="status" class="text-[11px] font-medium text-emerald-700 dark:text-emerald-400 px-1.5 transition-opacity">Salvo ✓</span>
                                                    @elseif ($line->counted_at)
                                                        <span class="text-[11px] text-neutral-500 dark:text-neutral-400 px-1">Contado</span>
                                                    @else
                                                        <flux:button size="xs" variant="ghost"
                                                                     class="max-sm:min-h-11"
                                                                     wire:click="saveLine({{ $line->id }})"
                                                                     wire:loading.attr="disabled"
                                                                     wire:target="saveLine({{ $line->id }})">
                                                            Gravar
                                                        </flux:button>
                                                    @endif
                                                </span>
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-neutral-500 dark:text-neutral-400 text-center py-6">
                    Nenhum item encontrado para esta filial/local.
                </p>
            @endif
        </div>
    @endif

    {{-- Filtros --}}
    <section class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700 print:hidden" aria-labelledby="counts-filters-title">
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
    <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700 {{ $countOpen ? 'print:hidden' : '' }}">
        @if ($counts->isEmpty())
            <div class="text-center text-neutral-500 dark:text-neutral-400 py-12 px-4 space-y-3">
                <p class="text-sm">Nenhuma contagem registrada.</p>
                @if ($canCount && ! $hasFilters)
                    <div>
                        <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreate">
                            Nova contagem
                        </flux:button>
                    </div>
                @endif
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-neutral-500 dark:text-neutral-400 text-xs uppercase tracking-wide">
                        <tr>
                            <th scope="col" class="text-left px-4 py-3">#</th>
                            <th scope="col" class="text-left px-4 py-3">Filial</th>
                            <th scope="col" class="text-left px-4 py-3">Local</th>
                            <th scope="col" class="text-center px-4 py-3">Cega</th>
                            <th scope="col" class="text-center px-4 py-3">Status</th>
                            <th scope="col" class="text-left px-4 py-3">Fechada em</th>
                            <th scope="col" class="text-right px-4 py-3">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($counts as $count)
                            <tr wire:key="count-{{ $count->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/30">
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
                                    <div class="flex gap-1 justify-end flex-wrap">
                                        @if ($count->status === 'open')
                                            <flux:button size="xs" variant="ghost"
                                                         wire:click="openCount({{ $count->id }})">
                                                Continuar
                                            </flux:button>
                                            @if ($canCount)
                                                <flux:button size="xs" variant="ghost" class="!text-red-600 dark:!text-red-400"
                                                             wire:click="discardCount({{ $count->id }})"
                                                             wire:loading.attr="disabled"
                                                             wire:target="discardCount({{ $count->id }})"
                                                             wire:confirm="Esta contagem em andamento será descartada sem alterar os saldos."
                                                             data-confirm-title="Descartar contagem?"
                                                             data-confirm-action="Descartar"
                                                             data-confirm-variant="danger">
                                                    Descartar
                                                </flux:button>
                                            @endif
                                        @else
                                            <flux:button size="xs" variant="ghost"
                                                         wire:click="openView({{ $count->id }})">
                                                Ver detalhes
                                            </flux:button>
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
        <div x-enter-next="$wire.createCount()" class="space-y-5">
            <div>
                <flux:heading size="lg">Nova contagem</flux:heading>
                <flux:subheading class="mt-1">Abre um inventário físico para conciliar os saldos dos insumos da filial.</flux:subheading>
            </div>

            <div class="space-y-4">
    <x-admin.unsaved-guard
        :save="['saveLine', 'adjustLineBy', 'confirmExpected', 'closeCount', 'closeCountPanel']"
        :ignore="['branchFilter', 'openFilter', 'activeSearch', 'activeFilter', 'scanMode', 'showViewModal', 'viewingCountId', 'new_branch_id', 'new_scope', 'new_blind']"
    />
                <flux:select wire:model="new_branch_id" label="Filial *">
                    @foreach ($branches as $branch)
                        <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div>
                    <flux:input wire:model="new_scope" label="Local / escopo (opcional)" placeholder="Ex: Freezer 1, Prateleira A..." />
                    @if (! empty($locationSuggestions))
                        <div class="flex flex-wrap gap-1.5 mt-2">
                            @foreach ($locationSuggestions as $loc)
                                <button type="button"
                                    wire:click="$set('new_scope', '{{ addslashes($loc) }}')"
                                    class="px-2 py-0.5 rounded-full text-xs border border-neutral-200 bg-neutral-50 text-neutral-700 hover:bg-brand-50 hover:border-brand-300 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-200">
                                    {{ $loc }}
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>

                <div class="flex items-center gap-2">
                    <flux:checkbox wire:model="new_blind" id="new_blind" aria-label="Contagem cega" />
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

    {{-- Micro-modal: vincular código desconhecido a item da contagem --}}
    <flux:modal wire:model.self="showBarcodeLinkModal" class="w-full max-w-md">
        <div class="space-y-4">
    <x-admin.unsaved-guard
        :save="['saveLine', 'adjustLineBy', 'confirmExpected', 'closeCount', 'closeCountPanel']"
        :ignore="['branchFilter', 'openFilter', 'activeSearch', 'activeFilter', 'scanMode', 'showViewModal', 'viewingCountId', 'new_branch_id', 'new_scope', 'new_blind']"
    />
            <div>
                <flux:heading size="lg">Vincular código de barras</flux:heading>
                <flux:subheading class="mt-1">
                    Código <code class="font-mono font-semibold">{{ $unknownBarcode }}</code> não cadastrado. Associe a um item desta contagem para contabilizar agora.
                </flux:subheading>
            </div>

            <div>
                <select
                    wire:model="linkStockItemId"
                    aria-label="Item da contagem"
                    class="w-full text-sm border border-neutral-300 rounded-lg px-2.5 py-2 bg-white text-neutral-800 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100"
                >
                    <option value="">Selecione um item...</option>
                    @if ($allActiveCountLines->isNotEmpty())
                        @foreach ($allActiveCountLines as $l)
                            @if ($l->stockItem)
                                <option value="{{ $l->stock_item_id }}">{{ $l->stockItem->name }} ({{ $l->stockItem->unit }})</option>
                            @endif
                        @endforeach
                    @endif
                </select>
                @error('linkStockItemId') <p role="alert" class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
            </div>

            <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="$set('showBarcodeLinkModal', false)">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="linkUnknownBarcodeToItem" wire:loading.attr="disabled" wire:target="linkUnknownBarcodeToItem">
                    <span wire:loading.remove wire:target="linkUnknownBarcodeToItem">Vincular e contar</span>
                    <span wire:loading wire:target="linkUnknownBarcodeToItem">Vinculando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Modal: visualização somente leitura de contagem fechada --}}
    <flux:modal wire:model.self="showViewModal" @close="closeView" class="w-full max-w-2xl">
        @if ($viewingCount)
            <div class="space-y-4">
    <x-admin.unsaved-guard
        :save="['saveLine', 'adjustLineBy', 'confirmExpected', 'closeCount', 'closeCountPanel']"
        :ignore="['branchFilter', 'openFilter', 'activeSearch', 'activeFilter', 'scanMode', 'showViewModal', 'viewingCountId', 'new_branch_id', 'new_scope', 'new_blind']"
    />
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <flux:heading size="lg">Contagem #{{ $viewingCount->id }} — {{ $viewingCount->branch?->name ?? '—' }}</flux:heading>
                        <flux:subheading class="mt-1">
                            {{ $viewingCount->blind ? 'Contagem cega' : 'Contagem aberta' }}
                            @if ($viewingCount->scope) · Local: {{ $viewingCount->scope }} @endif
                            @if ($viewingCount->closed_at) · Fechada em {{ $viewingCount->closed_at->format('d/m/Y H:i') }} @endif
                        </flux:subheading>
                    </div>
                    <flux:button size="xs" variant="ghost" icon="printer" type="button" x-on:click="window.print()" class="print:hidden">
                        Imprimir
                    </flux:button>
                </div>

                <div class="border rounded-xl overflow-x-auto dark:border-zinc-700 max-h-[60vh] print:max-h-none print:overflow-visible">
                    <table class="table-stack w-full text-sm">
                        <thead class="bg-neutral-50 dark:bg-zinc-700/50 text-xs uppercase tracking-wide text-neutral-600 dark:text-neutral-300">
                            <tr>
                                <th scope="col" class="text-left px-3 py-2">Item</th>
                                <th scope="col" class="text-right px-3 py-2">Esperado</th>
                                <th scope="col" class="text-right px-3 py-2">Contado</th>
                                <th scope="col" class="text-right px-3 py-2">Diferença</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($viewingCount->lines as $vl)
                                @php
                                    $vUnit = $vl->stockItem?->unit ?? 'un';
                                    $vDiff = $vl->counted !== null ? (float) $vl->counted - (float) ($vl->expected ?? 0) : null;
                                @endphp
                                <tr wire:key="view-count-line-{{ $vl->id }}">
                                    <td data-label="Item" class="px-3 py-2 text-neutral-800 dark:text-neutral-100">{{ $vl->stockItem?->name ?? '—' }}</td>
                                    <td data-label="Esperado" class="px-3 py-2 text-right font-mono text-xs text-neutral-600 dark:text-neutral-300">
                                        {{ \App\Support\StockUnit::format((float) ($vl->expected ?? 0), $vUnit) }}
                                    </td>
                                    <td data-label="Contado" class="px-3 py-2 text-right font-mono text-xs text-neutral-800 dark:text-neutral-100">
                                        {{ $vl->counted !== null ? \App\Support\StockUnit::format((float) $vl->counted, $vUnit) : 'Não contado' }}
                                    </td>
                                    <td data-label="Diferença" class="px-3 py-2 text-right font-mono text-xs font-semibold {{ $vDiff === null ? 'text-neutral-500' : ($vDiff > 0 ? 'text-green-700 dark:text-green-400' : ($vDiff < 0 ? 'text-red-600 dark:text-red-400' : 'text-neutral-500')) }}">
                                        @if ($vDiff === null)
                                            —
                                        @else
                                            {{ $vDiff > 0 ? '+' : '' }}{{ \App\Support\StockUnit::format($vDiff, $vUnit) }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="flex justify-end pt-2 border-t dark:border-zinc-700 print:hidden">
                    <flux:button variant="ghost" wire:click="closeView">Fechar</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>

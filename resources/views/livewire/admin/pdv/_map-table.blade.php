@php
    /** Mesa do mapa do salão (PDV): cor pelo estado da comanda. $class/$style posicionam no mapa. */
    $tableTabs = $tabsByTable->get($table->id, collect());
    $tableOpenCount = $tableTabs->count();
    $tableBalance = (float) $tableTabs->sum(fn ($tab) => $tab->tabBalance());
    $hasBillRequested = $tableTabs->contains(fn ($t) => $t->bill_requested_at !== null);
    $oldestTab = $tableTabs->sortBy('created_at')->first();
    $idleOver30 = $tableOpenCount > 0 && $oldestTab && $oldestTab->updated_at->lt(now()->subMinutes(30));
    $mapTone = match (true) {
        $hasBillRequested => 'border-violet-500 bg-violet-50 dark:bg-violet-950/30',
        $idleOver30 => 'border-amber-500 bg-amber-50 dark:bg-amber-950/30',
        $tableOpenCount > 0 => 'border-brand-500 bg-brand-50 dark:bg-brand-900/25',
        default => 'border-neutral-300 bg-white dark:border-zinc-700 dark:bg-zinc-800',
    };
    $stateLabel = match (true) {
        $hasBillRequested => 'conta pedida',
        $tableOpenCount > 0 => 'ocupada',
        default => 'livre',
    };
@endphp
<button
    type="button"
    wire:click="openTableCard({{ $table->id }})"
    aria-label="Mesa {{ $table->number }}, {{ $stateLabel }}, {{ $table->capacity ?: 4 }} lugares"
    class="flex flex-col items-center justify-center border-2 p-2 text-center transition hover:shadow focus-visible:outline-2 focus-visible:outline-brand-500 {{ $table->shape === 'round' ? 'rounded-full' : 'rounded-xl' }} {{ $mapTone }} {{ $class ?? 'min-h-24 min-w-28' }}"
    @isset($style) style="{{ $style }}" @endisset
>
    <span class="text-sm font-bold">Mesa {{ $table->number }}</span>
    <span class="text-[11px] text-neutral-600 dark:text-neutral-300">{{ $table->capacity ?: 4 }} lug.</span>
    @if ($tableOpenCount > 0)
        <span class="num mt-0.5 text-xs font-semibold">R$ {{ number_format($tableBalance, 2, ',', '.') }}</span>
        @if ($oldestTab)
            <span class="text-[10px] text-neutral-600 dark:text-neutral-300">{{ $oldestTab->created_at->diffForHumans(short: true) }}</span>
        @endif
    @else
        <span class="mt-0.5 text-[11px] text-neutral-600 dark:text-neutral-300">Livre</span>
    @endif
</button>

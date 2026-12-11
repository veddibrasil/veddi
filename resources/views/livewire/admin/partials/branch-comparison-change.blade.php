{{-- Variação sobre o período anterior: seta + texto, nunca só a cor. --}}
@if ($change === null)
    <span class="text-xs text-neutral-500 dark:text-neutral-400">sem base</span>
@elseif ($change > 0)
    <span class="inline-flex items-center gap-0.5 text-xs font-semibold text-green-700 dark:text-green-400">
        <flux:icon.arrow-trending-up class="size-3.5" aria-hidden="true" /> +{{ number_format($change, 1, ',', '.') }}%
    </span>
@elseif ($change < 0)
    <span class="inline-flex items-center gap-0.5 text-xs font-semibold text-red-700 dark:text-red-400">
        <flux:icon.arrow-trending-down class="size-3.5" aria-hidden="true" /> {{ number_format($change, 1, ',', '.') }}%
    </span>
@else
    <span class="text-xs font-semibold text-neutral-600 dark:text-neutral-300">0%</span>
@endif

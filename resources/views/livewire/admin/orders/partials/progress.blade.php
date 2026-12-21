@if($progress)
    @php
        // $onDark: layout sempre escuro (KDS/TV): o variant dark: nao se aplica ali, entao usa tons claros fixos.
        $onDark = $onDark ?? false;
        $barClass = match ($progress['tone']) {
            'danger' => 'bg-red-500',
            'warn' => 'bg-amber-500',
            default => 'bg-emerald-500',
        };
        $timeTextClass = $onDark
            ? match ($progress['tone']) {
                'danger' => 'text-red-400 font-semibold',
                'warn' => 'text-amber-400 font-medium',
                default => 'text-slate-300',
            }
            : match ($progress['tone']) {
                'danger' => 'text-red-600 dark:text-red-400 font-semibold',
                'warn' => 'text-amber-700 dark:text-amber-400 font-medium',
                default => 'text-neutral-500 dark:text-neutral-400',
            };
    @endphp
    <div class="mt-2 space-y-1.5">
        <div class="flex items-center justify-between {{ $onDark ? 'text-base font-semibold' : 'text-[11px]' }} num {{ $timeTextClass }}">
            <span>{{ $progress['elapsed_minutes'] }} min</span>
            <span>{{ $progress['delayed'] ? 'Atrasado' : 'Meta '.$progress['target_minutes'].' min' }}</span>
        </div>
        <div role="progressbar" aria-valuenow="{{ $progress['pct'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Tempo de preparo" class="{{ $onDark ? 'h-3 bg-slate-700' : 'h-1.5 bg-neutral-100 dark:bg-zinc-700' }} w-full overflow-hidden rounded-full">
            <div class="h-full rounded-full transition-all {{ $barClass }}" style="width: {{ max(6, $progress['pct']) }}%"></div>
        </div>
    </div>
@endif

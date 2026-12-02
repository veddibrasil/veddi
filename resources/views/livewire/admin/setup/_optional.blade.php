<ul class="divide-y divide-neutral-200 rounded-xl border bg-white dark:divide-zinc-700 dark:bg-zinc-800 dark:border-zinc-700">
    @foreach ($optional as $item)
        <li class="flex flex-wrap items-center gap-3 p-4">
            @if ($item['done'])
                <flux:icon.check-circle variant="solid" class="size-5 shrink-0 text-green-600" />
                <span class="sr-only">Concluído:</span>
            @elseif ($item['skipped'])
                <flux:icon.clock class="size-5 shrink-0 text-neutral-400" />
                <span class="sr-only">Adiado:</span>
            @else
                <span class="size-5 shrink-0 rounded-full border-2 border-neutral-300 dark:border-zinc-500" aria-hidden="true"></span>
                <span class="sr-only">Pendente:</span>
            @endif
            <div class="min-w-0 flex-1 basis-48">
                <h3 class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $item['title'] }}</h3>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $intros[$item['key']] }}</p>
            </div>
            <flux:button size="sm" icon-trailing="arrow-right" :href="$this->stepUrl($item['key'])" :aria-label="($item['done'] ? 'Rever ' : 'Abrir ').$item['title']">
                {{ $item['done'] ? 'Rever' : 'Abrir' }}
            </flux:button>
        </li>
    @endforeach
</ul>

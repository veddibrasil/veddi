@php
    $acquiredKeys = array_keys($acquiredModuleSteps ?? []);
    $acquiredItems = $optional->only($acquiredKeys);
    $otherOptional = $optional->except($acquiredKeys);
@endphp

@if ($acquiredItems->isNotEmpty())
    <div class="space-y-2">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-[#7A00A3] dark:text-purple-300">
            Seus módulos adquiridos (configuração e aulas)
        </h3>
        <ul class="divide-y divide-purple-100 rounded-xl border border-purple-200 bg-white dark:divide-zinc-700 dark:border-purple-800/60 dark:bg-zinc-800">
            @foreach ($acquiredItems as $item)
                @php $learned = in_array($item['key'], $completedLessons ?? [], true); @endphp
                <li class="flex flex-wrap items-center gap-3 p-4">
                    @if ($item['done'])
                        <flux:icon.check-circle variant="solid" class="size-5 shrink-0 text-green-600" />
                        <span class="sr-only">Concluído:</span>
                    @elseif ($item['skipped'])
                        <flux:icon.clock class="size-5 shrink-0 text-neutral-400" />
                        <span class="sr-only">Adiado:</span>
                    @else
                        <span class="size-5 shrink-0 rounded-full border-2 border-[#7A00A3] dark:border-purple-400" aria-hidden="true"></span>
                        <span class="sr-only">Pendente:</span>
                    @endif
                    <div class="min-w-0 flex-1 basis-48">
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $item['title'] }}</h4>
                            @if ($learned)
                                <span class="rounded-full bg-green-100 px-2 py-0.5 text-[11px] font-semibold text-green-700 dark:bg-green-900/40 dark:text-green-300">Aula concluída</span>
                            @else
                                <span class="rounded-full bg-purple-100 px-2 py-0.5 text-[11px] font-semibold text-[#7A00A3] dark:bg-purple-900/40 dark:text-purple-200">Configurar + aprender</span>
                            @endif
                        </div>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $intros[$item['key']] }}</p>
                    </div>
                    <flux:button size="sm" :variant="$item['done'] ? 'outline' : 'primary'" icon-trailing="arrow-right" :href="$this->stepUrl($item['key'])" :aria-label="($item['done'] ? 'Rever ' : 'Abrir ').$item['title']">
                        {{ $item['done'] ? 'Rever' : 'Abrir' }}
                    </flux:button>
                </li>
            @endforeach
        </ul>
    </div>
@endif

@if ($otherOptional->isNotEmpty())
    <div class="space-y-2">
        @if ($acquiredItems->isNotEmpty())
            <h3 class="text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
                Outros ajustes opcionais
            </h3>
        @endif
        <ul class="divide-y divide-neutral-200 rounded-xl border bg-white dark:divide-zinc-700 dark:bg-zinc-800 dark:border-zinc-700">
            @foreach ($otherOptional as $item)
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
    </div>
@endif

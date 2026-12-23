{{-- Bloco de ensino ("Aprenda a usar") embutido no passo atual dos Primeiros Passos. --}}
@if ($lesson)
    @php
        $lessonDone = in_array($step, $completedLessons, true);
        $openByDefault = $moduleStep && ! $lessonDone;
    @endphp
    <details
        wire:key="setup-lesson-{{ $step }}"
        @if ($openByDefault) open @endif
        class="group rounded-xl border border-purple-200 bg-purple-50/50 dark:border-purple-800/60 dark:bg-purple-950/20"
    >
        <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-3 text-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-600">
            <div class="flex min-w-0 items-center gap-2.5">
                <flux:icon.academic-cap class="size-5 shrink-0 text-[#7A00A3] dark:text-purple-300" aria-hidden="true" />
                <div class="min-w-0">
                    <span class="font-semibold text-neutral-900 dark:text-neutral-100">Aprenda a usar: {{ $lesson['title'] }}</span>
                    <span class="ml-1.5 text-xs text-neutral-500 dark:text-neutral-400">· {{ $lesson['duration'] }}</span>
                </div>
            </div>
            <div class="flex items-center gap-2">
                @if ($lessonDone)
                    <span class="inline-flex items-center gap-1 rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-700 dark:bg-green-900/40 dark:text-green-300">
                        <flux:icon.check-circle variant="solid" class="size-3.5" aria-hidden="true" />
                        Aula concluída
                    </span>
                @else
                    <span class="rounded-full bg-purple-100 px-2.5 py-0.5 text-xs font-semibold text-[#7A00A3] dark:bg-purple-900/50 dark:text-purple-200">
                        Guia rápido
                    </span>
                @endif
                <flux:icon.chevron-down class="size-4 text-neutral-500 transition-transform group-open:rotate-180" aria-hidden="true" />
            </div>
        </summary>

        <div class="space-y-4 border-t border-purple-200/70 px-4 py-4 text-sm dark:border-purple-800/50">
            <p class="text-neutral-700 dark:text-neutral-300">{{ $lesson['summary'] }}</p>

            @if ($lessonMedia['video'])
                <div class="overflow-hidden rounded-lg border border-neutral-200 bg-black/5 dark:border-zinc-700">
                    <video
                        controls
                        preload="none"
                        @if ($lessonMedia['image']) poster="{{ $lessonMedia['image'] }}" @endif
                        class="max-h-80 w-full rounded-lg bg-black object-contain"
                    >
                        <source src="{{ $lessonMedia['video'] }}" type="video/mp4">
                    </video>
                </div>
            @elseif ($lessonMedia['image'])
                <div class="overflow-hidden rounded-lg border border-neutral-200 dark:border-zinc-700">
                    <img src="{{ $lessonMedia['image'] }}" alt="{{ $lesson['title'] }}" loading="lazy" class="max-h-72 w-full object-contain bg-white dark:bg-zinc-900" />
                </div>
            @endif

            <div class="space-y-1.5">
                <p class="text-xs font-semibold uppercase tracking-wide text-neutral-600 dark:text-neutral-400">Como usar no dia a dia</p>
                <ol class="list-decimal list-inside space-y-1 text-neutral-700 dark:text-neutral-300">
                    @foreach ($lesson['steps'] as $instruction)
                        <li>{{ $instruction }}</li>
                    @endforeach
                </ol>
            </div>

            @if ($lesson['tip'])
                <p class="rounded-lg bg-white/80 px-3 py-2 text-xs text-neutral-600 border border-purple-100 dark:bg-zinc-800/70 dark:border-zinc-700 dark:text-neutral-300">
                    <strong class="font-semibold text-neutral-800 dark:text-neutral-100">Dica:</strong> {{ $lesson['tip'] }}
                </p>
            @endif

            <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                <a href="{{ route('docs').$lesson['docs_anchor'] }}" target="_blank" rel="noopener noreferrer"
                    class="inline-flex items-center gap-1 text-xs font-semibold text-[#7A00A3] hover:underline dark:text-purple-300">
                    Ver documentação completa
                    <flux:icon.arrow-top-right-on-square class="size-3.5" aria-hidden="true" />
                </a>

                <flux:button
                    size="sm"
                    :variant="$lessonDone ? 'ghost' : 'primary'"
                    :icon="$lessonDone ? 'check-circle' : 'academic-cap'"
                    wire:click="toggleLesson('{{ $step }}')"
                    wire:loading.attr="disabled"
                >
                    {{ $lessonDone ? 'Aula concluída (desmarcar)' : 'Marcar aula como concluída' }}
                </flux:button>
            </div>
        </div>
    </details>
@endif

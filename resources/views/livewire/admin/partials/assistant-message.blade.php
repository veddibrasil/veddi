<article wire:key="ai-message-{{ $message->id }}" class="text-sm leading-relaxed [overflow-wrap:anywhere]">
    @if ($message->role === 'user')
        {{-- Tudo numa linha, sem quebra antes do texto: com pre-line cada quebra viraria linha em branco no balão. --}}
        <div class="ml-auto w-fit max-w-[88%] whitespace-pre-line rounded-2xl rounded-br-sm bg-brand-600 px-4 py-2.5 text-white"><span class="sr-only">Você perguntou: </span>{{ trim($message->content) }}</div>
    @else
        <div class="mb-1.5 flex items-center gap-1.5 text-xs font-bold text-brand-600 dark:text-brand-200">
            <flux:icon.sparkles class="size-4" /> Veddi IA
        </div>
        <div class="space-y-2 rounded-2xl rounded-tl-sm border border-zinc-200 bg-white px-4 py-3 dark:border-zinc-700 dark:bg-zinc-900">
            @if (isset($moduleLinks[$message->tool]) || in_array($message->tool, \App\Services\Ai\ContextualHelp::TOPICS, true))
                @php($path = \Illuminate\Support\Str::before($message->content, "\n"))
                <p class="whitespace-pre-line">{{ trim($message->content) }}</p>
                @if ($message->tool === 'impressao')
                    <a class="inline-flex min-h-11 items-center gap-2 font-semibold text-brand-600 hover:underline dark:text-brand-200" href="{{ route('admin.branches.printer', $branch) }}">
                        Abrir impressoras da filial <flux:icon.arrow-up-right class="size-4 shrink-0" />
                    </a>
                @elseif (isset($moduleLinks[$message->tool]))
                    <a class="inline-flex min-h-11 items-center gap-2 font-semibold text-brand-600 hover:underline dark:text-brand-200" href="{{ $moduleLinks[$message->tool] }}">
                        Abrir {{ $path }} <flux:icon.arrow-up-right class="size-4 shrink-0" />
                    </a>
                @elseif (isset($guideLinks[$path]))
                    <a class="inline-flex min-h-11 items-center gap-2 font-semibold text-brand-600 hover:underline dark:text-brand-200" href="{{ route($guideLinks[$path]) }}">
                        Abrir {{ $path }} <flux:icon.arrow-up-right class="size-4 shrink-0" />
                    </a>
                @endif
            @else
                @php([$body, $source] = array_pad(explode("\n\nFonte dos dados\n", trim($message->content), 2), 2, null))
                @foreach (explode("\n", $body) as $line)
                    @if (str_contains($line, ' · '))
                        @php([$label, $value] = explode(' · ', $line, 2))
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3 border-b border-zinc-100 pb-2 dark:border-zinc-800">
                            <span class="text-zinc-600 dark:text-zinc-300">{{ $label }}</span>
                            <strong class="tabular-nums">{{ $value }}</strong>
                        </div>
                    @elseif (trim($line) !== '')
                        <p>{{ $line }}</p>
                    @endif
                @endforeach
                @if ($source)
                    <p class="text-xs leading-relaxed text-zinc-600 dark:text-zinc-400"><span class="block font-semibold">Fonte dos dados</span>{{ $source }}</p>
                @endif
            @endif
        </div>
    @endif
</article>

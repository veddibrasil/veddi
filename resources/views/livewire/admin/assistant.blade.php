<div
    class="print:hidden"
    x-on:open-veddi-assistant.window="$wire.set('open', true)"
>
    <button
        type="button"
        class="fixed right-4 bottom-[calc(1rem+env(safe-area-inset-bottom))] z-20 flex h-12 min-w-12 md:hidden items-center justify-center gap-2 rounded-full bg-brand-600 text-sm font-semibold text-white shadow-lg hover:bg-brand-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 sm:px-4"
        aria-haspopup="dialog"
        wire:click="$set('open', true)"
        wire:loading.attr="disabled"
    >
        <flux:icon.sparkles class="size-5" />
        <span class="max-sm:sr-only">Veddi IA</span>
    </button>

    <flux:modal variant="flyout" wire:model.self.live="open" aria-labelledby="veddi-ia-title" class="w-screen max-w-full !overflow-hidden !p-0 md:w-[34rem]">
        @if ($open)
            <div class="flex h-dvh flex-col bg-white text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100"
                x-data="{
                    suggestions: false,
                    guideSearch: '',
                    guides: @js($guides),
                    terms: @js(\App\Services\Ai\SystemGuide::SEARCH_TERMS),
                    get results() {
                        return Object.entries(this.guides).filter(([key, title]) => this.normalize(title + ' ' + (this.terms[key] || '')).includes(this.normalize(this.guideSearch)));
                    },
                    normalize(value) {
                        return value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
                    },
                    showLatest(log) {
                        const last = log?.querySelector('article:last-of-type');
                        if (!last) return;
                        log.scrollTop += last.getBoundingClientRect().top - log.getBoundingClientRect().top - 16;
                    },
                    toggleSuggestions() {
                        this.guideSearch = '';
                        this.suggestions = !this.suggestions;
                        if (this.suggestions) this.$nextTick(() => this.$refs.prompts.querySelector('button:enabled')?.focus());
                    }
                }"
                x-on:ai-message-added.window="suggestions = false; $nextTick(() => showLatest($refs.chatLog))">
                <header class="flex shrink-0 items-center gap-3 border-b border-zinc-200 px-4 py-3 pr-14 sm:pl-6 dark:border-zinc-700">
                    <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-gradient-to-br from-brand-400 to-brand-700 text-white">
                        <flux:icon.sparkles class="size-6" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <h2 id="veddi-ia-title" class="text-lg font-bold tracking-tight">Veddi IA</h2>
                        @if ($branches->count() > 1)
                            <select wire:model.live="branch" aria-label="Filial" class="block w-full truncate rounded bg-transparent text-sm text-zinc-600 focus-visible:outline-brand-500 dark:bg-zinc-900 dark:text-zinc-300">
                                @foreach ($branches as $b)
                                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                                @endforeach
                            </select>
                        @elseif ($branches->isNotEmpty())
                            <p class="truncate text-sm text-zinc-600 dark:text-zinc-300">{{ $branches->first()->name }}</p>
                        @endif
                    </div>
                </header>

                @if ($branches->isEmpty())
                    <x-admin.empty-state title="Nenhuma filial ativa" icon="building-storefront">
                        Ative uma filial para conversar com a Veddi IA.
                    </x-admin.empty-state>
                @else
                    @if ($briefing)
                        @include('livewire.admin.partials.assistant-briefing')
                    @endif

                    <div class="relative min-h-0 flex-1 bg-zinc-50 dark:bg-zinc-950">
                        <div wire:key="ai-log-{{ $branch }}" x-ref="chatLog"
                            x-init="$nextTick(() => showLatest($el))" x-bind:inert="suggestions"
                            role="log" aria-label="Conversa" aria-live="polite" aria-relevant="additions" tabindex="0"
                            class="h-full space-y-4 overflow-y-auto overscroll-contain p-4 focus-visible:outline-offset-[-2px] sm:p-6">
                            @forelse ($messages as $message)
                                @include('livewire.admin.partials.assistant-message')
                            @empty
                                <div class="space-y-2">
                                    <h3 class="text-base font-semibold">Como posso ajudar?</h3>
                                    <p class="text-sm leading-relaxed text-zinc-600 dark:text-zinc-300">A ajuda sobre o sistema é gratuita. Experimente “Como cadastrar um produto?”</p>
                                    @foreach (['vendas', 'prioridades', 'ajuda'] as $topic)
                                        @if ($usage < $quota || $topic === 'ajuda')
                                            <button type="button" wire:click="usePrompt('{{ $topic }}')" wire:loading.attr="disabled"
                                                class="flex min-h-11 w-full items-center justify-between gap-2 rounded-xl border border-zinc-200 bg-white px-3 py-2 text-left text-sm font-medium hover:border-brand-300 dark:border-zinc-700 dark:bg-zinc-900">
                                                {{ \App\Livewire\Admin\Assistant::PROMPTS[$topic] }}
                                                <flux:icon.arrow-up-right class="size-4 shrink-0 text-brand-500 dark:text-brand-200" />
                                            </button>
                                        @endif
                                    @endforeach
                                </div>
                            @endforelse
                        </div>
                        <div x-cloak x-show="suggestions" x-ref="prompts" id="ai-suggestions" x-on:keydown.escape.stop.prevent="suggestions = false; $refs.toggle.focus()"
                            class="absolute inset-0 overflow-y-auto overscroll-contain bg-white px-4 py-2 sm:px-6 dark:bg-zinc-900">
                            <div class="sticky top-0 z-10 bg-white py-2 dark:bg-zinc-900">
                                <input type="search" x-model="guideSearch" aria-label="Buscar nos guias do sistema" placeholder="Buscar entre {{ count($guides) }} guias do sistema"
                                    class="min-h-11 w-full rounded-xl border-zinc-300 bg-transparent text-sm dark:border-zinc-700">
                            </div>
                            <div x-show="!guideSearch">
                                @foreach (\App\Livewire\Admin\Assistant::PROMPTS as $topic => $prompt)
                                    @if (in_array($topic, $allowed, true) && ($topic !== 'rede' || $canCompare))
                                        <button type="button" wire:key="ai-prompt-{{ $topic }}" wire:click="usePrompt('{{ $topic }}')"
                                            x-on:click="suggestions = false; $refs.toggle.focus()" wire:loading.attr="disabled" wire:target="ask, usePrompt"
                                            @disabled($usage >= $quota && !in_array($topic, \App\Services\Ai\ContextualHelp::TOPICS, true))
                                            class="flex min-h-11 w-full items-center justify-between gap-3 border-b border-zinc-100 py-3 text-left text-sm hover:text-brand-500 disabled:opacity-50 dark:border-zinc-800 dark:hover:text-brand-200">
                                            {{ $prompt }}
                                            <flux:icon.arrow-up-right class="size-4 shrink-0 text-brand-500 dark:text-brand-200" />
                                        </button>
                                    @endif
                                @endforeach
                            </div>
                            <h3 class="mt-4 text-xs font-semibold text-zinc-600 dark:text-zinc-300">Guias do sistema · sem consumo de consultas</h3>
                            <template x-for="[screen, title] in results" :key="screen">
                                <button type="button" x-text="title"
                                    x-on:click="suggestions = false; $refs.toggle.focus(); $wire.useGuide(screen)"
                                    class="flex min-h-11 w-full items-center border-b border-zinc-100 py-2 text-left text-sm hover:text-brand-500 dark:border-zinc-800">
                                </button>
                            </template>
                            <p x-show="results.length === 0" role="status" class="py-4 text-sm">Nenhum título encontrado. Volte à conversa e descreva o que aconteceu.</p>
                        </div>
                    </div>

                    <form wire:submit="ask" class="shrink-0 border-t border-zinc-200 px-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:px-6 dark:border-zinc-700">
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <button type="button" x-ref="toggle" x-on:click="toggleSuggestions()" aria-controls="ai-suggestions" x-bind:aria-expanded="suggestions"
                                class="flex min-h-11 items-center gap-1.5 font-semibold text-brand-600 dark:text-brand-200">
                                <flux:icon.sparkles class="size-4" />
                                <span x-text="suggestions ? 'Voltar à conversa' : 'Sugestões'">Sugestões</span>
                            </button>
                            <span class="text-right text-zinc-600 dark:text-zinc-300">{{ $usage }}/{{ $quota }} consultas no mês</span>
                        </div>
                        @if ($usage >= $quota)
                            <p role="status" class="mb-2 text-xs text-amber-800 dark:text-amber-300">Cota esgotada até o dia 1º. A ajuda continua gratuita.</p>
                        @endif
                        <div class="flex items-end gap-2 rounded-2xl border border-zinc-300 p-1.5 shadow-sm focus-within:border-brand-500 focus-within:ring-2 focus-within:ring-brand-200 dark:border-zinc-600 dark:focus-within:ring-brand-500">
                            <textarea wire:model="question" aria-label="Pergunta" placeholder="Pergunte à Veddi IA…" rows="1" maxlength="500"
                                class="max-h-32 min-h-11 min-w-0 flex-1 resize-none bg-transparent px-2 py-2.5 text-base leading-6 outline-none [field-sizing:content] placeholder:text-zinc-500 dark:placeholder:text-zinc-400"
                                wire:loading.attr="readonly" wire:target="ask, usePrompt" x-on:focus="suggestions = false"
                                x-on:keydown.enter="if (!$event.target.readOnly && !$event.shiftKey && !$event.isComposing && !$event.repeat) { $event.preventDefault(); $wire.ask(); }"></textarea>
                            <button type="submit" aria-label="Enviar pergunta" wire:loading.attr="disabled" wire:target="ask, usePrompt"
                                class="grid size-11 shrink-0 place-items-center rounded-xl bg-brand-500 text-white hover:bg-brand-600 disabled:opacity-60">
                                <span wire:loading.remove wire:target="ask, usePrompt"><flux:icon.arrow-up class="size-5" /></span>
                                <span wire:loading wire:target="ask, usePrompt"><flux:icon.arrow-path class="size-5 motion-safe:animate-spin" /></span>
                            </button>
                        </div>
                        @error('question') <p role="alert" class="mt-2 text-sm text-red-700 dark:text-red-300">{{ $message }}</p> @enderror
                        <span wire:loading wire:target="ask, usePrompt" role="status" class="sr-only">Preparando resposta…</span>
                    </form>
                @endif
            </div>
        @endif
    </flux:modal>
</div>

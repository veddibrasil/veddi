@props(['tabs', 'current', 'label' => 'Seções', 'currentMark' => 'page'])

{{--
    Abas de navegação entre telas de um módulo (Estoque, Financeiro), com indicadores de rolagem horizontal.
    $tabs: ['chave' => ['label' => ..., 'route' => nome da rota, 'icon' => heroicon]].
--}}
@if (count($tabs) > 1)
    {{-- Navegação por abas do Estoque com indicadores visuais de rolagem horizontal (desktop e mobile). --}}
    <div
        x-data="{
            canLeft: false,
            canRight: false,
            update() {
                const el = this.$refs.scroller;
                if (! el) return;
                this.canLeft = el.scrollLeft > 4;
                this.canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
            },
            centerActive() {
                const el = this.$refs.scroller;
                if (! el) return;
                const active = el.querySelector('[aria-current=page], [aria-current=true]');
                if (active) {
                    el.scrollLeft += active.getBoundingClientRect().left - el.getBoundingClientRect().left - (el.clientWidth - active.clientWidth) / 2;
                }
                this.update();
            },
            scrollBy(delta) {
                const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
                this.$refs.scroller?.scrollBy({ left: delta, behavior: reduced ? 'auto' : 'smooth' });
            }
        }"
        x-init="$nextTick(() => centerActive())"
        x-on:resize.window.debounce.150ms="update()"
        class="relative no-print"
    >
        <button
            type="button"
            x-show="canLeft"
            x-cloak
            x-on:click="scrollBy(-220)"
            aria-label="Rolar abas para a esquerda"
            class="absolute left-0 top-0 bottom-0 z-10 flex items-center bg-gradient-to-r from-[#f8f8fb] via-[#f8f8fb]/90 to-transparent pl-0.5 pr-4 text-neutral-600 hover:text-neutral-900 dark:from-[#0d1825] dark:via-[#0d1825]/90 dark:text-neutral-300"
        >
            <flux:icon name="chevron-left" class="size-4" aria-hidden="true" />
        </button>

        <nav
            x-ref="scroller"
            x-on:scroll.passive="update()"
            aria-label="{{ $label }}"
            class="-mx-1 overflow-x-auto overflow-y-hidden border-b border-neutral-200 px-1 dark:border-zinc-700"
        >
            <ul class="flex min-w-max gap-0.5">
                @foreach ($tabs as $key => $tab)
                    @php $isCurrent = $key === $current; @endphp
                    <li>
                        <a
                            href="{{ route($tab['route'], $tab['params'] ?? []) }}"
                            wire:navigate
                            @if ($isCurrent) aria-current="{{ $currentMark }}" @endif
                            class="-mb-px inline-flex items-center gap-1.5 whitespace-nowrap border-b-2 px-2.5 py-2.5 text-[13px] font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $isCurrent
                                ? 'border-brand-500 text-brand-700 dark:border-brand-400 dark:text-brand-300'
                                : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900 dark:text-neutral-300 dark:hover:border-zinc-500 dark:hover:text-neutral-100' }}"
                        >
                            <flux:icon :name="$tab['icon']" class="size-4 shrink-0" aria-hidden="true" />
                            {{ $tab['label'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>

        <button
            type="button"
            x-show="canRight"
            x-cloak
            x-on:click="scrollBy(220)"
            aria-label="Rolar abas para a direita"
            class="absolute right-0 top-0 bottom-0 z-10 flex items-center bg-gradient-to-l from-[#f8f8fb] via-[#f8f8fb]/90 to-transparent pr-0.5 pl-4 text-neutral-600 hover:text-neutral-900 dark:from-[#0d1825] dark:via-[#0d1825]/90 dark:text-neutral-300"
        >
            <flux:icon name="chevron-right" class="size-4" aria-hidden="true" />
        </button>
    </div>
@endif

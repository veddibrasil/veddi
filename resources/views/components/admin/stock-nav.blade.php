@props(['current'])

@php
    $company = app()->bound('current.company') ? app('current.company') : null;
    $user = auth()->user();
    $tabs = \App\Support\Stock\StockNavigation::tabs($user, $company);
@endphp

@if (count($tabs) > 1)
    {{-- Mesmo padrão visual do x-admin.branch-nav: rola e centraliza a aba ativa no celular. --}}
    <nav
        aria-label="Seções do estoque"
        x-data="{
            centerActive() {
                const active = this.$el.querySelector('[aria-current=page]');
                if (! active) return;
                this.$el.scrollLeft += active.getBoundingClientRect().left - this.$el.getBoundingClientRect().left - (this.$el.clientWidth - active.clientWidth) / 2;
            }
        }"
        x-init="$nextTick(() => centerActive())"
        x-on:resize.window.debounce.150ms="centerActive()"
        class="-mx-1 overflow-x-auto overflow-y-hidden border-b border-neutral-200 px-1 dark:border-zinc-700"
    >
        <ul class="flex min-w-max gap-1">
            @foreach ($tabs as $key => $tab)
                @php $isCurrent = $key === $current; @endphp
                <li>
                    <a
                        href="{{ route($tab['route']) }}"
                        wire:navigate
                        @if ($isCurrent) aria-current="page" @endif
                        class="-mb-px inline-flex items-center gap-2 whitespace-nowrap border-b-2 px-3 py-2.5 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-500 {{ $isCurrent
                            ? 'border-amber-500 text-amber-700 dark:border-amber-400 dark:text-amber-300'
                            : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900 dark:text-neutral-400 dark:hover:border-zinc-500 dark:hover:text-neutral-100' }}"
                    >
                        <flux:icon :name="$tab['icon']" class="size-4" />
                        {{ $tab['label'] }}
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
@endif

@props(['current', 'reportParams' => []])

@php
    $company = app()->bound('current.company') ? app('current.company') : null;
    $groups = \App\Support\Finance\FinanceNavigation::groups(auth()->user(), $company);
    foreach ($reportParams as $key => $params) {
        if (isset($groups['reports']['tabs'][$key])) {
            $groups['reports']['tabs'][$key]['params'] = $params;
        }
    }
    $active = collect($groups)->flatMap(fn ($group) => $group['tabs'])->get($current);
@endphp

<div data-setup-hide class="hidden sm:block">
    <x-admin.tab-nav-grouped :groups="$groups" :current="$current" label="Seções do financeiro" />
</div>

@if ($active)
    <nav data-setup-hide aria-label="Navegação do financeiro" class="sm:hidden no-print">
        <details wire:key="finance-menu-{{ $current }}" class="group rounded-xl border border-neutral-200 bg-white dark:border-zinc-700 dark:bg-zinc-800">
            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 rounded-xl px-3 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-brand-500">
                <flux:icon :name="$active['icon']" class="size-4 shrink-0" aria-hidden="true" />
                <span class="sr-only">Seções do financeiro. Atual</span>
                {{ $active['label'] }}
                <flux:icon name="chevron-down" class="ml-auto size-4 group-open:rotate-180" aria-hidden="true" />
            </summary>
            <div class="border-t border-neutral-200 p-2 dark:border-zinc-700">
                @foreach ($groups as $group)
                    @if (count($group['tabs']) > 1)
                        <h2 class="px-2 pt-3 text-xs font-semibold uppercase tracking-wide text-neutral-600 dark:text-neutral-300">{{ $group['label'] }}</h2>
                    @endif
                    @foreach ($group['tabs'] as $key => $tab)
                        <a href="{{ route($tab['route'], $tab['params'] ?? []) }}" wire:navigate
                           @if ($key === $current) aria-current="page" @endif
                           class="flex min-h-11 items-center gap-2 rounded-lg px-2 text-sm focus-visible:outline-2 focus-visible:outline-brand-500 {{ $key === $current ? 'bg-brand-50 font-semibold text-brand-700 dark:bg-brand-400/10 dark:text-brand-300' : 'hover:bg-neutral-100 dark:hover:bg-zinc-700' }}">
                            <flux:icon :name="$tab['icon']" class="size-4 shrink-0" aria-hidden="true" />
                            {{ $tab['label'] }}
                            @if ($key === $current)
                                <flux:icon name="check" class="ml-auto size-4" aria-hidden="true" />
                            @endif
                        </a>
                    @endforeach
                @endforeach
            </div>
        </details>
    </nav>
@endif

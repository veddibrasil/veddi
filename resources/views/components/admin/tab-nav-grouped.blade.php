@props(['groups', 'current', 'label' => 'Seções'])

{{--
    Navegação de módulo em dois níveis: grupos (linha de cima) e as abas do grupo ativo (linha de baixo).
    $groups: ['chave' => ['label' => ..., 'icon' => heroicon, 'tabs' => ['aba' => ['label', 'route', 'icon']]]].
    $current: chave da aba atual. Poucas abas no total (<= 5) ou um grupo só: cai na lista plana de <x-admin.tab-nav>.
--}}
@php
    $allTabs = collect($groups)->flatMap(fn ($group) => $group['tabs'])->all();
    $activeKey = collect($groups)->search(fn ($group) => array_key_exists($current, $group['tabs']));
    $activeGroup = $activeKey === false ? null : $groups[$activeKey];

    // Nível de cima: cada grupo abre a primeira aba dele.
    $primary = collect($groups)->map(fn ($group) => [
        'label' => $group['label'],
        'icon' => $group['icon'],
        'route' => reset($group['tabs'])['route'],
        'params' => reset($group['tabs'])['params'] ?? [],
    ])->all();
@endphp

@if (count($allTabs) <= 5 || count($groups) < 2)
    <x-admin.tab-nav :tabs="$allTabs" :current="$current" :label="$label" />
@else
    <div class="space-y-2 no-print">
        {{-- Com sub-abas, a página atual é a sub-aba (aria-current="page"); o grupo só marca "contém a página atual". --}}
        <x-admin.tab-nav :tabs="$primary" :current="$activeKey === false ? '' : $activeKey" :label="$label" :current-mark="$activeGroup && count($activeGroup['tabs']) > 1 ? 'true' : 'page'" />

        @if ($activeGroup && count($activeGroup['tabs']) > 1)
            <nav aria-label="{{ $label }}: {{ $activeGroup['label'] }}">
                <ul class="flex flex-wrap gap-1.5">
                    @foreach ($activeGroup['tabs'] as $key => $tab)
                        @php $isCurrent = $key === $current; @endphp
                        <li>
                            <a
                                href="{{ route($tab['route'], $tab['params'] ?? []) }}"
                                wire:navigate
                                @if ($isCurrent) aria-current="page" @endif
                                class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border px-3 py-1.5 max-sm:min-h-11 text-[13px] font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $isCurrent
                                    ? 'border-brand-200 bg-brand-50 text-brand-700 dark:border-brand-400/40 dark:bg-brand-400/10 dark:text-brand-300'
                                    : 'border-neutral-200 bg-white text-neutral-600 hover:border-neutral-300 hover:text-neutral-900 dark:border-zinc-700 dark:bg-transparent dark:text-neutral-300 dark:hover:border-zinc-500 dark:hover:text-neutral-100' }}"
                            >
                                <flux:icon :name="$tab['icon']" class="size-3.5 shrink-0" aria-hidden="true" />
                                {{ $tab['label'] }}
                            </a>
                        </li>
                    @endforeach
                </ul>
            </nav>
        @endif
    </div>
@endif

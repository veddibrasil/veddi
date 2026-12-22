@props(['groups'])

{{--
    Itens da sidebar de um módulo (Estoque, Financeiro) agrupados como nas abas das telas (<x-admin.tab-nav-grouped>):
    grupo com 2+ abas vira submenu (abre sozinho o da tela atual); grupo de uma aba só vira item direto.
    Poucas abas no total (<= 5) ou um grupo só: itens planos, sem submenu.
    $groups: saída de FinanceNavigation::groups() / StockNavigation::groups().
--}}
@php
    $allTabs = collect($groups)->flatMap(fn ($group) => $group['tabs']);
    $flat = $allTabs->count() <= 5 || count($groups) < 2;

    // Aba atual pela rota (inclui telas de detalhe: rota da aba, filhas e as listadas em 'also').
    $isCurrent = fn (array $tab): bool => request()->routeIs($tab['route'], $tab['route'].'.*', ...($tab['also'] ?? []));
@endphp

@foreach ($groups as $group)
    @if ($flat)
        @foreach ($group['tabs'] as $tab)
            <flux:sidebar.item :icon="$tab['icon']" :href="route($tab['route'])" :current="$isCurrent($tab)" wire:navigate>
                {{ $tab['label'] }}
            </flux:sidebar.item>
        @endforeach
    @elseif (count($group['tabs']) === 1)
        @php $tab = reset($group['tabs']); @endphp
        <flux:sidebar.item :icon="$group['icon']" :href="route($tab['route'])" :current="$isCurrent($tab)" wire:navigate>
            {{ $group['label'] }}
        </flux:sidebar.item>
    @else
        <flux:sidebar.group :heading="$group['label']" expandable :expanded="collect($group['tabs'])->contains(fn ($tab) => $isCurrent($tab))">
            @foreach ($group['tabs'] as $tab)
                <flux:sidebar.item :icon="$tab['icon']" :href="route($tab['route'])" :current="$isCurrent($tab)" wire:navigate>
                    {{ $tab['label'] }}
                </flux:sidebar.item>
            @endforeach
        </flux:sidebar.group>
    @endif
@endforeach

@props(['module', 'tabs'])

@php
    $groups = match ($module) {
        'finance' => [
            'movements' => ['Movimentações', 'arrows-right-left', ['payables', 'receivables', 'sales-receivables']],
            'reconciliation' => ['Conciliação', 'scale', ['reconciliation', 'marketplace-settlements', 'card-reconcile']],
            'reports' => ['Relatórios', 'chart-bar', ['dre', 'cash-flow']],
            'accounting' => ['Impostos e contador', 'briefcase', ['taxes', 'accountant']],
            'settings' => ['Configurações financeiras', 'adjustments-horizontal', ['accounts', 'settings']],
            'subscription' => ['Assinatura e carteira', 'credit-card', ['billing', 'wallet']],
        ],
        'stock' => [
            'catalog' => ['Cadastros', 'archive-box', ['items', 'products', 'suppliers']],
            'purchases' => ['Compras', 'shopping-cart', ['entries', 'shopping']],
            'control' => ['Controle do estoque', 'clipboard-document-check', ['counts', 'losses', 'movements']],
            'reports' => ['Relatórios', 'chart-bar', ['coverage', 'cost-reports']],
        ],
    };
    $groupedKeys = array_merge(...array_column($groups, 2));
    $directTabs = array_diff_key($tabs, array_flip($groupedKeys));
@endphp

@foreach($directTabs as $tab)
    <flux:sidebar.item :icon="$tab['icon']" :href="route($tab['route'])" :current="request()->routeIs($tab['route'])" wire:navigate>
        {{ $tab['label'] }}
    </flux:sidebar.item>
@endforeach

@foreach($groups as $key => [$label, $icon, $keys])
    @php $items = array_intersect_key($tabs, array_flip($keys)); @endphp
    @if($items !== [])
        <flux:sidebar.group :heading="$label" :icon="$icon" expandable :expanded="false" data-sidebar-submenu="{{ $module }}-{{ $key }}">
            @foreach($items as $tab)
                <flux:sidebar.item :icon="$tab['icon']" :href="route($tab['route'])" :current="request()->routeIs($tab['route'])" :badge="$tab['badge'] ?? null" badge:color="amber" wire:navigate>
                    {{ $tab['label'] }}
                </flux:sidebar.item>
            @endforeach
        </flux:sidebar.group>
    @endif
@endforeach

@props(['current'])

@php
    $company = app()->bound('current.company') ? app('current.company') : null;
    $groups = \App\Support\Stock\StockNavigation::groups(auth()->user(), $company);
@endphp

<div data-setup-hide>
    <x-admin.tab-nav-grouped :groups="$groups" :current="$current" label="Seções do estoque" />
</div>

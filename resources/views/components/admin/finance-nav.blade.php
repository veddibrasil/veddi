@props(['current'])

@php
    $company = app()->bound('current.company') ? app('current.company') : null;
    $groups = \App\Support\Finance\FinanceNavigation::groups(auth()->user(), $company);
@endphp

<x-admin.tab-nav-grouped :groups="$groups" :current="$current" label="Seções do financeiro" />

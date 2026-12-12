@props(['current'])

@php
    $company = app()->bound('current.company') ? app('current.company') : null;
    $tabs = \App\Support\Finance\FinanceNavigation::tabs(auth()->user(), $company);
@endphp

<x-admin.tab-nav :tabs="$tabs" :current="$current" label="Seções do financeiro" />

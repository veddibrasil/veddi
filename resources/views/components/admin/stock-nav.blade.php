@props(['current'])

@php
    $company = app()->bound('current.company') ? app('current.company') : null;
    $tabs = \App\Support\Stock\StockNavigation::tabs(auth()->user(), $company);
@endphp

<x-admin.tab-nav :tabs="$tabs" :current="$current" label="Seções do estoque" />

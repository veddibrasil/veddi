@props(['label', 'value' => null, 'hint' => null, 'valueClass' => 'text-neutral-800 dark:text-neutral-100', 'href' => null])

{{--
    Indicador do painel: rótulo em caixa alta, valor grande e uma linha de apoio.
    Mesmo visual dos cartões do Dashboard. Com `href`, o cartão inteiro leva à tela do assunto.
    Sem `value`, o slot traz o conteúdo (várias linhas).
--}}
@php
    $classes = 'block bg-white border rounded-xl p-4 shadow-sm dark:bg-zinc-800 dark:border-zinc-700';
@endphp

@if ($href)
    <a href="{{ $href }}" wire:navigate {{ $attributes->class([$classes, 'transition-colors hover:border-brand-300 dark:hover:border-brand-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-500']) }}>
@else
    <div {{ $attributes->class($classes) }}>
@endif
    <p class="text-xs text-neutral-500 uppercase tracking-wide dark:text-neutral-400">{{ $label }}</p>
    @if ($value !== null)
        <p class="mt-1 text-2xl font-bold num {{ $valueClass }}">{{ $value }}</p>
    @endif
    @if (filled($hint))
        <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">{{ $hint }}</p>
    @endif
    {{ $slot }}
@if ($href)
    </a>
@else
    </div>
@endif

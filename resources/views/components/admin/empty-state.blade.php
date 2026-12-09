{{--
    Lista vazia: diz o que falta e o próximo passo. O botão vai no slot `action`,
    só para quem tem permissão de executá-lo.
--}}
@props(['title', 'icon' => 'inbox'])

<div data-empty-state {{ $attributes->class('flex flex-col items-center gap-2 px-4 py-10 text-center') }}>
    <flux:icon :name="$icon" class="size-8 text-neutral-500 dark:text-neutral-400" aria-hidden="true" />
    <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $title }}</p>
    @if (trim($slot) !== '')
        <p class="max-w-md text-sm text-neutral-600 dark:text-neutral-400">{{ $slot }}</p>
    @endif
    @isset($action)
        <div class="mt-2">{{ $action }}</div>
    @endisset
</div>

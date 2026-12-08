{{-- Menu "⋯" da linha: o que passa de duas ações. Itens são flux:menu.item. --}}
@props(['label' => 'Mais ações'])

<flux:dropdown position="bottom" align="end">
    <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="{{ $label }}" title="Mais ações" class="max-sm:!size-11" />
    <flux:menu>
        {{ $slot }}
    </flux:menu>
</flux:dropdown>

{{--
    Filtros de uma listagem: um cartão acima da lista, campos com rótulo visível e contagem
    de resultados. Os valores ficam na URL pelo #[Url] do componente.
--}}
@props(['clearable' => false, 'count' => null, 'cols' => 'sm:grid-cols-2 lg:grid-cols-3'])

<div data-filter-card {{ $attributes->class('rounded-xl border bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-800') }}>
    <div class="grid grid-cols-1 items-end gap-3 {{ $cols }}">
        {{ $slot }}
    </div>
    @if ($clearable)
        <flux:button wire:click="clearFilters" variant="ghost" icon="x-mark" class="mt-2">Limpar filtros</flux:button>
    @endif
    @if ($count !== null)
        <p role="status" class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">
            {{ number_format($count, 0, ',', '.') }} {{ $count === 1 ? 'resultado' : 'resultados' }}
        </p>
    @endif
</div>

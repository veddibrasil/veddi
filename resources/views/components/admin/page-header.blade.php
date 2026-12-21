@props(['backRoute' => null, 'title', 'titleClass' => '', 'backLabel' => 'Voltar', 'description' => null])

{{--
    Cabeçalho padrão do painel: título igual ao nome no menu, uma linha dizendo para que serve a tela
    e ações à direita. Slots: actions, badge (ao lado do título) e description (quando tem HTML).
--}}
<div data-setup-hide {{ $attributes->class('flex flex-wrap items-center justify-between gap-3') }}>
    <div class="flex min-w-0 items-center gap-2">
        @if ($backRoute)
            <a
                href="{{ $backRoute }}"
                wire:navigate
                aria-label="{{ $backLabel }}"
                title="{{ $backLabel }}"
                class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg text-neutral-500 hover:bg-neutral-100 hover:text-neutral-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-neutral-400 dark:hover:bg-zinc-700 dark:hover:text-neutral-200"
            >
                <span aria-hidden="true">←</span>
            </a>
        @endif
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="min-w-0 break-words text-2xl font-bold text-neutral-800 dark:text-neutral-100 {{ $titleClass }}">{{ $title }}</h1>
                {{ $badge ?? '' }}
            </div>
            @if (filled($description))
                <p data-page-description class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ $description }}</p>
            @endif
        </div>
    </div>
    @isset($actions)
        <div class="flex flex-wrap items-center gap-2">
            {{ $actions }}
        </div>
    @endisset
</div>

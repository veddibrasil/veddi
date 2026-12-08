@props(['branch', 'current'])

@php
    // Maquininha, taxa de serviço e mesas só têm efeito no PDV; a impressora também imprime o pedido aceito.
    $showPdv = (bool) $branch->company?->pdv_module_enabled;

    $items = [
        'edit' => ['Dados e horários', route('admin.branches.edit', $branch), 'pencil-square'],
        'delivery' => ['Entrega', route('admin.branches.delivery', $branch), 'truck'],
        'payments' => ['Pagamentos', route('admin.branches.payments', $branch), 'credit-card'],
        'pauses' => ['Pausas e feriados', route('admin.branches.pauses', $branch), 'calendar-days'],
        'printer' => ['Impressoras', route('admin.branches.printer', $branch), 'printer'],
    ];

    // Mesmo rótulo da sidebar: quem só enxerga a própria filial (gerente) não tem uma "lista de filiais".
    $listLabel = $branch->company && auth()->user()?->isBranchScoped($branch->company) ? 'Minha filial' : 'Filiais';

    if ($showPdv) {
        if (auth()->user()?->isCompanyAdmin($branch->company)) {
            $items['card-terminals'] = ['Maquininhas', route('admin.branches.card-terminals', $branch), 'credit-card'];
        }
        $items['service-charges'] = ['Taxa de serviço e couvert', route('admin.branches.service-charges', $branch), 'currency-dollar'];
        $items['tables'] = ['Mesas e comandas', route('admin.branches.tables', $branch), 'table-cells'];
    }
@endphp

<div data-setup-hide class="space-y-2">
    <nav aria-label="Localização">
        <ol class="flex items-center gap-1.5 text-sm text-neutral-500 dark:text-neutral-400">
            <li>
                <a href="{{ route('admin.branches.index') }}" class="inline-flex min-h-8 items-center rounded underline-offset-2 hover:text-neutral-800 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-500 dark:hover:text-neutral-200">{{ $listLabel }}</a>
            </li>
            <li aria-hidden="true">›</li>
            <li aria-current="page" class="truncate font-medium text-neutral-700 dark:text-neutral-200">{{ $branch->name }}</li>
        </ol>
    </nav>

    {{-- No celular a barra rola e centraliza a aba atual; de sm para cima as abas quebram linha, sem cortar nenhuma. --}}
    <nav
        aria-label="Configurações da filial"
        x-data="{
            centerActive() {
                const active = this.$el.querySelector('[aria-current=page]');
                if (! active) return;
                this.$el.scrollLeft += active.getBoundingClientRect().left - this.$el.getBoundingClientRect().left - (this.$el.clientWidth - active.clientWidth) / 2;
            }
        }"
        x-init="$nextTick(() => centerActive())"
        x-on:resize.window.debounce.150ms="centerActive()"
        class="-mx-1 overflow-x-auto border-b border-neutral-200 px-1 dark:border-zinc-700"
    >
        <ul class="flex min-w-max gap-1 sm:min-w-0 sm:flex-wrap">
            @foreach ($items as $key => [$label, $href, $icon])
                @php $isCurrent = $key === $current; @endphp
                <li>
                    <a
                        href="{{ $href }}"
                        @if ($isCurrent) aria-current="page" @endif
                        class="-mb-px inline-flex items-center gap-2 whitespace-nowrap border-b-2 px-3 py-2.5 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-500 {{ $isCurrent
                            ? 'border-amber-500 text-amber-700 dark:border-amber-200 dark:text-amber-200'
                            : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900 dark:text-neutral-400 dark:hover:border-zinc-500 dark:hover:text-neutral-100' }}"
                    >
                        <flux:icon :name="$icon" class="size-4 sm:hidden 2xl:block" />
                        {{ $label }}
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
</div>

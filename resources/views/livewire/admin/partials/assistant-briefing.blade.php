@php
    $revenue = $briefing['Faturamento hoje (centavos)'];
    $previous = $briefing['Ontem até este horário (centavos)'];
    $status = match (true) {
        $briefing['Aguardando aceite'] > 0 => 'awaiting_acceptance',
        $briefing['Preparo atrasado'] > 0 => 'preparing',
        $briefing['Entrega atrasada'] > 0 => 'out_for_delivery',
        $briefing['Cancelados hoje'] > 0 => 'cancelled',
        default => '',
    };
@endphp
<section aria-label="Resumo de hoje" wire:key="briefing-{{ $branch }}" x-data="{ expanded: @js($messages->isEmpty()) && window.innerHeight >= 680 }"
    x-on:ai-message-added.window="expanded = false"
    class="shrink-0 border-b border-brand-100 bg-gradient-to-r from-brand-50 to-white px-4 sm:px-6 dark:border-brand-800 dark:from-brand-900 dark:to-zinc-900">
    <div class="flex items-center gap-1">
        <button type="button" class="flex min-h-14 min-w-0 flex-1 flex-wrap items-center gap-x-3 py-2 text-left"
            x-on:click="expanded = !expanded; suggestions = false" x-bind:aria-expanded="expanded" aria-controls="ai-today">
            <span class="text-xs font-semibold text-brand-700 dark:text-brand-100">Faturamento de hoje</span>
            <strong class="text-lg tabular-nums tracking-tight">{{ \App\Support\Money::format($revenue) }}</strong>
            <flux:icon.chevron-down class="ml-auto size-4" x-bind:class="expanded && 'rotate-180'" />
        </button>
        <button type="button" wire:click="$refresh" wire:loading.attr="disabled" aria-label="Atualizar resumo" title="Atualizar resumo"
            class="grid size-11 shrink-0 place-items-center rounded-xl text-brand-600 hover:bg-brand-100 dark:text-brand-200 dark:hover:bg-brand-800">
            <flux:icon.arrow-path class="size-4" wire:loading.class="animate-spin" />
        </button>
    </div>
    <div id="ai-today" x-cloak x-show="expanded" class="max-h-[40dvh] space-y-3 overflow-y-auto pb-3 text-sm">
        <p class="text-xs text-zinc-600 dark:text-zinc-300">Ontem até {{ now()->format('H:i') }} · {{ \App\Support\Money::format($previous) }}
            @if ($previous > 0)
                <strong @class(['ml-1','text-emerald-700 dark:text-emerald-300' => $revenue > $previous, 'text-red-700 dark:text-red-300' => $revenue < $previous])>
                    {{ $revenue > $previous ? '+' : '' }}{{ number_format(($revenue - $previous) * 100 / $previous, 1, ',', '.') }}%
                </strong>
            @endif
        </p>
        <dl class="grid grid-cols-2 gap-2 tabular-nums">
            <div><dt class="text-xs text-zinc-600 dark:text-zinc-300">Pedidos confirmados</dt><dd class="font-bold">{{ $briefing['Pedidos confirmados'] }}</dd></div>
            <div><dt class="text-xs text-zinc-600 dark:text-zinc-300">Ticket médio</dt><dd class="font-bold">{{ \App\Support\Money::format($briefing['Ticket médio (centavos)']) }}</dd></div>
        </dl>
        <div class="border-l-2 border-brand-400 pl-3">
            <p class="font-semibold">Próximo passo</p>
            <p>{{ $briefing['Próximo passo'] }}</p>
            @if ($status)
                <p class="mt-1 text-xs">{{ $briefing['Aguardando aceite'] }} aguardando aceite · {{ $briefing['Preparo atrasado'] + $briefing['Entrega atrasada'] }} em atraso · {{ $briefing['Cancelados hoje'] }} cancelados hoje</p>
            @endif
        </div>
        <div class="flex flex-wrap gap-x-4 text-sm font-semibold text-brand-600 underline-offset-4 dark:text-brand-200">
            <a class="inline-flex min-h-11 items-center hover:underline" href="{{ route('admin.orders.index', $status ? ['status' => $status] : []) }}">Ver pedidos</a>
            @if ($canReport)
                <a class="inline-flex min-h-11 items-center hover:underline" href="{{ route('admin.orders.report') }}">Abrir relatório</a>
            @endif
            @if ($canCompare && $usage < $quota)
                <button type="button" class="min-h-11 hover:underline" wire:click="usePrompt('rede')" wire:loading.attr="disabled">Comparar filiais</button>
            @endif
        </div>
    </div>
</section>

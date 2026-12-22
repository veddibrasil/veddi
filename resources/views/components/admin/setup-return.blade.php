{{-- Tela aberta a partir dos primeiros passos: caminho de volta. A Assinatura tem a própria barra. --}}
@php
    $user = auth()->user();
    $company = app()->bound('current.company') ? app('current.company') : null;
    $passo = request()->query('passo');
    $sub = request()->query('sub');
    $returnParams = ['passo' => $passo];
    if (request()->integer('filial') > 0) {
        $returnParams['filial'] = request()->integer('filial');
    }
    if (is_string($sub) && preg_match('/^[a-z0-9_-]+$/', $sub)) {
        $returnParams['sub'] = $sub;
    }
    $show = request()->query('origem') === 'guia'
        && is_string($passo) && preg_match('/^[a-z]+$/', $passo)
        && ! request()->routeIs('admin.setup', 'admin.billing')
        && $company && $user?->isCompanyAdmin($company);
@endphp

@if ($show)
    <div {{ $attributes->class('mb-4') }}><div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-white px-4 py-3 text-sm text-neutral-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-neutral-300">
        <span>Você veio dos primeiros passos.</span>
        <flux:button size="sm" icon="arrow-left" :href="route('admin.setup', $returnParams)">Voltar ao guia</flux:button>
    </div></div>
@endif

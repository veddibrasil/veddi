@php
    $company = app()->bound('current.company') ? app('current.company') : null;
    $user = auth()->user();
    $show = $company && $user && ! $user->isSuperAdmin()
        // No guia e no Dashboard o progresso já está na tela; no PDV nada pode empurrar o caixa.
        && ! request()->routeIs('admin.setup', 'admin.dashboard', 'admin.pdv*')
        // Quem veio do guia já vê o botão de volta (x-admin.setup-return).
        && request()->query('origem') !== 'guia'
        && $user->isCompanyAdmin($company)
        // Antes de pagar a ativação o guia redireciona de volta para a Assinatura.
        && $company->status !== 'PENDING_PAYMENT'
        && app(\App\Services\Company\SetupProgress::class)->shouldWarn($company);
@endphp

@if ($show)
    <div role="status" class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-900/30 dark:text-amber-200">
        <span>Sua loja ainda não está pronta para vender.</span>
        <a href="{{ route('admin.setup') }}" class="inline-flex min-h-11 items-center font-semibold hover:underline">Continuar configuração →</a>
    </div>
@endif

@php
    $accountTabs = array_filter([
        'profile.edit' => __('Perfil'),
        'user-password.edit' => __('Senha'),
        'two-factor.show' => Laravel\Fortify\Features::canManageTwoFactorAuthentication() ? __('Autenticação em dois fatores') : null,
        'appearance.edit' => __('Aparência'),
    ]);
@endphp

<div class="mb-6 w-full space-y-4">
    <x-admin.page-header title="Minha conta" description="Seu perfil, senha, segurança e aparência do painel." />

    <nav aria-label="{{ __('Minha conta') }}" class="overflow-x-auto border-b border-neutral-200 dark:border-zinc-700">
        <ul class="flex min-w-max gap-1 sm:min-w-0 sm:flex-wrap">
            @foreach ($accountTabs as $route => $label)
                <li>
                    <a
                        href="{{ route($route) }}"
                        wire:navigate
                        @if (request()->routeIs($route)) aria-current="page" @endif
                        class="-mb-px inline-flex items-center whitespace-nowrap border-b-2 px-3 py-2.5 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-amber-500 {{ request()->routeIs($route)
                            ? 'border-amber-500 text-amber-700 dark:text-amber-300'
                            : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900 dark:text-neutral-400 dark:hover:border-zinc-500 dark:hover:text-neutral-100' }}"
                    >
                        {{ $label }}
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
</div>

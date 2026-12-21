@props(['company' => null, 'user' => null, 'showOrderNotifications' => false, 'showAssistant' => false])

{{-- Barra do topo do painel: busca, empresa, aparência, notificações e conta.
     Tira da sidebar o que não é navegação, para ela caber na tela sem rolar. --}}
@php
    // Seletor de empresa: só aparece pra quem tem vínculo com mais de uma empresa.
    $switchableCompanies = ($user && ! $user->isSuperAdmin())
        ? $user->companies()->orderBy('companies.name')->get()
        : collect();
@endphp

<flux:header sticky class="veddi-topbar gap-1 sm:gap-2 !px-3 sm:!px-4 lg:!px-8" data-veddi-topbar>
    <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" aria-label="Abrir menu" />

    @if($company && $user && ! $user->isSuperAdmin())
        <livewire:admin.command-palette />
    @endif

    <flux:spacer />

    @if($showAssistant)
        <button type="button" aria-haspopup="dialog" x-data x-on:click="$dispatch('open-veddi-assistant')"
            class="hidden h-10 shrink-0 items-center gap-2 rounded-full bg-brand-600 px-3 text-sm font-semibold text-white hover:bg-brand-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 md:inline-flex print:hidden">
            <flux:icon.sparkles class="size-5" />
            <span class="max-xl:sr-only">Veddi IA</span>
        </button>
    @endif

    @if($switchableCompanies->count() > 1)
        <div data-test="company-switcher">
            <flux:dropdown position="bottom" align="end">
                <flux:button variant="ghost" size="sm" icon="building-storefront" icon-trailing="chevron-down" class="max-w-56">
                    <span class="truncate max-sm:sr-only">{{ $company?->name ?? 'Selecionar empresa' }}</span>
                </flux:button>

                <flux:menu>
                    <flux:menu.radio.group>
                        @foreach($switchableCompanies as $switchable)
                            <form method="POST" action="{{ route('admin.company.switch') }}">
                                @csrf
                                <input type="hidden" name="company_id" value="{{ $switchable->id }}">
                                <flux:menu.item type="submit" :icon="$switchable->id === $company?->id ? 'check' : null">
                                    {{ $switchable->name }}
                                </flux:menu.item>
                            </form>
                        @endforeach
                    </flux:menu.radio.group>
                </flux:menu>
            </flux:dropdown>
        </div>
    @endif

    <flux:dropdown x-data position="bottom" align="end">
        <flux:button variant="subtle" square aria-label="Aparência do painel">
            <flux:icon.sun x-show="$flux.appearance === 'light' || ($flux.appearance === 'system' && ! $flux.dark)" variant="mini" />
            <flux:icon.moon x-show="$flux.appearance === 'dark' || ($flux.appearance === 'system' && $flux.dark)" variant="mini" x-cloak />
        </flux:button>
        <flux:menu>
            <flux:menu.item icon="sun" x-on:click="$flux.appearance = 'light'">Tema claro</flux:menu.item>
            <flux:menu.item icon="moon" x-on:click="$flux.appearance = 'dark'">Tema escuro</flux:menu.item>
            <flux:menu.item icon="computer-desktop" x-on:click="$flux.appearance = 'system'">Tema do sistema</flux:menu.item>
        </flux:menu>
    </flux:dropdown>

    @if($user && ! $user->isSuperAdmin() && $showOrderNotifications)
        <livewire:admin.order-acceptance-alarm />
        <livewire:admin.notification-bell />
    @endif

    @if($user)
        <flux:dropdown position="bottom" align="end">
            <flux:profile :name="$user->name" :initials="$user->initials()" class="max-w-56 [&>span]:max-md:hidden" data-test="sidebar-menu-button" />

            <flux:menu>
                <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                    <flux:avatar :name="$user->name" :initials="$user->initials()" />
                    <div class="grid flex-1 text-start text-sm leading-tight">
                        <flux:heading class="truncate">{{ $user->name }}</flux:heading>
                        <flux:text class="truncate">{{ $user->email }}</flux:text>
                    </div>
                </div>
                <flux:menu.separator />
                <flux:menu.radio.group>
                    <flux:menu.item :href="route('profile.edit')" icon="user-circle" wire:navigate>
                        {{ __('Minha conta') }}
                    </flux:menu.item>
                    <flux:menu.item :href="route('docs')" icon="book-open-text">
                        {{ __('Documentação') }}
                    </flux:menu.item>
                </flux:menu.radio.group>
                <flux:menu.separator />
                <form method="POST" action="{{ route('logout') }}" class="w-full">
                    @csrf
                    <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full cursor-pointer" data-test="logout-button">
                        {{ __('Sair') }}
                    </flux:menu.item>
                </form>
            </flux:menu>
        </flux:dropdown>
    @endif
</flux:header>

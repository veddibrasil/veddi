<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>403 — Acesso não autorizado | {{ config('app.name', 'Laravel') }}</title>

    <link rel="icon" type="image/png" href="/favicon/favicon-96x96.png" sizes="96x96" />
    <link rel="icon" type="image/svg+xml" href="/favicon/favicon.svg" />
    <link rel="shortcut icon" href="/favicon/favicon.ico" />

    {{-- Bunny Fonts: é o único host de fontes liberado no CSP (SecurityHeaders). --}}
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    <link href="https://fonts.bunny.net/css?family=nunito-sans:300,400,500,600,700&display=swap" rel="stylesheet">

    {{-- Só o CSS: app.js espera o Alpine do Livewire, que esta página não carrega (dava "Alpine is not defined"). --}}
    @vite(['resources/css/app.css'])
    @fluxAppearance
</head>
<body class="min-h-screen bg-[#f8f8fb] dark:bg-[#0d1825] flex items-center justify-center px-4">
    <div class="w-full max-w-lg text-center">
        <div class="relative mx-auto mb-8 flex items-center justify-center" style="width:8rem;height:8rem">
            <div class="absolute inset-0 rounded-full bg-[#7A00A3]/10 dark:bg-[#7A00A3]/20"></div>
            <svg xmlns="http://www.w3.org/2000/svg" class="relative z-10" style="width:3.5rem;height:3.5rem;color:#7A00A3" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
            </svg>
        </div>

        <h1 class="text-2xl font-bold text-zinc-800 dark:text-zinc-100 mb-2">Acesso não autorizado</h1>
        <p class="text-zinc-500 dark:text-zinc-400 text-base mb-8 leading-relaxed">
            Seu usuário não tem permissão para abrir esta tela.<br>
            Se precisar dela, peça ao administrador da empresa.
        </p>

        <div class="flex flex-col sm:flex-row items-center justify-center gap-3">
            @auth
                {{-- "/" decide pelo papel (User::homeRouteName): sempre uma tela que o usuário pode abrir. --}}
                <a href="{{ url('/') }}" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg bg-[#7A00A3] hover:bg-[#5c0079] text-white font-semibold text-sm transition-colors shadow" data-test="forbidden-home">
                    Ir para a minha tela
                </a>
            @else
                <a href="{{ route('login') }}" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg bg-[#7A00A3] hover:bg-[#5c0079] text-white font-semibold text-sm transition-colors shadow">
                    Fazer login
                </a>
            @endauth
        </div>
    </div>
</body>
</html>

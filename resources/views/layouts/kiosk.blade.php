<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    {{-- Zoom desabilitado de propósito (quiosque): texto já nasce >= 24 px e pinça atrapalharia o cliente seguinte. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    {{-- Totem instalável (PWA): ver PwaController. Em tela cheia, sem barra do navegador. --}}
    <link rel="manifest" href="{{ route('kiosk.manifest') }}">
    <meta name="theme-color" content="#ffffff">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Totem">
    <link rel="apple-touch-icon" href="/favicon/pwa/totem-180.png">
    <link rel="icon" type="image/png" sizes="192x192" href="/favicon/pwa/totem-192.png">
    <title>{{ isset($currentCompany) ? $currentCompany->name.' · Totem' : 'Totem' }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    {{-- Sem bloquear a pintura: com a CDN de fontes fora do ar o aparelho ficaria em branco. --}}
    <link href="https://fonts.bunny.net/css?family=nunito-sans:600,700&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    {{-- Formato da tela antes da primeira pintura (retrato/grande/compacto); kiosk.js refaz com a escala da interface. --}}
    <script>
        (function () {
            var w = window.innerWidth, h = window.innerHeight, c = document.documentElement.classList;
            if (h > w) c.add('k-portrait');
            if (Math.max(w, h) >= 1700) c.add('k-xl');
            if (h > w && h >= 1700) c.add('k-tall');
            if (w < 1400) c.add('k-compact');
            if (h < 790 && w >= h) c.add('k-short');
            if (w < 700) c.add('k-narrow');
            if (w < 1100 && w >= h) c.add('k-tight');
            if (w < 780) c.add('k-slim');
        })();
    </script>
    {{-- O convite de instalação do navegador chega cedo (antes do Alpine): guardar para a tela de "Instale o app". --}}
    <script>
        window.kioskInstall = { prompt: null, done: false };
        window.addEventListener('beforeinstallprompt', function (e) {
            e.preventDefault();
            window.kioskInstall.prompt = e;
            window.dispatchEvent(new Event('kiosk-install-ready'));
        });
        window.addEventListener('appinstalled', function () {
            window.kioskInstall.prompt = null;
            window.kioskInstall.done = true;
            window.dispatchEvent(new Event('kiosk-install-done'));
        });
    </script>
    @vite(['resources/css/kiosk.css', 'resources/js/kiosk/kiosk.js'])
    @livewireStyles
</head>
<body oncontextmenu="return false">
    {{ $slot }}
    @livewireScripts
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () { navigator.serviceWorker.register('{{ route('kiosk.sw', [], false) }}', { scope: '/totem/' }).catch(function () {}); });
        }
    </script>
</body>
</html>

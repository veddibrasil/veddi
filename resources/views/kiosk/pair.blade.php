<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=no">
    <meta name="robots" content="noindex">
    <title>Parear totem</title>
    <link rel="manifest" href="{{ route('kiosk.manifest') }}">
    <meta name="theme-color" content="#ffffff">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <link rel="apple-touch-icon" href="/favicon/apple-touch-icon.png">
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-dvh bg-zinc-100 font-sans text-zinc-900 flex items-center justify-center p-6">
    <form method="POST" action="{{ route('kiosk.pair.store') }}" class="w-full max-w-md rounded-2xl bg-white p-8 shadow-lg space-y-5">
        @csrf
        <h1 class="text-3xl font-bold">Parear totem</h1>
        <p class="text-lg text-zinc-600">Digite o código gerado no painel, em Totens.</p>
        <label for="code" class="block text-lg font-semibold">Código de pareamento</label>
        <input id="code" name="code" type="text" inputmode="text" autocomplete="off" autocapitalize="characters" spellcheck="false"
               maxlength="12" required autofocus placeholder="ABCD2345"
               class="w-full rounded-xl border-2 border-zinc-400 px-4 py-4 text-3xl tracking-[0.3em] uppercase">
        @error('code')
            <p role="alert" class="text-lg font-semibold text-red-700">{{ $message }}</p>
        @enderror
        <button type="submit" class="w-full rounded-xl bg-zinc-900 px-6 py-5 text-2xl font-bold text-white">Parear</button>

        {{-- Só aparece quando o navegador oferece a instalação (Chrome/Edge) e o app ainda não está instalado. --}}
        <div id="install-box" class="hidden space-y-2 border-t border-zinc-200 pt-5">
            <p class="text-base text-zinc-600">Instale o totem neste aparelho para abrir em tela cheia, sem a barra do navegador.</p>
            <button type="button" id="install-btn" class="w-full rounded-xl border-2 border-zinc-900 px-6 py-4 text-xl font-bold text-zinc-900">Instalar o totem</button>
        </div>
    </form>
    <script>
        var deferredInstall = null;
        window.addEventListener('beforeinstallprompt', function (e) {
            e.preventDefault();
            deferredInstall = e;
            document.getElementById('install-box').classList.remove('hidden');
        });
        document.getElementById('install-btn').addEventListener('click', function () {
            if (!deferredInstall) { return; }
            deferredInstall.prompt();
            deferredInstall.userChoice.finally(function () {
                deferredInstall = null;
                document.getElementById('install-box').classList.add('hidden');
            });
        });
        window.addEventListener('appinstalled', function () { document.getElementById('install-box').classList.add('hidden'); });
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('{{ route('kiosk.sw', [], false) }}', { scope: '/totem/' }).catch(function () {});
        }
    </script>
</body>
</html>

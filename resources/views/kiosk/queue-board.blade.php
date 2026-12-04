@php
    $theme = app(\App\Services\Kiosk\KioskTheme::class)->variables($company, new \App\Models\Kiosk);
    $primary = $theme['--k-primary'];
    $onPrimary = $theme['--k-on-primary'];
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Senhas · {{ $company->name }}</title>
    {{-- Fila instalável (PWA próprio, separado do totem): ver PwaController. --}}
    <link rel="manifest" href="{{ route('kiosk.board.manifest', ['token' => $token], false) }}">
    <meta name="theme-color" content="#15803d">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Senhas">
    <link rel="apple-touch-icon" href="/favicon/pwa/fila-180.png">
    <link rel="icon" type="image/png" sizes="192x192" href="/favicon/pwa/fila-192.png">
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    {{-- Sem bloquear a pintura: com a CDN de fontes fora do ar o aparelho ficaria em branco. --}}
    <link href="https://fonts.bunny.net/css?family=nunito-sans:600,800,900&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    <style>
        :root { --primary: {{ $primary }}; --on-primary: {{ $onPrimary }}; --ready: #15803d; --ready-soft: #dcfce7; }
        * { box-sizing: border-box; }
        html, body { height: 100%; margin: 0; overflow: hidden; background: #fff; color: #18181b;
                     font-family: 'Nunito Sans', ui-sans-serif, system-ui, sans-serif; cursor: none; }
        body.show-cursor { cursor: default; }
        .board { display: grid; grid-template-rows: auto 1fr auto; height: 100%; }

        header { display: flex; align-items: center; justify-content: space-between; gap: 2vmin; padding: 2vmin 3vmin;
                 background: var(--primary); color: var(--on-primary); }
        header .brand { display: flex; align-items: center; gap: 2vmin; min-width: 0; }
        header img { height: 7vmin; width: 7vmin; object-fit: contain; border-radius: 1vmin; background: #fff; padding: .5vmin; }
        header h1 { margin: 0; font-size: 4vmin; font-weight: 900; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        header .branch { font-size: 2.2vmin; font-weight: 600; opacity: .9; }
        #clock { font-size: 5vmin; font-weight: 900; font-variant-numeric: tabular-nums; }

        main { display: grid; grid-template-columns: 1fr 1.3fr; min-height: 0; }
        section { display: flex; flex-direction: column; min-height: 0; padding: 3vmin 3vmin 2vmin; }
        section + section { border-left: .6vmin solid #e4e4e7; }
        section h2 { margin: 0 0 2.5vmin; font-size: 4.4vmin; font-weight: 900; letter-spacing: .02em; text-transform: uppercase; display: flex; align-items: center; gap: 1.5vmin; }
        section h2 small { font-size: 2.2vmin; font-weight: 600; text-transform: none; letter-spacing: 0; color: #52525b; }
        #ready-col h2 { color: var(--ready); }
        .dot { width: 2.4vmin; height: 2.4vmin; border-radius: 50%; background: #d97706; flex: none; }
        #ready-col .dot { background: var(--ready); }

        .tickets { display: flex; flex-wrap: wrap; align-content: flex-start; gap: 1.6vmin; min-height: 0; overflow: hidden; }
        .ticket { font-weight: 900; font-variant-numeric: tabular-nums; line-height: 1; border-radius: 2vmin; text-align: center;
                  font-size: var(--fs); padding: .2em .32em; min-width: 2.1em; background: #f4f4f5; color: #18181b; border: .5vmin solid #d4d4d8; }
        #ready-col .ticket { background: var(--ready); color: #fff; border-color: var(--ready); }
        /* Poucos números = bem grandes (lê-se de longe); muitos = menores para caberem sem rolar. */
        #preparing { --fs: 10vmin; } #preparing.s-md { --fs: 8vmin; } #preparing.s-sm { --fs: 6vmin; } #preparing.s-xs { --fs: 4.6vmin; }
        #ready { --fs: 15vmin; } #ready.s-md { --fs: 11vmin; } #ready.s-sm { --fs: 8vmin; } #ready.s-xs { --fs: 6vmin; }
        .ticket.more { background: transparent; border-style: dashed; color: #52525b; font-size: calc(var(--fs) * .6); }
        #ready-col .ticket.more { background: transparent; color: var(--ready); border-color: var(--ready); }
        .ticket.fresh { animation: pop 1s ease-in-out 6; }
        @keyframes pop { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.12); box-shadow: 0 0 0 1.2vmin var(--ready-soft); } }

        .empty { font-size: 3vmin; font-weight: 600; color: #71717a; margin: 0; }
        footer { display: flex; justify-content: space-between; gap: 2vmin; padding: 1.6vmin 3vmin; border-top: .6vmin solid #e4e4e7; font-size: 2.4vmin; font-weight: 600; color: #3f3f46; }
        #offline { display: none; color: #b45309; font-weight: 800; }
        #offline.on { display: inline; }

        #actions { position: fixed; right: 2vmin; bottom: 8vmin; display: flex; gap: 12px; opacity: 0; pointer-events: none; transition: opacity .2s; }
        #actions button { font-family: inherit; font-size: 18px; font-weight: 800; padding: 12px 18px; border-radius: 999px; border: 2px solid #18181b;
                          background: #fff; color: #18181b; cursor: pointer; }
        #actions button[hidden] { display: none; }
        /* Botão focado pelo controle da TV/teclado também aparece. */
        body.show-cursor #actions, #actions:focus-within { opacity: 1; pointer-events: auto; }
        #gone { color: #b91c1c; font-weight: 800; }

        @media (orientation: portrait) {
            main { grid-template-columns: 1fr; grid-template-rows: 1.2fr 1fr; }
            section + section { border-left: 0; border-top: .6vmin solid #e4e4e7; }
            #ready-col { order: -1; }
            #preparing { --fs: 8vmin; } #preparing.s-md { --fs: 6.5vmin; } #preparing.s-sm { --fs: 5vmin; } #preparing.s-xs { --fs: 4vmin; }
            #ready { --fs: 11vmin; } #ready.s-md { --fs: 8.5vmin; } #ready.s-sm { --fs: 6.5vmin; } #ready.s-xs { --fs: 5vmin; }
        }
        @media (prefers-reduced-motion: reduce) { .ticket.fresh { animation: none; outline: .6vmin solid var(--ready-soft); } }
    </style>
</head>
<body>
    <div class="board">
        <header>
            <div class="brand">
                @if ($company->logo_url)
                    <img src="{{ $company->logo_url }}" alt="">
                @endif
                <div>
                    <h1>{{ $company->name }}</h1>
                    <div class="branch">{{ $branch->name }}</div>
                </div>
            </div>
            <div id="clock" aria-hidden="true"></div>
        </header>

        <main>
            <section id="preparing-col" aria-labelledby="preparing-title">
                <h2 id="preparing-title"><span class="dot"></span>Preparando <small>já estamos fazendo</small></h2>
                <div class="tickets" id="preparing"></div>
                <p class="empty" id="preparing-empty">Nenhum pedido em preparo agora.</p>
            </section>

            <section id="ready-col" aria-labelledby="ready-title">
                <h2 id="ready-title"><span class="dot"></span>Pronto <small>retire no balcão</small></h2>
                <div class="tickets" id="ready" aria-live="polite" aria-atomic="false"></div>
                <p class="empty" id="ready-empty">Sua senha aparece aqui quando o pedido ficar pronto.</p>
            </section>
        </main>

        <footer>
            <span>Acompanhe a sua senha: quando ela aparecer em <strong>Pronto</strong>, é só retirar.</span>
            <span id="offline" role="status">Sem conexão, tentando de novo…</span>
            <span id="gone" role="alert" hidden>Este painel foi desativado. Abra o novo link do painel.</span>
        </footer>
    </div>
    <div id="actions">
        <button type="button" id="install" hidden>Instalar o painel</button>
        <button type="button" id="fs">Tela cheia</button>
    </div>

    <script>
        (function () {
            var DATA_URL = @json(route('kiosk.board.data', ['token' => $token]));
            var POLL_MS = {{ max(2, $pollSeconds) }} * 1000;
            var MAX = {{ (int) config('kiosk.queue_board.max_per_column') }};
            var seenReady = null;
            var failures = 0;

            function el(id) { return document.getElementById(id); }

            function render(id, codes, total, fresh) {
                var box = el(id);
                // Lista igual à da tela: não recria, senão o pulso da senha recém-pronta era cortado no poll seguinte.
                var signature = codes.join(',') + '|' + total;
                if (box.dataset.signature === signature) { return; }
                box.dataset.signature = signature;
                box.textContent = '';
                box.className = 'tickets' + (codes.length > 18 ? ' s-xs' : (codes.length > 12 ? ' s-sm' : (codes.length > 6 ? ' s-md' : '')));
                codes.forEach(function (code) {
                    var d = document.createElement('div');
                    d.className = 'ticket' + (fresh && fresh.has(code) ? ' fresh' : '');
                    d.textContent = code;
                    box.appendChild(d);
                });
                if (total > codes.length) {
                    var more = document.createElement('div');
                    more.className = 'ticket more';
                    more.textContent = '+' + (total - codes.length);
                    box.appendChild(more);
                }
                el(id + '-empty').style.display = codes.length ? 'none' : 'block';
            }

            function apply(data) {
                var ready = data.ready || [];
                // Senha que acabou de ficar pronta pulsa por alguns segundos (a 1ª carga não conta).
                var fresh = null;
                if (seenReady !== null) {
                    fresh = new Set(ready.filter(function (c) { return !seenReady.has(c); }));
                }
                seenReady = new Set(ready);
                render('preparing', data.preparing || [], data.preparing_total || 0, null);
                render('ready', ready, data.ready_total || 0, fresh);
            }

            // Link trocado ou desativado no painel (404): limpa as senhas, senão a TV mostraria uma fila velha.
            function gone(off) {
                el('gone').hidden = !off;
                if (off) {
                    el('offline').classList.remove('on');
                    seenReady = null;
                    render('preparing', [], 0, null);
                    render('ready', [], 0, null);
                }
            }

            function poll() {
                fetch(DATA_URL, { cache: 'no-store', headers: { 'Accept': 'application/json' } })
                    .then(function (r) {
                        if (r.status === 404) { failures = 0; gone(true); return null; }
                        if (!r.ok) { throw new Error(r.status); }
                        return r.json();
                    })
                    .then(function (data) { if (data) { failures = 0; el('offline').classList.remove('on'); gone(false); apply(data); } })
                    .catch(function () { failures++; if (failures >= 2) { el('offline').classList.add('on'); } })
                    .then(function () { setTimeout(poll, POLL_MS); });
            }

            function tick() {
                el('clock').textContent = new Date().toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
            }

            apply(@json($snapshot));
            tick(); setInterval(tick, 15000);
            setTimeout(poll, POLL_MS);

            // A TV fica dias ligada: recarrega de tempos em tempos para pegar versão nova (só com rede).
            setTimeout(function () { if (navigator.onLine) { location.reload(); } }, 6 * 60 * 60 * 1000);

            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.register(@json(route('kiosk.board.sw', [], false)), { scope: @json(\App\Http\Controllers\Kiosk\PwaController::BOARD_SCOPE) }).catch(function () {});
            }

            // Instalar como app (Chrome/Edge/TV box). Rodando instalado não há o que instalar nem precisa de "Tela cheia".
            var installPrompt = null;
            var installed = ['fullscreen', 'standalone', 'minimal-ui'].some(function (m) { return window.matchMedia('(display-mode: ' + m + ')').matches; }) || navigator.standalone === true;
            window.addEventListener('beforeinstallprompt', function (e) {
                e.preventDefault();
                installPrompt = e;
                el('install').hidden = false;
                reveal();
            });
            window.addEventListener('appinstalled', function () { installPrompt = null; el('install').hidden = true; });
            el('install').addEventListener('click', function () {
                if (!installPrompt) { return; }
                installPrompt.prompt();
                installPrompt.userChoice.finally(function () { installPrompt = null; el('install').hidden = true; });
            });
            if (installed) { el('fs').hidden = true; }

            // Tela não apaga (quando o navegador permite).
            var lock = null;
            function keepAwake() {
                if ('wakeLock' in navigator) { navigator.wakeLock.request('screen').then(function (l) { lock = l; }).catch(function () {}); }
            }
            keepAwake();
            document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { keepAwake(); } });

            // Botão de tela cheia só aparece quando alguém mexe no mouse/toca.
            var hideTimer = null;
            function reveal() {
                document.body.classList.add('show-cursor');
                clearTimeout(hideTimer);
                hideTimer = setTimeout(function () { document.body.classList.remove('show-cursor'); }, 3000);
            }
            ['mousemove', 'touchstart', 'keydown'].forEach(function (e) { document.addEventListener(e, reveal, { passive: true }); });
            el('fs').addEventListener('click', function () {
                if (document.fullscreenElement) { document.exitFullscreen(); } else { document.documentElement.requestFullscreen().catch(function () {}); }
            });
        })();
    </script>
</body>
</html>

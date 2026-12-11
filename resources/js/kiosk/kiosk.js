import QRCode from 'qrcode';
import './printer.js';

window.QRCode = QRCode;

/**
 * Totem: relógio de inatividade, contagem regressiva, QR do Pix e teclado virtual.
 * Nada aqui decide dinheiro: só interface. Sem hover, sem animação essencial.
 */
/**
 * Formato da tela em classes no <html> (o Livewire nunca mexe nele): retrato, grande (lado maior >= 1700),
 * alto (retrato >= 1700, onde o modo baixo vale) e compacto (largura lógica < 1200, etapas viram "Passo X de 5").
 * Medidas lógicas = pixels da tela / escala da interface (--k-scale).
 */
window.kioskFormat = () => {
    const el = document.querySelector('.kiosk');
    const scale = el ? (parseFloat(getComputedStyle(el).getPropertyValue('--k-scale')) || 1) : 1;
    const w = window.innerWidth / scale;
    const h = window.innerHeight / scale;
    const root = document.documentElement.classList;
    root.toggle('k-portrait', h > w);
    root.toggle('k-xl', Math.max(w, h) >= 1700);
    root.toggle('k-tall', h > w && h >= 1700);
    root.toggle('k-compact', w < 1400);
    root.toggle('k-short', h < 790 && w >= h);
    root.toggle('k-narrow', w < 700);
    // Painel de 10" em paisagem (1024x600) e retrato estreito (720x1280): o teclado de 10 teclas e o rodapé precisam de regras próprias.
    root.toggle('k-tight', w < 1100 && w >= h);
    root.toggle('k-slim', w < 780);
};
window.addEventListener('resize', () => window.kioskFormat());
window.addEventListener('orientationchange', () => window.kioskFormat());

const registerKiosk = () => {
    // Passos em que a inatividade zera a sessão (espera de cartão/Pix tem relógio próprio).
    const IDLE_STEPS = ['consumption', 'menu', 'suggestions', 'review', 'identify', 'payment', 'failed', 'pix_expired', 'admin_pin', 'admin'];

    // Teclas que o navegador deixa a página capturar em tela cheia (Keyboard Lock API, Chrome/Edge no desktop).
    const LOCKED_KEYS = ['Escape', 'F11', 'F5', 'F12', 'KeyW', 'KeyT', 'KeyN', 'KeyR', 'KeyL', 'AltLeft', 'AltRight', 'MetaLeft', 'MetaRight'];
    const MAINTENANCE_MS = 10 * 60 * 1000;

    window.Alpine.data('kioskShell', (idleSeconds = 60, lockEnabled = false, requireInstall = false) => ({
        idle: 0,
        warning: false,
        timer: null,
        bump: false,

        // Bloqueio do aparelho (PWA/navegador). Um site não impede Home/Recentes do Android nem a tecla Windows:
        // isso é do sistema (fixar app com PIN, Acesso atribuído, Acesso Guiado). Aqui: tela cheia obrigatória,
        // teclas e "voltar" travados e saída só pelo PIN do totem (menu administrativo).
        lockOn: lockEnabled,
        lockNeeded: false,
        // App instalado obrigatório: no navegador a tela fica coberta pedindo a instalação (não basta tela cheia).
        needInstall: lockEnabled && requireInstall,
        canInstall: !!(window.kioskInstall && window.kioskInstall.prompt),
        justInstalled: !!(window.kioskInstall && window.kioskInstall.done),
        ios: /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1),
        maintenance: false,
        mode: 'browser',
        maintenanceTimer: null,
        wakeLock: null,

        displayMode() {
            const media = (query) => !!(window.matchMedia && window.matchMedia(query).matches);
            // Com instalação obrigatória, tela cheia de aba continua sendo "browser" (o painel mostra a verdade).
            const tabFullscreen = !this.needInstall && (document.fullscreenElement || document.webkitFullscreenElement);
            if (tabFullscreen || media('(display-mode: fullscreen)')) return 'fullscreen';
            if (media('(display-mode: standalone)') || media('(display-mode: minimal-ui)') || navigator.standalone === true) return 'standalone';
            return 'browser';
        },

        // Rodando como app instalado (manifest fullscreen/standalone), não numa aba: tela cheia de aba não conta.
        isInstalled() {
            const media = (query) => !!(window.matchMedia && window.matchMedia(query).matches);
            return media('(display-mode: fullscreen)') || media('(display-mode: standalone)') || media('(display-mode: minimal-ui)') || navigator.standalone === true;
        },

        async installApp() {
            const ev = window.kioskInstall && window.kioskInstall.prompt;
            if (!ev) return;
            try {
                await ev.prompt();
                const choice = await ev.userChoice;
                if (choice && choice.outcome === 'accepted') this.justInstalled = true;
            } catch (e) { /* o navegador recusou: as instruções manuais continuam na tela */ }
            window.kioskInstall.prompt = null;
            this.canInstall = false;
        },

        canFullscreen() {
            const el = document.documentElement;
            return !!(el.requestFullscreen || el.webkitRequestFullscreen);
        },

        // Tela cheia (ou app instalado) = tudo certo. Só trava o cliente quando o aparelho sabe entrar em tela cheia.
        checkLock() {
            this.mode = this.displayMode();
            this.canInstall = !!(window.kioskInstall && window.kioskInstall.prompt);
            this.lockNeeded = this.lockOn && !this.maintenance && (this.needInstall
                ? !this.isInstalled()
                : this.mode === 'browser' && this.canFullscreen());

            if (this.lockOn && !this.maintenance && document.fullscreenElement && navigator.keyboard && navigator.keyboard.lock) {
                navigator.keyboard.lock(LOCKED_KEYS).catch(() => {});
            }
        },

        async enterFullscreen() {
            const el = document.documentElement;
            const request = el.requestFullscreen || el.webkitRequestFullscreen;
            try { if (request) await request.call(el, { navigationUI: 'hide' }); } catch (e) { /* o navegador recusou: a camada continua */ }
            this.checkLock();
        },

        startMaintenance() {
            this.maintenance = true;
            this.lockNeeded = false;
            clearTimeout(this.maintenanceTimer);
            this.maintenanceTimer = setTimeout(() => this.endMaintenance(), MAINTENANCE_MS);
            if (navigator.keyboard && navigator.keyboard.unlock) navigator.keyboard.unlock();
            const exit = document.exitFullscreen || document.webkitExitFullscreen;
            if (document.fullscreenElement && exit) exit.call(document).catch(() => {});
        },

        endMaintenance() {
            clearTimeout(this.maintenanceTimer);
            this.maintenance = false;
            this.checkLock();
        },

        adminStep() { return ['admin_pin', 'admin'].includes(this.$wire.step); },

        async keepAwake() {
            try {
                if (navigator.wakeLock && document.visibilityState === 'visible' && !this.wakeLock) {
                    this.wakeLock = await navigator.wakeLock.request('screen');
                    this.wakeLock.addEventListener('release', () => { this.wakeLock = null; });
                }
            } catch (e) { /* sem permissão: o aparelho cuida da tela acesa */ }
        },

        initLock() {
            // Pinça (iOS), arrastar e menu de contexto fora; atalhos de navegador e "voltar" do sistema travados.
            ['gesturestart', 'dragstart'].forEach((name) => document.addEventListener(name, (e) => { if (this.lockOn) e.preventDefault(); }));

            window.addEventListener('keydown', (e) => {
                if (!this.lockOn || this.maintenance) return;
                const mod = e.ctrlKey || e.metaKey;
                const blocked = ['F5', 'F11', 'F12'].includes(e.key)
                    || (mod && ['r', 'w', 't', 'n', 'l', 'p', 's', 'u', 'o'].includes(e.key.toLowerCase()))
                    || (mod && e.shiftKey && ['i', 'j', 'c'].includes(e.key.toLowerCase()))
                    || (e.altKey && ['ArrowLeft', 'ArrowRight'].includes(e.key));
                if (blocked) e.preventDefault();
            }, true);

            history.pushState({ kiosk: true }, '', window.location.href);
            window.addEventListener('popstate', () => {
                if (this.lockOn && !this.maintenance) history.pushState({ kiosk: true }, '', window.location.href);
            });

            window.addEventListener('kiosk-maintenance', () => this.startMaintenance());
            window.addEventListener('kiosk-install-ready', () => this.checkLock());
            window.addEventListener('kiosk-install-done', () => { this.justInstalled = true; this.checkLock(); });
            ['fullscreenchange', 'webkitfullscreenchange', 'visibilitychange', 'resize'].forEach((name) => {
                (name === 'visibilitychange' ? document : window).addEventListener(name, () => { this.checkLock(); this.keepAwake(); });
            });

            this.lockTimer = setInterval(() => this.checkLock(), 2000);
            this.checkLock();
            this.keepAwake();
        },

        init() {
            window.kioskFormat();
            if (this.lockOn) this.initLock();
            // Selo do carrinho "pula" quando um item entra (confirmação visual além do texto).
            window.addEventListener('kiosk-added', () => { this.bump = false; this.$nextTick(() => { this.bump = true; setTimeout(() => { this.bump = false; }, 350); }); });

            // Heartbeat a cada 60 s: o painel mostra online/offline e o alerta de totem sem sinal depende dele.
            const beat = () => fetch('/totem/api/heartbeat', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '' },
                body: JSON.stringify({ app_version: 'web', device_model: navigator.userAgent.slice(0, 60), display_mode: this.displayMode(), fullscreen: this.displayMode() === 'fullscreen' }),
                credentials: 'same-origin',
            }).then((res) => {
                // Token revogado (401): volta ao pareamento. Sessão vencida (419): recarrega e renova o CSRF.
                if (res.status === 401) { window.location.assign('/totem/parear'); }
                else if (res.status === 419) { window.location.reload(); }
            }).catch(() => {});
            beat();
            this.beatTimer = setInterval(beat, 60000);

            const touch = () => { this.idle = 0; this.warning = false; };
            ['pointerdown', 'touchstart', 'keydown'].forEach((e) => window.addEventListener(e, touch, { passive: true }));

            this.timer = setInterval(() => {
                // Em manutenção o técnico não é reiniciado por inatividade (a manutenção expira sozinha em 10 min).
                if (this.maintenance && this.$wire.step !== 'admin') this.endMaintenance();
                if (this.maintenance || !IDLE_STEPS.includes(this.$wire.step)) { this.idle = 0; this.warning = false; return; }
                this.idle += 1;
                this.warning = this.idle >= idleSeconds - 10;
                if (this.idle >= idleSeconds) { this.idle = 0; this.warning = false; this.$wire.idleReset(); }
            }, 1000);
        },

        remaining() { return Math.max(0, idleSeconds - this.idle); },
        keepGoing() { this.idle = 0; this.warning = false; },
        destroy() { clearInterval(this.timer); clearInterval(this.beatTimer); clearInterval(this.lockTimer); clearTimeout(this.maintenanceTimer); },
    }));

    // Toque longo (3 s) no logo da atração abre o menu administrativo (PIN validado no servidor).
    window.Alpine.data('kioskLongPress', (ms = 3000) => ({
        timer: null,
        down() { this.timer = setTimeout(() => this.$wire.openAdmin(), ms); },
        up() { clearTimeout(this.timer); },
    }));

    // data-hold="1" no elemento segura a contagem (nota fiscal ainda saindo), por no máximo holdMax segundos.
    window.Alpine.data('kioskCountdown', (seconds, onEnd, holdMax = 90) => ({
        left: seconds,
        total: seconds,
        timer: null,
        held: 0,

        // Anel: circunferência do círculo de raio 70 (a tela desenha o resto).
        offset() { return 2 * Math.PI * 70 * (1 - this.left / Math.max(1, this.total)); },

        init() {
            const el = this.$el;
            this.timer = setInterval(() => {
                if (el.dataset.hold === '1' && this.held < holdMax) { this.held += 1; return; }
                this.left = Math.max(0, this.left - 1);
                if (this.left === 0) { clearInterval(this.timer); onEnd && onEnd(); }
            }, 1000);
        },

        label() {
            const m = Math.floor(this.left / 60);
            const s = String(this.left % 60).padStart(2, '0');
            return `${m}:${s}`;
        },

        destroy() { clearInterval(this.timer); },
    }));

    window.Alpine.data('kioskQr', (text) => ({
        init() {
            if (text) {
                window.QRCode.toCanvas(this.$refs.canvas, text, { width: 460, margin: 1, errorCorrectionLevel: 'M' });
            }
        },
    }));

    // Menu administrativo: escolhe como este aparelho fala com a impressora.
    window.Alpine.data('kioskPrinterSetup', () => ({
        label: '',
        hint: '',
        usbSupported: window.kioskPrinter.usbSupported(),

        qzPrinters: [],

        init() { this.refresh(); },

        async useQz() {
            this.hint = 'Procurando o QZ Tray…';
            try {
                this.qzPrinters = await window.kioskPrinter.qzPrinters();
                this.hint = this.qzPrinters.length ? 'Escolha a impressora térmica deste totem.' : 'O QZ Tray não achou impressora instalada.';
            } catch (e) {
                console.warn('[kiosk-print] QZ Tray', e);
                this.hint = 'QZ Tray não respondeu. Abra o QZ Tray nesta máquina e tente de novo.';
            }
        },

        async chooseQz(name) {
            window.kioskPrinter.useQz(name);
            this.qzPrinters = [];
            await this.refresh();
        },

        async refresh() {
            const status = await window.kioskPrinter.status();
            this.label = status.label;
            this.hint = status.hint;
        },

        // requestDevice só funciona dentro do toque do usuário.
        async connectUsb() {
            const ok = await window.kioskPrinter.connectUsb();
            await this.refresh();
            if (!ok) this.hint = 'Nenhuma impressora escolhida. Confira o cabo USB e tente de novo.';
        },

        async useAuto() {
            window.kioskPrinter.useAuto();
            this.qzPrinters = [];
            await this.refresh();
        },

        async useSystem() {
            window.kioskPrinter.useSystem();
            await this.refresh();
        },
    }));

    // Tela "Seus dados": um teclado só, que escreve no campo em foco (nome em letras, CPF em números).
    window.Alpine.data('kioskCoupon', () => ({
        open: false,
        code: '',
        rows: [['1','2','3','4','5','6','7','8','9','0'], ['Q','W','E','R','T','Y','U','I','O','P'], ['A','S','D','F','G','H','J','K','L'], ['Z','X','C','V','B','N','M','-','_']],

        show() { this.code = ''; this.open = true; },
        close() { this.open = false; this.code = ''; },
        press(key) { if (this.code.length < 30) this.code += key; },
        back() { this.code = this.code.slice(0, -1); },
    }));

    window.Alpine.data('kioskForm', (initialName = '', initialCpf = '', hasName = true, hasCpf = true, initialPhone = '', hasPhone = false, startFocus = null) => ({
        focus: startFocus || (hasName ? 'name' : (hasCpf ? 'cpf' : 'phone')),
        name: initialName,
        cpf: initialCpf,
        phone: '',
        hasName,
        hasCpf,
        hasPhone,

        init() {
            this.phone = this.maskPhone(initialPhone);
            // Campo em foco sempre à vista, mesmo quando o formulário rola em tela baixa.
            const reveal = () => this.$nextTick(() => document.getElementById(`k-${this.focus}`)?.scrollIntoView({ block: 'nearest' }));
            this.$watch('focus', reveal);
            if (this.hasPhone) reveal();
        },

        maskPhone(raw) {
            const d = String(raw).replace(/\D/g, '').slice(0, 11);
            if (d.length <= 2) return d;
            const cut = d.length > 10 ? 7 : 6;
            return `(${d.slice(0, 2)}) ${d.slice(2, cut)}${d.length > cut ? '-' + d.slice(cut) : ''}`;
        },
        alpha: [['Q','W','E','R','T','Y','U','I','O','P'], ['A','S','D','F','G','H','J','K','L'], ['Z','X','C','V','B','N','M']],
        num: [['1','2','3'], ['4','5','6'], ['7','8','9']],

        maskCpf(raw) {
            const d = raw.replace(/\D/g, '').slice(0, 11);
            let out = d.slice(0, 3);
            if (d.length > 3) out += '.' + d.slice(3, 6);
            if (d.length > 6) out += '.' + d.slice(6, 9);
            if (d.length > 9) out += '-' + d.slice(9, 11);
            return out;
        },

        isNum() { return this.focus !== 'name'; },

        press(key) {
            if (this.focus === 'name') {
                if (this.name.length >= 30) return;
                // Primeira letra de cada palavra em maiúscula, o resto minúsculo.
                const prev = this.name.slice(-1);
                this.name += (this.name === '' || prev === ' ') ? key.toUpperCase() : key.toLowerCase();
                this.$wire.$set('name', this.name, false);
            } else if (this.focus === 'phone' && /\d/.test(key)) {
                this.phone = this.maskPhone(this.phone.replace(/\D/g, '') + key);
                this.$wire.$set('phone', this.phone, false);
            } else if (/\d/.test(key)) {
                const raw = this.cpf.replace(/\D/g, '');
                if (raw.length >= 11) return;
                this.cpf = this.maskCpf(raw + key);
                this.$wire.$set('cpf', this.cpf, false);
                // CPF completo: o teclado segue para o telefone.
                if (raw.length === 10 && this.hasPhone) this.focus = 'phone';
            }
        },

        space() { if (this.focus === 'name' && this.name !== '' && !this.name.endsWith(' ')) { this.name += ' '; this.$wire.$set('name', this.name, false); } },

        back() {
            if (this.focus === 'name') {
                this.name = this.name.slice(0, -1);
                this.$wire.$set('name', this.name, false);
            } else if (this.focus === 'phone') {
                this.phone = this.maskPhone(this.phone.replace(/\D/g, '').slice(0, -1));
                this.$wire.$set('phone', this.phone, false);
            } else {
                this.cpf = this.maskCpf(this.cpf.replace(/\D/g, '').slice(0, -1));
                this.$wire.$set('cpf', this.cpf, false);
            }
        },

        // OK: do nome vai ao CPF; no último campo não faz nada (o botão do rodapé segue).
        ok() { if (this.focus === 'name') this.focus = this.hasCpf ? 'cpf' : (this.hasPhone ? 'phone' : 'name'); },
    }));

    // Teclado virtual: modos numeric/alpha, máscara de CPF; o Android nunca abre o teclado do sistema.
    window.Alpine.data('kioskKeyboard', (field, mode, initial = '') => ({
        value: initial,
        mode,
        field,
        rows: {
            alpha: [['q','w','e','r','t','y','u','i','o','p'], ['a','s','d','f','g','h','j','k','l'], ['z','x','c','v','b','n','m']],
            numeric: [['1','2','3'], ['4','5','6'], ['7','8','9'], ['0']],
            pin: [['1','2','3'], ['4','5','6'], ['7','8','9'], ['0']],
        },

        press(key) {
            const max = this.mode === 'pin' ? 6 : (this.mode === 'numeric' ? 11 : 40);
            const raw = this.mode === 'numeric' ? this.value.replace(/\D/g, '') : this.value;
            if (raw.length >= max) return;
            this.value = this.format(raw + key);
            this.sync();
        },

        space() { if (this.mode === 'alpha' && !this.value.endsWith(' ')) { this.value += ' '; this.sync(); } },
        back() {
            const raw = this.mode === 'numeric' ? this.value.replace(/\D/g, '') : this.value;
            this.value = this.format(raw.slice(0, -1));
            this.sync();
        },

        format(raw) {
            if (this.mode === 'pin') return raw.replace(/\D/g, '');
            if (this.mode !== 'numeric') {
                // Primeira letra de cada palavra em maiúscula.
                return raw.replace(/(^|\s)(\p{L})/gu, (m, a, b) => a + b.toUpperCase());
            }
            return raw
                .replace(/(\d{3})(\d)/, '$1.$2')
                .replace(/(\d{3})(\d)/, '$1.$2')
                .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
        },

        sync() { this.$wire.$set(this.field, this.value, false); },
    }));
};

// Módulo deferido: Alpine pode já existir (Livewire) ou ainda iniciar depois.
if (window.Alpine) { registerKiosk(); } else { document.addEventListener('alpine:init', registerKiosk); }

/**
 * Erros do Livewire no totem: o padrão do Livewire abre um confirm() nativo (sessão vencida) ou um modal com HTML
 * de erro, que um cliente em pé não sabe fechar. Aqui vira um aviso na tela e o totem recarrega sozinho: o carrinho
 * e o passo vivem no servidor (KioskSessionStore), então a recarga retoma de onde parou. Falha de rede só avisa e
 * some no próximo sucesso; sem rede por 20 s recarrega (o service worker mostra a tela de "sem conexão").
 */
const registerSystemMessages = () => {
    let box = null;
    let failedAt = 0;
    let restarting = false;

    const show = (text) => {
        if (!box) {
            box = document.createElement('div');
            box.className = 'k-sysmsg';
            box.setAttribute('role', 'alert');
            document.body.appendChild(box);
        }
        box.textContent = text;
        box.hidden = false;
    };
    const hide = () => { failedAt = 0; if (box) box.hidden = true; };

    // Se o erro for permanente (500 em loop), para depois de 3 recargas em 1 minuto e deixa o aviso na tela.
    const canRestart = () => {
        const now = Date.now();
        let log = [];
        try { log = JSON.parse(sessionStorage.getItem('k-restarts') || '[]').filter((t) => now - t < 60000); } catch (e) { /* storage indisponível */ }
        if (log.length >= 3) return false;
        try { sessionStorage.setItem('k-restarts', JSON.stringify([...log, now])); } catch (e) { /* storage indisponível */ }
        return true;
    };

    const restart = (text, to = null) => {
        if (restarting) return;
        show(text);
        if (!to && !canRestart()) return;
        restarting = true;
        setTimeout(() => (to ? window.location.assign(to) : window.location.reload()), 1500);
    };

    window.Livewire.interceptRequest(({ onSuccess, onFailure, onError }) => {
        onSuccess(() => hide());
        onFailure(() => {
            failedAt = failedAt || Date.now();
            show('Sem conexão. Tentando de novo…');
            if (Date.now() - failedAt > 20000) { restart('Sem conexão. Reiniciando o totem…'); }
        });
        onError(({ response, preventDefault }) => {
            preventDefault();
            if (response.status === 401) { restart('Totem desconectado. Procure um atendente.', '/totem/parear'); return; }
            restart(response.status === 419 ? 'Reiniciando o totem…' : 'Algo deu errado. Vamos retomar o seu pedido…');
        });
    });
};

if (window.Livewire) { registerSystemMessages(); } else { document.addEventListener('livewire:init', registerSystemMessages); }

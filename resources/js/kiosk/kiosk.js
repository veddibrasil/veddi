import QRCode from 'qrcode';

window.QRCode = QRCode;

/**
 * Totem: relógio de inatividade, contagem regressiva, QR do Pix e teclado virtual.
 * Nada aqui decide dinheiro: só interface. Sem hover, sem animação essencial.
 */
const registerKiosk = () => {
    // Passos em que a inatividade zera a sessão (espera de cartão/Pix tem relógio próprio).
    const IDLE_STEPS = ['consumption', 'menu', 'suggestions', 'review', 'identify', 'payment', 'failed', 'pix_expired', 'admin_pin', 'admin'];

    window.Alpine.data('kioskShell', (idleSeconds = 60) => ({
        idle: 0,
        warning: false,
        timer: null,

        init() {
            // Heartbeat a cada 60 s: o painel mostra online/offline e o alerta de totem sem sinal depende dele.
            const beat = () => fetch('/totem/api/heartbeat', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '' },
                body: JSON.stringify({ app_version: 'web', device_model: navigator.userAgent.slice(0, 60) }),
                credentials: 'same-origin',
            }).catch(() => {});
            beat();
            this.beatTimer = setInterval(beat, 60000);

            const touch = () => { this.idle = 0; this.warning = false; };
            ['pointerdown', 'touchstart', 'keydown'].forEach((e) => window.addEventListener(e, touch, { passive: true }));

            this.timer = setInterval(() => {
                if (!IDLE_STEPS.includes(this.$wire.step)) { this.idle = 0; this.warning = false; return; }
                this.idle += 1;
                this.warning = this.idle >= idleSeconds - 10;
                if (this.idle >= idleSeconds) { this.idle = 0; this.warning = false; this.$wire.resetSession(); }
            }, 1000);
        },

        remaining() { return Math.max(0, idleSeconds - this.idle); },
        keepGoing() { this.idle = 0; this.warning = false; },
        destroy() { clearInterval(this.timer); clearInterval(this.beatTimer); },
    }));

    // Toque longo (3 s) no logo da atração abre o menu administrativo (PIN validado no servidor).
    window.Alpine.data('kioskLongPress', (ms = 3000) => ({
        timer: null,
        down() { this.timer = setTimeout(() => this.$wire.openAdmin(), ms); },
        up() { clearTimeout(this.timer); },
    }));

    window.Alpine.data('kioskCountdown', (seconds, onEnd) => ({
        left: seconds,
        timer: null,

        init() {
            this.timer = setInterval(() => {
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
                window.QRCode.toCanvas(this.$refs.canvas, text, { width: 460, margin: 2, errorCorrectionLevel: 'M' });
            }
        },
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

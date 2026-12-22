import { createBarcodeWedge, looksLikeBarcode } from './barcode-wedge.js';

const MUTE_STORAGE_KEY = 'veddi_stock_scanner_muted';

// Instância ativa do componente Alpine de scanner na tela de estoque atual.
// Guard de ciclo de vida wire:navigate: um único listener global em window delega para a tela montada.
let activeStockScanner = null;
let stockScannerGlobalBound = false;
let audioCtx = null;

function isMutedStored() {
    try {
        return localStorage.getItem(MUTE_STORAGE_KEY) === '1';
    } catch {
        return false;
    }
}

function setMutedStored(muted) {
    try {
        localStorage.setItem(MUTE_STORAGE_KEY, muted ? '1' : '0');
    } catch {
        // Ignore storage restrictions
    }
}

export function playScannerBeep(type = 'ok', muted = false) {
    if (muted || typeof window === 'undefined') return;

    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    if (!AudioContextClass) return;

    try {
        if (!audioCtx) {
            audioCtx = new AudioContextClass();
        }
        if (audioCtx.state === 'suspended') {
            audioCtx.resume().catch(() => {});
        }

        const now = audioCtx.currentTime;

        const playTone = (freq, startOffset, durationSec, gainPeak = 0.14) => {
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.type = type === 'error' ? 'sawtooth' : 'sine';
            osc.frequency.setValueAtTime(freq, now + startOffset);
            gain.gain.setValueAtTime(0.0001, now + startOffset);
            gain.gain.exponentialRampToValueAtTime(gainPeak, now + startOffset + 0.01);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + startOffset + durationSec);
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.start(now + startOffset);
            osc.stop(now + startOffset + durationSec + 0.01);
        };

        if (type === 'ok') {
            playTone(880, 0, 0.08, 0.15);
        } else if (type === 'warn') {
            playTone(520, 0, 0.07, 0.12);
            playTone(440, 0.09, 0.09, 0.12);
        } else {
            playTone(220, 0, 0.16, 0.15);
        }
    } catch {
        // Silencioso em ambientes sem áudio
    }
}

export function triggerHaptic(type = 'ok') {
    if (typeof navigator === 'undefined' || typeof navigator.vibrate !== 'function') return;
    try {
        if (type === 'ok') {
            navigator.vibrate(40);
        } else {
            navigator.vibrate([60, 40, 60]);
        }
    } catch {
        // Ignore unsupported browsers
    }
}

function prefersReducedMotion() {
    return typeof window !== 'undefined'
        && typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function flashElement(selector) {
    if (!selector || typeof document === 'undefined') return;
    const el = document.querySelector(selector);
    if (!el) return;

    if (typeof el.scrollIntoView === 'function') {
        el.scrollIntoView({ block: 'nearest', behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
    }

    el.classList.add('bg-emerald-100/70', 'dark:bg-emerald-900/30', 'transition-colors', 'duration-200');
    setTimeout(() => {
        el.classList.remove('bg-emerald-100/70', 'dark:bg-emerald-900/30');
    }, 900);
}

const NUMERIC_BURST_MAX_GAP_MS = 50;
const numericInputState = new WeakMap();

function isNumericInput(el) {
    return Boolean(
        el &&
        el.tagName === 'INPUT' &&
        (el.type === 'number' || el.dataset.numericInput !== undefined),
    );
}

function bindStockScannerGlobalsOnce() {
    if (stockScannerGlobalBound || typeof window === 'undefined') return;
    stockScannerGlobalBound = true;

    window.addEventListener('focusin', (e) => {
        const target = e.target;
        if (!isNumericInput(target)) return;
        const val = String(target.value ?? '');
        target.dataset.prevValue = val;
        numericInputState.set(target, { prevValue: val, lastKeyTime: 0 });
    });

    window.addEventListener('keydown', (e) => {
        const instance = activeStockScanner;
        if (!instance || !instance._isMounted()) return;

        const target = e.target;
        const tag = target?.tagName;
        const isInput = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target?.isContentEditable;

        // Atalho de teclado na retaguarda: "/" foca scanner/busca; Alt+N abre novo registro.
        if (!isInput && !e.ctrlKey && !e.metaKey && !document.querySelector('dialog[open]')) {
            if (e.key === '/' && !e.altKey) {
                const input = instance.$el.querySelector('[data-barcode-input]');
                if (input) {
                    e.preventDefault();
                    input.focus();
                    input.select?.();
                    return;
                }
            }
            if (e.altKey && e.code === 'KeyN') {
                const newBtn = [...document.querySelectorAll('[data-stock-new-btn]')]
                    .find((el) => el.offsetParent !== null);
                if (newBtn) {
                    e.preventDefault();
                    newBtn.click();
                    return;
                }
            }
        }

        // Proteção contra bipagem acidental dentro de campo numérico (quantidade/custo).
        if (isNumericInput(target)) {
            const state = numericInputState.get(target) ?? {
                prevValue: String(target.dataset.prevValue ?? target.value ?? ''),
                lastKeyTime: 0,
            };

            if (e.key === 'Enter' && looksLikeBarcode(target.value)) {
                const prev = String(state.prevValue ?? '');
                let scanned = String(target.value).trim();
                if (prev !== '' && scanned.startsWith(prev)) {
                    const stripped = scanned.slice(prev.length).trim();
                    if (looksLikeBarcode(stripped)) {
                        scanned = stripped;
                    }
                }
                e.preventDefault();
                target.value = prev;
                state.lastKeyTime = 0;
                numericInputState.set(target, state);
                target.dispatchEvent(new Event('input', { bubbles: true }));
                instance.submitCode(scanned);
                return;
            }

            // Só atualiza prevValue durante digitação humana lenta (gap >= maxGapMs), nunca durante rajada HID.
            if (!e.repeat && !e.ctrlKey && !e.metaKey && !e.altKey && String(e.key ?? '').length === 1) {
                const now = Date.now();
                const gap = state.lastKeyTime > 0 ? now - state.lastKeyTime : Infinity;
                if (gap >= NUMERIC_BURST_MAX_GAP_MS && !looksLikeBarcode(target.value)) {
                    const currentVal = String(target.value ?? '');
                    state.prevValue = currentVal;
                    target.dataset.prevValue = currentVal;
                }
                state.lastKeyTime = now;
                numericInputState.set(target, state);
            }
        }

        // Se o foco está num input comum (inclusive o campo manual de código), não intercepta rajada global.
        if (isInput) return;

        const code = instance._wedge.handleKey(e);
        if (code) {
            e.preventDefault();
            instance.submitCode(code);
        }
    });

    // Evento vindo do Livewire com resultado do processamento do bip.
    window.addEventListener('stock-scan-feedback', (e) => {
        const instance = activeStockScanner;
        if (!instance) return;
        const detail = e.detail?.[0] ?? e.detail ?? {};
        instance.handleFeedback(detail);
    });

    // Evento vindo do modal de câmera (Fase B2).
    window.addEventListener('stock-camera-scanned', (e) => {
        const instance = activeStockScanner;
        if (!instance) return;
        const detail = e.detail?.[0] ?? e.detail ?? {};
        if (detail.code) {
            instance.submitCode(detail.code);
        }
    });
}

function stockScanner(config = {}) {
    return {
        method: config.method || 'handleBarcodeScan',
        continuousCamera: Boolean(config.continuousCamera ?? false),
        manualCode: '',
        muted: isMutedStored(),
        statusMessage: '',
        statusType: 'idle', // idle | ok | warn | error
        _wedge: null,

        init() {
            this._wedge = createBarcodeWedge({ maxGapMs: 50, minLength: 4, timeoutMs: 1000 });
            activeStockScanner = this;
            bindStockScannerGlobalsOnce();
        },

        destroy() {
            if (activeStockScanner === this) {
                activeStockScanner = null;
            }
            this._wedge?.reset();
        },

        _isMounted() {
            return Boolean(this.$el && document.body.contains(this.$el));
        },

        toggleMute() {
            this.muted = !this.muted;
            setMutedStored(this.muted);
            if (!this.muted) {
                playScannerBeep('ok', false);
            }
        },

        openCamera() {
            window.dispatchEvent(new CustomEvent('open-stock-camera', {
                detail: { continuous: this.continuousCamera },
            }));
        },

        submitManual() {
            const code = String(this.manualCode ?? '').trim();
            if (!code) return;
            this.manualCode = '';
            this.submitCode(code);
        },

        submitCode(code) {
            const clean = String(code ?? '').trim();
            if (!clean) return;

            // Se um input específico de código de barras dentro de um modal aberto estiver visível,
            // preenche diretamente o campo (ex.: cadastro de item).
            const modalBarcodeInput = document.querySelector('dialog[open] [data-modal-barcode-target]');
            if (modalBarcodeInput) {
                modalBarcodeInput.value = clean;
                modalBarcodeInput.dispatchEvent(new Event('input', { bubbles: true }));
                modalBarcodeInput.dispatchEvent(new CustomEvent('modal-barcode-filled', { bubbles: true, detail: { code: clean } }));
                playScannerBeep('ok', this.muted);
                triggerHaptic('ok');
                return;
            }

            if (this.$wire && typeof this.$wire[this.method] === 'function') {
                this.$wire[this.method](clean);
            }
        },

        handleFeedback(detail) {
            const status = detail.status || 'ok';
            this.statusType = status;
            this.statusMessage = detail.message || '';

            playScannerBeep(status, this.muted);
            triggerHaptic(status);

            if (detail.highlightSelector) {
                this.$nextTick(() => {
                    setTimeout(() => flashElement(detail.highlightSelector), 80);
                });
            }

            if (detail.focusSelector) {
                this.$nextTick(() => {
                    setTimeout(() => {
                        const input = document.querySelector(detail.focusSelector);
                        if (input) {
                            input.focus();
                            input.select?.();
                        }
                    }, 100);
                });
            }
        },
    };
}

function registerStockScanner() {
    if (window.Alpine) {
        window.Alpine.data('stockScanner', stockScanner);
    }
}

document.addEventListener('alpine:init', registerStockScanner);
registerStockScanner();

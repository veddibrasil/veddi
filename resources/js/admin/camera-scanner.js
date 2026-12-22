// Leitor de código de barras por câmera (Android + iOS Safari via barcode-detector/ponyfill + zxing-wasm).
// O import da biblioteca é dinâmico (code-splitting via Vite): só baixa WASM ao abrir o modal de câmera.

const SUPPORTED_FORMATS = [
    'ean_13',
    'ean_8',
    'upc_a',
    'upc_e',
    'itf',
    'code_128',
    'code_39',
    'qr_code',
];

const SCAN_INTERVAL_MS = 180;
const SAME_CODE_COOLDOWN_MS = 1500;

let activeCameraModal = null;
let cameraNavGuardBound = false;

function bindCameraNavigationGuardOnce() {
    if (cameraNavGuardBound || typeof document === 'undefined') return;
    cameraNavGuardBound = true;

    // Garante desligamento imediato do stream/LED ao trocar de tela via wire:navigate.
    document.addEventListener('livewire:navigating', () => {
        activeCameraModal?.close();
    });

    document.addEventListener('visibilitychange', () => {
        if (document.hidden && activeCameraModal?.isOpen) {
            activeCameraModal.close();
        }
    });
}

function cameraScannerModal() {
    return {
        isOpen: false,
        loading: false,
        continuous: false,
        errorMessage: '',
        torchSupported: false,
        torchOn: false,
        zoomSupported: false,
        zoomMin: 1,
        zoomMax: 1,
        zoomStep: 0.1,
        zoomValue: 1,
        scanCount: 0,
        lastFeedback: null,
        aimFlash: false,
        _stream: null,
        _videoTrack: null,
        _detector: null,
        _timer: null,
        _feedbackTimer: null,
        _flashTimer: null,
        _triggerEl: null,
        _detecting: false,
        _opening: false,
        _lastCode: '',
        _lastCodeAt: 0,

        init() {
            bindCameraNavigationGuardOnce();
            this._onFeedback = (e) => {
                if (!this.isOpen) return;
                const d = e?.detail ?? {};
                const payload = Array.isArray(d) ? (d[0] ?? {}) : d;
                if (!payload.message) return;
                this.lastFeedback = {
                    status: payload.status || 'ok',
                    message: String(payload.message),
                };
                this.aimFlash = true;
                clearTimeout(this._flashTimer);
                this._flashTimer = setTimeout(() => { this.aimFlash = false; }, 220);
                clearTimeout(this._feedbackTimer);
                this._feedbackTimer = setTimeout(() => { this.lastFeedback = null; }, 3500);
            };
            window.addEventListener('stock-scan-feedback', this._onFeedback);
        },

        destroy() {
            if (this._onFeedback) {
                window.removeEventListener('stock-scan-feedback', this._onFeedback);
            }
            clearTimeout(this._feedbackTimer);
            clearTimeout(this._flashTimer);
            this.stopStream();
            if (activeCameraModal === this) {
                activeCameraModal = null;
            }
        },

        hasOtherOpenDialog() {
            if (typeof document === 'undefined') return false;
            const self = this.$refs?.dialog;
            return [...document.querySelectorAll('dialog[open]')].some((d) => d !== self);
        },

        async open(detail = {}) {
            if (this.isOpen || this._opening) return;
            this._opening = true;

            this._triggerEl = typeof document !== 'undefined' && document.activeElement instanceof HTMLElement
                ? document.activeElement
                : null;
            this.continuous = Boolean(detail?.continuous ?? false);
            this.errorMessage = '';
            this.lastFeedback = null;
            this.aimFlash = false;
            this.scanCount = 0;
            this._lastCode = '';
            this._lastCodeAt = 0;
            this.isOpen = true;
            this.loading = true;
            activeCameraModal = this;

            const dialog = this.$refs?.dialog;
            if (dialog && typeof dialog.showModal === 'function' && !dialog.open) {
                dialog.showModal();
            }

            if (typeof window !== 'undefined' && !window.isSecureContext && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
                this.loading = false;
                this._opening = false;
                this.errorMessage = 'A câmera exige conexão segura (HTTPS). Continue usando leitor USB/Bluetooth ou digite o código manualmente.';
                return;
            }

            if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
                this.loading = false;
                this._opening = false;
                this.errorMessage = 'Este navegador não suporta acesso à câmera. Continue usando leitor USB/Bluetooth ou digite o código.';
                return;
            }

            try {
                const [{ BarcodeDetector, prepareZXingModule }, { default: wasmUrl }] = await Promise.all([
                    import('barcode-detector/ponyfill'),
                    import('zxing-wasm/reader/zxing_reader.wasm?url'),
                ]);
                prepareZXingModule({
                    overrides: {
                        locateFile: (path, prefix) => (path.endsWith('.wasm') ? wasmUrl : prefix + path),
                    },
                });
                this._detector = new BarcodeDetector({ formats: SUPPORTED_FORMATS });

                const stream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        facingMode: { ideal: 'environment' },
                        width: { ideal: 1280 },
                        height: { ideal: 720 },
                    },
                    audio: false,
                });

                // Modal pode ter sido fechado enquanto aguardava permissão.
                if (!this.isOpen) {
                    stream.getTracks().forEach((t) => t.stop());
                    return;
                }

                this.stopStream();
                this._stream = stream;
                this._videoTrack = stream.getVideoTracks()[0] ?? null;

                if (this._videoTrack && typeof this._videoTrack.getCapabilities === 'function') {
                    const caps = this._videoTrack.getCapabilities();
                    this.torchSupported = Boolean(caps?.torch);
                    if (caps?.zoom && typeof caps.zoom.min === 'number' && typeof caps.zoom.max === 'number' && caps.zoom.max > caps.zoom.min) {
                        this.zoomSupported = true;
                        this.zoomMin = caps.zoom.min;
                        this.zoomMax = caps.zoom.max;
                        this.zoomStep = caps.zoom.step || 0.1;
                        const settings = typeof this._videoTrack.getSettings === 'function' ? this._videoTrack.getSettings() : {};
                        this.zoomValue = typeof settings?.zoom === 'number' ? settings.zoom : caps.zoom.min;
                    }
                }

                const video = this.$refs.video;
                if (video) {
                    video.srcObject = stream;
                    await video.play();
                }

                if (!this.isOpen) {
                    this.stopStream();
                    return;
                }

                this.loading = false;
                this.startLoop();
            } catch (err) {
                this.loading = false;
                this.stopStream();
                const name = err?.name || '';
                if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
                    this.errorMessage = 'Permissão de câmera negada. Libere o acesso à câmera no navegador ou use o leitor USB/digitação.';
                } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
                    this.errorMessage = 'Nenhuma câmera encontrada neste dispositivo. Use o leitor USB/Bluetooth ou digite o código.';
                } else {
                    this.errorMessage = 'Não foi possível iniciar a câmera. Verifique as permissões e tente novamente.';
                }
            } finally {
                this._opening = false;
            }
        },

        startLoop() {
            this.stopLoop();
            this._timer = setInterval(() => this.tick(), SCAN_INTERVAL_MS);
        },

        stopLoop() {
            if (this._timer) {
                clearInterval(this._timer);
                this._timer = null;
            }
            this._detecting = false;
        },

        async tick() {
            if (!this.isOpen || this._detecting || !this._detector || this.hasOtherOpenDialog()) return;
            const video = this.$refs.video;
            if (!video || video.readyState < 2) return;

            this._detecting = true;
            try {
                const results = await this._detector.detect(video);
                if (Array.isArray(results) && results.length > 0) {
                    const raw = String(results[0]?.rawValue ?? '').trim();
                    if (raw) {
                        const now = Date.now();
                        if (raw === this._lastCode && (now - this._lastCodeAt) < SAME_CODE_COOLDOWN_MS) {
                            return;
                        }
                        this._lastCode = raw;
                        this._lastCodeAt = now;
                        this.scanCount += 1;

                        window.dispatchEvent(new CustomEvent('stock-camera-scanned', {
                            detail: { code: raw },
                        }));

                        if (!this.continuous) {
                            this.close();
                        }
                    }
                }
            } catch {
                // Frame isolado falhou; segue próximo ciclo
            } finally {
                this._detecting = false;
            }
        },

        async toggleTorch() {
            if (!this._videoTrack || !this.torchSupported) return;
            try {
                const next = !this.torchOn;
                await this._videoTrack.applyConstraints({
                    advanced: [{ torch: next }],
                });
                this.torchOn = next;
            } catch {
                this.torchSupported = false;
                this.torchOn = false;
            }
        },

        async setZoom(value) {
            if (!this._videoTrack || !this.zoomSupported) return;
            const numeric = Math.min(this.zoomMax, Math.max(this.zoomMin, Number(value) || this.zoomMin));
            try {
                await this._videoTrack.applyConstraints({
                    advanced: [{ zoom: numeric }],
                });
                this.zoomValue = numeric;
            } catch {
                this.zoomSupported = false;
            }
        },

        stopStream() {
            this.stopLoop();
            if (this._stream) {
                this._stream.getTracks().forEach((track) => {
                    try {
                        track.stop();
                    } catch {
                        // ignore
                    }
                });
                this._stream = null;
            }
            this._videoTrack = null;
            this.torchOn = false;
            this.torchSupported = false;
            this.zoomSupported = false;
            this.zoomValue = 1;

            const video = this.$refs?.video;
            if (video) {
                video.srcObject = null;
            }
        },

        close() {
            this.isOpen = false;
            this.loading = false;
            this.lastFeedback = null;
            this.aimFlash = false;
            this.stopStream();
            const dialog = this.$refs?.dialog;
            if (dialog && dialog.open && typeof dialog.close === 'function') {
                dialog.close();
            }
            if (activeCameraModal === this) {
                activeCameraModal = null;
            }
            if (this._triggerEl && typeof this._triggerEl.focus === 'function' && document.contains(this._triggerEl)) {
                requestAnimationFrame(() => this._triggerEl?.focus());
            }
            this._triggerEl = null;
        },
    };
}

function registerCameraScannerModal() {
    if (window.Alpine) {
        window.Alpine.data('cameraScannerModal', cameraScannerModal);
    }
}

document.addEventListener('alpine:init', registerCameraScannerModal);
registerCameraScannerModal();

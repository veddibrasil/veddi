// Engine puro de detecção de leitor USB/Bluetooth HID (keyboard-wedge).
// Sem dependência de DOM para ser testado diretamente com `npm run test:js`.

export function looksLikeBarcode(value) {
    return /^\d{7,}$/.test(String(value ?? '').trim());
}

/**
 * Cria um detector de rajada rápida de teclas (leitor de código de barras HID).
 *
 * @param {object} [options]
 * @param {number} [options.maxGapMs=50] Intervalo máximo entre teclas da mesma leitura
 * @param {number} [options.minLength=4] Tamanho mínimo para considerar um código válido
 * @param {number} [options.timeoutMs=1000] Limpa buffer incompleto após ociosidade
 * @param {string[]} [options.terminators=['Enter', 'Tab']] Teclas que encerram a leitura
 * @param {(code: string) => void} [options.onScan] Callback ao completar uma leitura
 * @param {() => number} [options.now] Relógio injetável para testes
 */
export function createBarcodeWedge({
    maxGapMs = 50,
    minLength = 4,
    timeoutMs = 1000,
    terminators = ['Enter', 'Tab'],
    onScan = null,
    now = () => Date.now(),
} = {}) {
    let buffer = '';
    let lastKeyTime = 0;
    let clearTimer = null;

    function reset() {
        buffer = '';
        lastKeyTime = 0;
        if (clearTimer) {
            clearTimeout(clearTimer);
            clearTimer = null;
        }
    }

    /**
     * Processa um evento de teclado simplificado ({ key, ctrlKey, metaKey, altKey, repeat }).
     * Retorna o código detectado quando o leitor fecha a rajada, ou null.
     */
    function handleKey(event) {
        if (!event || event.repeat || event.ctrlKey || event.metaKey || event.altKey) {
            return null;
        }

        const key = String(event.key ?? '');
        const timestamp = now();
        const prevKeyTime = lastKeyTime;
        const gap = prevKeyTime > 0 ? timestamp - prevKeyTime : 0;
        lastKeyTime = timestamp;

        if (terminators.includes(key)) {
            const candidate = buffer.trim();
            const isRecent = prevKeyTime > 0 && gap < maxGapMs;
            reset();
            if (isRecent && candidate.length >= minLength) {
                if (typeof onScan === 'function') {
                    onScan(candidate);
                }
                return candidate;
            }
            return null;
        }

        if (key.length === 1) {
            if (buffer.length === 0 || gap < maxGapMs) {
                buffer += key;
            } else {
                buffer = key;
            }

            if (clearTimer) {
                clearTimeout(clearTimer);
            }
            if (timeoutMs > 0) {
                clearTimer = setTimeout(() => {
                    buffer = '';
                    lastKeyTime = 0;
                    clearTimer = null;
                }, timeoutMs);
            }
        }

        return null;
    }

    return {
        handleKey,
        reset,
        getBuffer: () => buffer,
    };
}

// Mapa de teclado do PDV. Função pura (sem DOM) pra ser testada com `npm run test:js`.
// Alt usa `code` (tecla física): no macOS o `key` com Alt vira outro caractere.

const FUNCTION_KEYS = {
    F1: { type: 'help' },
    F2: { type: 'proceed' },
    F7: { type: 'method', value: 'cash' },
    F8: { type: 'method', value: 'pix' },
    F9: { type: 'method', value: 'credit_card' },
    F10: { type: 'confirm' },
};

const ALT_KEYS = {
    Digit1: { type: 'order-type', value: 'balcao' },
    Digit2: { type: 'order-type', value: 'entrega' },
    Digit3: { type: 'order-type', value: 'retirar' },
    KeyC: { type: 'field', value: 'customer' },
    KeyX: { type: 'field', value: 'discount' },
    KeyO: { type: 'field', value: 'notes' },
    KeyV: { type: 'toggle', value: 'split' },
    KeyN: { type: 'toggle', value: 'fiscal' },
};

export function resolvePdvShortcut({ key, code, altKey = false, ctrlKey = false, metaKey = false, shiftKey = false }) {
    // Ctrl/Cmd é do navegador; no Windows, AltGr chega como Ctrl+Alt e precisa digitar normal.
    if (ctrlKey || metaKey || shiftKey) return null;
    if (altKey) return ALT_KEYS[code] ?? null;

    return FUNCTION_KEYS[key] ?? null;
}

// Leitor de código de barras disparado com o foco no "Valor recebido" digitaria o EAN como dinheiro.
export function looksLikeBarcode(value) {
    return /^\d{7,}$/.test(String(value ?? '').trim());
}

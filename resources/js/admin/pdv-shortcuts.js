// Mapa de teclado do PDV. Função pura (sem DOM) pra ser testada com `npm run test:js`.
// Alt usa `code` (tecla física): no macOS o `key` com Alt vira outro caractere.
// A tecla de cada ação aparece no próprio botão (<x-pdv.kbd>) e na lista do F1
// (_shortcuts-help.blade.php): mudou aqui, mude lá.

const FUNCTION_KEYS = {
    F1: { type: 'help' },
    F2: { type: 'proceed' },
    F3: { type: 'method', value: 'staff' },
    F4: { type: 'card', value: 'debit' },
    F7: { type: 'method', value: 'cash' },
    F8: { type: 'method', value: 'pix' },
    F9: { type: 'card', value: 'credit' },
    F10: { type: 'confirm' },
};

const ALT_KEYS = {
    Digit1: { type: 'order-type', value: 'balcao' },
    Digit2: { type: 'order-type', value: 'entrega' },
    Digit3: { type: 'order-type', value: 'retirar' },
    Digit4: { type: 'split-equal', value: 4 },
    KeyC: { type: 'field', value: 'customer' },
    KeyX: { type: 'field', value: 'discount' },
    KeyO: { type: 'field', value: 'notes' },
    KeyV: { type: 'toggle', value: 'split' },
    KeyN: { type: 'toggle', value: 'fiscal' },
    KeyA: { type: 'toggle', value: 'schedule' },
    KeyS: { type: 'toggle', value: 'service-fee' },
    KeyT: { type: 'toggle', value: 'couvert' },
    KeyM: { type: 'cycle', value: 'channel' },
    KeyP: { type: 'cycle', value: 'settle' },
    Equal: { type: 'press', value: 'split-add' },
    KeyR: { type: 'press', value: 'split-fill' },
    // Dividindo: vai para o valor do próximo / do anterior pagamento (dá a volta).
    ArrowDown: { type: 'split-nav', value: 1 },
    ArrowUp: { type: 'split-nav', value: -1 },
    KeyL: { type: 'press', value: 'clear-cart', catalog: true },
    KeyQ: { type: 'press', value: 'checkout-all' },
    KeyI: { type: 'press', value: 'checkout-items' },
    KeyG: { type: 'press', value: 'checkout-value' },
    KeyE: { type: 'press', value: 'checkout-close' },
    Digit0: { type: 'press', value: 'checkout-table' },
    ArrowRight: { type: 'checkout-tab', value: 1 },
    ArrowLeft: { type: 'checkout-tab', value: -1 },
    KeyW: { type: 'field', value: 'current-amount' },
    KeyH: { type: 'field', value: 'cash-received' },
    KeyK: { type: 'press', value: 'terminal-cancel', awaiting: true },
    KeyB: { type: 'press', value: 'terminal-not-paid', awaiting: true },
    KeyJ: { type: 'press', value: 'terminal-wait', awaiting: true },
    KeyD: { type: 'press', value: 'terminal-review', awaiting: true },
};

const TAB_TABLES_ALT_KEYS = {
    Digit1: { type: 'table-filter', value: 'all' },
    Digit2: { type: 'table-filter', value: 'occupied' },
    Digit3: { type: 'table-filter', value: 'free' },
    Digit4: { type: 'table-filter', value: 'bill_requested' },
    KeyK: { type: 'focus-kiosk' },
    KeyD: { type: 'go-checkout-terminal' },
};

const TAB_CATALOG_ALT_KEYS = {
    Digit0: { type: 'select-category', value: 0 },
    Digit1: { type: 'select-category', value: 1 },
    Digit2: { type: 'select-category', value: 2 },
    Digit3: { type: 'select-category', value: 3 },
    Digit4: { type: 'select-category', value: 4 },
    Digit5: { type: 'select-category', value: 5 },
    Digit6: { type: 'select-category', value: 6 },
    Digit7: { type: 'select-category', value: 7 },
    Digit8: { type: 'select-category', value: 8 },
    Digit9: { type: 'select-category', value: 9 },
    KeyN: { type: 'press', value: 'new-tab-same-table' },
    KeyB: { type: 'press', value: 'request-bill' },
    KeyU: { type: 'press', value: 'transfer-merge' },
    KeyE: { type: 'press', value: 'receive-tab-part' },
    KeyO: { type: 'focus-tab-notes' },
    KeyC: { type: 'focus-tab-customer' },
    KeyD: { type: 'go-checkout-terminal' },
};

// Venda Direta fora do pagamento: mesmos atalhos do lançamento na comanda (categorias, busca,
// +/− no último item); Alt+M leva para Mesas/Comandas (nas mesas, Alt+D volta para cá).
// Alt+= / Alt+- abrem suprimento e sangria (os botões têm + e −); Alt+F vai ao fechamento.
// Só no catálogo: no pagamento Alt+= é "mais uma forma" da divisão.
const DIRECT_CATALOG_ALT_KEYS = {
    Digit0: { type: 'select-category', value: 0 },
    Digit1: { type: 'select-category', value: 1 },
    Digit2: { type: 'select-category', value: 2 },
    Digit3: { type: 'select-category', value: 3 },
    Digit4: { type: 'select-category', value: 4 },
    Digit5: { type: 'select-category', value: 5 },
    Digit6: { type: 'select-category', value: 6 },
    Digit7: { type: 'select-category', value: 7 },
    Digit8: { type: 'select-category', value: 8 },
    Digit9: { type: 'select-category', value: 9 },
    KeyM: { type: 'go-tabs-terminal' },
    Equal: { type: 'press', value: 'cash-supply' },
    Minus: { type: 'press', value: 'cash-withdrawal' },
    KeyF: { type: 'press', value: 'close-cash' },
};

export function resolvePdvShortcut({ key, code, altKey = false, ctrlKey = false, metaKey = false, shiftKey = false }) {
    // Ctrl/Cmd é do navegador; no Windows, AltGr chega como Ctrl+Alt e precisa digitar normal.
    if (ctrlKey || metaKey || shiftKey) return null;
    if (altKey) return ALT_KEYS[code] ?? null;

    return FUNCTION_KEYS[key] ?? null;
}

/**
 * Atalhos específicos das visões de Mesas/Comandas fora do checkout:
 * 'tables' (mapa), 'table-choice' (seletor 2+ comandas), 'tab-catalog' (lançamento), 'options' (overlay)
 * e 'direct-catalog' (catálogo da Venda Direta).
 */
export function resolveTabViewShortcut(
    view,
    { key, code, altKey = false, ctrlKey = false, metaKey = false, shiftKey = false, typing = false },
) {
    if (ctrlKey || metaKey || shiftKey) return null;

    if (view === 'options') {
        if (typing || altKey) return null;
        if (key === 'Enter') return { type: 'confirm-options' };
        if (/^[1-9]$/.test(String(key ?? ''))) return { type: 'pick-option', value: Number(key) };

        return null;
    }

    if (view === 'tables') {
        if (altKey) return TAB_TABLES_ALT_KEYS[code] ?? null;
        if (key === 'F1') return { type: 'help' };

        return null;
    }

    if (view === 'table-choice') {
        if (altKey) return null;
        if (key === 'F1') return { type: 'help' };
        if (key === 'F2') return { type: 'press', value: 'close-table-tabs' };
        if (typing) return null;
        if (/^[1-9]$/.test(String(key ?? ''))) return { type: 'pick-choice', value: Number(key) };
        if (key === 'n' || key === 'N') return { type: 'press', value: 'new-tab-for-table' };

        return null;
    }

    if (view === 'direct-catalog') {
        if (altKey) return DIRECT_CATALOG_ALT_KEYS[code] ?? null;
        if (! typing && (key === '+' || key === '=')) return { type: 'adjust-last-cart-item', value: 1 };
        if (! typing && key === '-') return { type: 'adjust-last-cart-item', value: -1 };

        return null;
    }

    if (view === 'tab-catalog') {
        if (altKey) return TAB_CATALOG_ALT_KEYS[code] ?? null;
        if (! typing && (key === '+' || key === '=')) return { type: 'adjust-last-item', value: 1 };
        if (! typing && key === '-') return { type: 'adjust-last-item', value: -1 };

        return null;
    }

    return null;
}

// Dividindo: índice do pagamento de destino. step = 1/-1 (Alt+↓/↑, dá a volta) ou 'next' (Enter, para no último).
// current = índice do pagamento atual (-1 = nenhum). Retorna -1 quando não há para onde ir.
export function nextSplitPartIndex(current, total, step) {
    if (total <= 0) return -1;

    if (step === 'next') {
        return current >= 0 && current + 1 < total ? current + 1 : -1;
    }

    if (current < 0) return step > 0 ? 0 : total - 1;

    return (((current + step) % total) + total) % total;
}

// Atalhos que também valem fora do checkout (no catálogo).
export function worksOutsideCheckout(shortcut) {
    return ['help', 'proceed', 'confirm'].includes(shortcut.type) || shortcut.catalog === true;
}

// Sintaxe rápida "3*coca" no campo de busca de produtos (qtd entre 1 e 99).
export function parseQuickQtySearch(raw) {
    const text = String(raw ?? '');
    const match = text.match(/^\s*(\d{1,2})\s*\*\s*(.*)$/);

    if (! match) {
        return { qty: 1, query: text };
    }

    const qty = Number.parseInt(match[1], 10);

    if (! Number.isFinite(qty) || qty < 1) {
        return { qty: 1, query: text };
    }

    return { qty: Math.min(99, qty), query: match[2] };
}

// Leitor de código de barras disparado com o foco no "Valor recebido" digitaria o EAN como dinheiro.
export function looksLikeBarcode(value) {
    return /^\d{7,}$/.test(String(value ?? '').trim());
}

import assert from 'node:assert/strict';
import test from 'node:test';
import {
    looksLikeBarcode,
    nextSplitPartIndex,
    parseQuickQtySearch,
    resolvePdvShortcut,
    resolveTabViewShortcut,
    worksOutsideCheckout,
} from '../../resources/js/admin/pdv-shortcuts.js';

test('teclas de função do checkout', () => {
    assert.deepEqual(resolvePdvShortcut({ key: 'F2' }), { type: 'proceed' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F7' }), { type: 'method', value: 'cash' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F8' }), { type: 'method', value: 'pix' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F9' }), { type: 'card', value: 'credit' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F4' }), { type: 'card', value: 'debit' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F3' }), { type: 'method', value: 'staff' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F10' }), { type: 'confirm' });
});

test('Alt usa a tecla física (no macOS o key vira outro caractere)', () => {
    assert.deepEqual(resolvePdvShortcut({ key: 'ç', code: 'KeyC', altKey: true }), { type: 'field', value: 'customer' });
    assert.deepEqual(resolvePdvShortcut({ key: '¡', code: 'Digit1', altKey: true }), { type: 'order-type', value: 'balcao' });
    assert.deepEqual(resolvePdvShortcut({ key: '¢', code: 'Digit4', altKey: true }), { type: 'split-equal', value: 4 });
});

test('Alt nas demais ações do checkout e do catálogo', () => {
    assert.deepEqual(resolvePdvShortcut({ key: 'µ', code: 'KeyM', altKey: true }), { type: 'cycle', value: 'channel' });
    assert.deepEqual(resolvePdvShortcut({ key: 'π', code: 'KeyP', altKey: true }), { type: 'cycle', value: 'settle' });
    assert.deepEqual(resolvePdvShortcut({ key: 'å', code: 'KeyA', altKey: true }), { type: 'toggle', value: 'schedule' });
    assert.deepEqual(resolvePdvShortcut({ key: '≠', code: 'Equal', altKey: true }), { type: 'press', value: 'split-add' });
    assert.deepEqual(resolvePdvShortcut({ key: '®', code: 'KeyR', altKey: true }), { type: 'press', value: 'split-fill' });
    assert.deepEqual(resolvePdvShortcut({ key: '¬', code: 'KeyL', altKey: true }), { type: 'press', value: 'clear-cart', catalog: true });
});

test('fora do checkout só valem ajuda, pagamento, confirmar e atalhos do catálogo', () => {
    assert.equal(worksOutsideCheckout(resolvePdvShortcut({ key: 'F2' })), true);
    assert.equal(worksOutsideCheckout(resolvePdvShortcut({ key: 'L', code: 'KeyL', altKey: true })), true);
    assert.equal(worksOutsideCheckout(resolvePdvShortcut({ key: 'F9' })), false);
    assert.equal(worksOutsideCheckout(resolvePdvShortcut({ key: 'V', code: 'KeyV', altKey: true })), false);
});

test('checkout unificado oferece modos fechamento escopo e foco sem capturar Ctrl ou AltGr', () => {
    for (const [code, type, value] of [
        ['KeyQ', 'press', 'checkout-all'], ['KeyI', 'press', 'checkout-items'],
        ['KeyG', 'press', 'checkout-value'], ['KeyE', 'press', 'checkout-close'],
        ['Digit0', 'press', 'checkout-table'], ['ArrowRight', 'checkout-tab', 1],
        ['ArrowLeft', 'checkout-tab', -1], ['KeyW', 'field', 'current-amount'],
        ['KeyH', 'field', 'cash-received'],
    ]) {
        const action = resolvePdvShortcut({ key: 'qualquer', code, altKey: true });
        assert.deepEqual(action, { type, value });
        assert.equal(worksOutsideCheckout(action), false);
        assert.equal(resolvePdvShortcut({ code, altKey: true, ctrlKey: true }), null);
        assert.equal(resolvePdvShortcut({ code, altKey: true, metaKey: true }), null);
    }
});

test('somente ações explícitas da maquininha são liberadas na espera', () => {
    for (const [code, value] of [['KeyK', 'terminal-cancel'], ['KeyB', 'terminal-not-paid'], ['KeyJ', 'terminal-wait'], ['KeyD', 'terminal-review']]) {
        const action = resolvePdvShortcut({ code, altKey: true });
        assert.deepEqual(action, { type: 'press', value, awaiting: true });
        assert.equal(worksOutsideCheckout(action), false);
    }
    assert.equal(resolvePdvShortcut({ key: 'F10' }).awaiting, undefined);
});

test('não sequestra atalhos do navegador, AltGr nem digitação', () => {
    assert.equal(resolvePdvShortcut({ key: 'F5' }), null);
    assert.equal(resolvePdvShortcut({ key: 'F4', altKey: true, code: 'F4' }), null);
    assert.equal(resolvePdvShortcut({ key: 'F10', shiftKey: true }), null);
    assert.equal(resolvePdvShortcut({ key: 'c', code: 'KeyC', altKey: true, ctrlKey: true }), null);
    assert.equal(resolvePdvShortcut({ key: 'c', code: 'KeyC', metaKey: true }), null);
    assert.equal(resolvePdvShortcut({ key: '5', code: 'Digit5' }), null);
});

test('código de barras no valor recebido é reconhecido', () => {
    assert.equal(looksLikeBarcode('7891000100103'), true);
    assert.equal(looksLikeBarcode('50'), false);
    assert.equal(looksLikeBarcode('1234.56'), false);
});

test('atalhos contextuais do mapa de mesas (tables)', () => {
    assert.deepEqual(resolveTabViewShortcut('tables', { key: '¡', code: 'Digit1', altKey: true }), { type: 'table-filter', value: 'all' });
    assert.deepEqual(resolveTabViewShortcut('tables', { key: '™', code: 'Digit2', altKey: true }), { type: 'table-filter', value: 'occupied' });
    assert.deepEqual(resolveTabViewShortcut('tables', { key: '£', code: 'Digit3', altKey: true }), { type: 'table-filter', value: 'free' });
    assert.deepEqual(resolveTabViewShortcut('tables', { key: '¢', code: 'Digit4', altKey: true }), { type: 'table-filter', value: 'bill_requested' });
    assert.deepEqual(resolveTabViewShortcut('tables', { key: '˚', code: 'KeyK', altKey: true }), { type: 'focus-kiosk' });
    assert.deepEqual(resolveTabViewShortcut('tables', { key: '∂', code: 'KeyD', altKey: true }), { type: 'go-checkout-terminal' });
    assert.deepEqual(resolveTabViewShortcut('tables', { key: 'F1' }), { type: 'help' });
});

test('atalhos da tela de escolha de múltiplas comandas (table-choice)', () => {
    assert.deepEqual(resolveTabViewShortcut('table-choice', { key: '1' }), { type: 'pick-choice', value: 1 });
    assert.deepEqual(resolveTabViewShortcut('table-choice', { key: '4' }), { type: 'pick-choice', value: 4 });
    assert.deepEqual(resolveTabViewShortcut('table-choice', { key: 'n' }), { type: 'press', value: 'new-tab-for-table' });
    assert.deepEqual(resolveTabViewShortcut('table-choice', { key: 'F2' }), { type: 'press', value: 'close-table-tabs' });
    assert.equal(resolveTabViewShortcut('table-choice', { key: '1', typing: true }), null);
});

test('atalhos do catálogo da comanda (tab-catalog) e opções (options)', () => {
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: 'º', code: 'Digit0', altKey: true }), { type: 'select-category', value: 0 });
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: '¡', code: 'Digit1', altKey: true }), { type: 'select-category', value: 1 });
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: '˜', code: 'KeyN', altKey: true }), { type: 'press', value: 'new-tab-same-table' });
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: '∫', code: 'KeyB', altKey: true }), { type: 'press', value: 'request-bill' });
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: '¨', code: 'KeyU', altKey: true }), { type: 'press', value: 'transfer-merge' });
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: 'ø', code: 'KeyO', altKey: true }), { type: 'focus-tab-notes' });
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: 'ç', code: 'KeyC', altKey: true }), { type: 'focus-tab-customer' });
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: '+' }), { type: 'adjust-last-item', value: 1 });
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: '-' }), { type: 'adjust-last-item', value: -1 });
    assert.equal(resolveTabViewShortcut('tab-catalog', { key: '+', typing: true }), null);

    assert.deepEqual(resolveTabViewShortcut('options', { key: '2' }), { type: 'pick-option', value: 2 });
    assert.deepEqual(resolveTabViewShortcut('options', { key: 'Enter' }), { type: 'confirm-options' });
    assert.equal(resolveTabViewShortcut('options', { key: 'Enter', typing: true }), null);
});

test('catálogo da Venda Direta (direct-catalog) usa os mesmos atalhos do lançamento na comanda', () => {
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: 'º', code: 'Digit0', altKey: true }), { type: 'select-category', value: 0 });
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: 'ª', code: 'Digit9', altKey: true }), { type: 'select-category', value: 9 });
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: 'µ', code: 'KeyM', altKey: true }), { type: 'go-tabs-terminal' });
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: '+' }), { type: 'adjust-last-cart-item', value: 1 });
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: '=' }), { type: 'adjust-last-cart-item', value: 1 });
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: '-' }), { type: 'adjust-last-cart-item', value: -1 });
    assert.equal(resolveTabViewShortcut('direct-catalog', { key: '-', typing: true }), null);
    assert.equal(resolveTabViewShortcut('direct-catalog', { key: '¬', code: 'KeyL', altKey: true }), null);
    assert.equal(resolveTabViewShortcut('direct-catalog', { key: 'F2' }), null);
});

test('Venda Direta: Alt+= suprimento, Alt+- sangria e Alt+F fechar caixa só no catálogo', () => {
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: '≠', code: 'Equal', altKey: true }), { type: 'press', value: 'cash-supply' });
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: '–', code: 'Minus', altKey: true }), { type: 'press', value: 'cash-withdrawal' });
    assert.deepEqual(resolveTabViewShortcut('direct-catalog', { key: 'ƒ', code: 'KeyF', altKey: true, typing: true }), { type: 'press', value: 'close-cash' });
    // No pagamento Alt+= continua sendo "mais uma forma" da divisão.
    assert.equal(resolveTabViewShortcut('payment', { key: '≠', code: 'Equal', altKey: true }), null);
    assert.deepEqual(resolvePdvShortcut({ key: '≠', code: 'Equal', altKey: true }), { type: 'press', value: 'split-add' });
    assert.equal(resolveTabViewShortcut('tab-catalog', { key: 'ƒ', code: 'KeyF', altKey: true }), null);
});

test('comanda: Alt+E recebe parte', () => {
    assert.deepEqual(resolveTabViewShortcut('tab-catalog', { key: '´', code: 'KeyE', altKey: true }), { type: 'press', value: 'receive-tab-part' });
});

test('parseQuickQtySearch interpreta multiplicador qtd*termo sem falso positivo', () => {
    assert.deepEqual(parseQuickQtySearch('3*coca'), { qty: 3, query: 'coca' });
    assert.deepEqual(parseQuickQtySearch(' 12 * cerveja '), { qty: 12, query: 'cerveja ' });
    assert.deepEqual(parseQuickQtySearch('2*'), { qty: 2, query: '' });
    assert.deepEqual(parseQuickQtySearch('coca'), { qty: 1, query: 'coca' });
    assert.deepEqual(parseQuickQtySearch('0*coca'), { qty: 1, query: '0*coca' });
    assert.deepEqual(parseQuickQtySearch('x-burguer'), { qty: 1, query: 'x-burguer' });
});

test('dividindo: Alt+↓ / Alt+↑ trocam de pagamento', () => {
    assert.deepEqual(resolvePdvShortcut({ key: 'ArrowDown', code: 'ArrowDown', altKey: true }), { type: 'split-nav', value: 1 });
    assert.deepEqual(resolvePdvShortcut({ key: 'ArrowUp', code: 'ArrowUp', altKey: true }), { type: 'split-nav', value: -1 });
    assert.equal(resolvePdvShortcut({ key: 'ArrowDown', code: 'ArrowDown' }), null);
    assert.equal(resolvePdvShortcut({ key: 'ArrowDown', code: 'ArrowDown', altKey: true, shiftKey: true }), null);
    assert.equal(worksOutsideCheckout(resolvePdvShortcut({ key: 'ArrowDown', code: 'ArrowDown', altKey: true })), false);
});

test('dividindo: destino da navegação entre pagamentos', () => {
    // Alt+↓ / Alt+↑ dão a volta.
    assert.equal(nextSplitPartIndex(0, 3, 1), 1);
    assert.equal(nextSplitPartIndex(2, 3, 1), 0);
    assert.equal(nextSplitPartIndex(0, 3, -1), 2);
    assert.equal(nextSplitPartIndex(1, 3, -1), 0);
    // Sem pagamento atual: ↓ vai ao primeiro, ↑ ao último.
    assert.equal(nextSplitPartIndex(-1, 3, 1), 0);
    assert.equal(nextSplitPartIndex(-1, 3, -1), 2);
    // Enter avança e para no último.
    assert.equal(nextSplitPartIndex(0, 2, 'next'), 1);
    assert.equal(nextSplitPartIndex(1, 2, 'next'), -1);
    assert.equal(nextSplitPartIndex(-1, 2, 'next'), -1);
    // Nada para navegar.
    assert.equal(nextSplitPartIndex(-1, 0, 1), -1);
    assert.equal(nextSplitPartIndex(0, 1, 1), 0);
});

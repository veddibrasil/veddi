import assert from 'node:assert/strict';
import test from 'node:test';
import { looksLikeBarcode, resolvePdvShortcut } from '../../resources/js/admin/pdv-shortcuts.js';

test('teclas de função do checkout', () => {
    assert.deepEqual(resolvePdvShortcut({ key: 'F2' }), { type: 'proceed' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F7' }), { type: 'method', value: 'cash' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F8' }), { type: 'method', value: 'pix' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F9' }), { type: 'method', value: 'credit_card' });
    assert.deepEqual(resolvePdvShortcut({ key: 'F10' }), { type: 'confirm' });
});

test('Alt usa a tecla física (no macOS o key vira outro caractere)', () => {
    assert.deepEqual(resolvePdvShortcut({ key: 'ç', code: 'KeyC', altKey: true }), { type: 'field', value: 'customer' });
    assert.deepEqual(resolvePdvShortcut({ key: '¡', code: 'Digit1', altKey: true }), { type: 'order-type', value: 'balcao' });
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

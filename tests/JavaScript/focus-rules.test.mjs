import test from 'node:test';
import assert from 'node:assert/strict';
import { cardNumberLength, errorKeys, isAddRow, isChildPath, isPageAction, isSameScreen, isUserAction, shouldAutoAdvance, shouldFocusErrors } from '../../resources/js/admin/focus-rules.js';

const action = (name, type) => ({ name, metadata: type ? { type } : {} });

test('ignora poll, model.live e ações internas', () => {
    assert.equal(isUserAction(action('save')), true);
    assert.equal(isUserAction(action('$set')), false);
    assert.equal(isUserAction(action('__dispatch')), false);
    assert.equal(isUserAction(action('refresh', 'poll')), false);
    assert.equal(isUserAction(action('$commit', 'model.live')), false);
});

test('foca erro novo ou reenvio, nunca erro antigo em outra ação', () => {
    assert.equal(shouldFocusErrors([action('save')], [], ['name']), true);
    assert.equal(shouldFocusErrors([action('save')], ['name'], ['name']), true);
    assert.equal(shouldFocusErrors([action('addHighlight')], ['name'], ['name']), true);
    assert.equal(shouldFocusErrors([action('removeRow')], ['name'], ['name']), false);
    assert.equal(shouldFocusErrors([action('save')], [], []), false);
    assert.equal(shouldFocusErrors([action('$set')], [], ['name']), false);
});

test('lê chaves de erro do snapshot', () => {
    assert.deepEqual(errorKeys({ memo: { errors: { name: ['x'] } } }), ['name']);
    assert.deepEqual(errorKeys(JSON.stringify({ memo: { errors: { name: ['x'] } } })), ['name']);
    assert.deepEqual(errorKeys({ memo: { errors: [] } }), []);
    assert.deepEqual(errorKeys({ memo: {} }), []);
});

test('só avança digitando, com cursor no fim e tamanho completo', () => {
    const base = { value: '87013-000', inputType: 'insertText', caretAtEnd: true, length: 8 };

    assert.equal(shouldAutoAdvance(base), true);
    assert.equal(shouldAutoAdvance({ ...base, value: '87013-00' }), false);
    assert.equal(shouldAutoAdvance({ ...base, caretAtEnd: false }), false);
    assert.equal(shouldAutoAdvance({ ...base, inputType: 'deleteContentBackward' }), false);
    assert.equal(cardNumberLength('3782 822463 10005'), 15);
    assert.equal(cardNumberLength('4111111111111111'), 16);
});

test('reconhece ações que acrescentam linhas', () => {
    assert.equal(isAddRow('addNeighborhood'), true);
    assert.equal(isAddRow('address'), false);
    assert.equal(isAddRow('save'), false);
});

test('redirect para a própria tela mantém a rolagem', () => {
    const here = 'https://veddi.test/admin/settings?tab=a';

    assert.equal(isSameScreen('https://veddi.test/admin/settings?tab=a', here), true);
    assert.equal(isSameScreen('/admin/settings?tab=a', here), true);
    assert.equal(isSameScreen('/admin/settings', here), false);
    assert.equal(isSameScreen('/admin/products', here), false);
});

test('tela filha de uma lista', () => {
    assert.equal(isChildPath('/admin/products/12/edit', '/admin/products'), true);
    assert.equal(isChildPath('/admin/products/create', '/admin/products'), true);
    assert.equal(isChildPath('/admin/orders/9', '/admin/orders'), true);
    assert.equal(isChildPath('/admin/products/12/recipe', '/admin/stock/coverage'), true);
    assert.equal(isChildPath('/admin/products/12/edit', '/admin/stock/products'), true);
    assert.equal(isChildPath('/admin/stock/items', '/admin/stock'), false);
    assert.equal(isChildPath('/admin/products', '/admin/products'), false);
    assert.equal(isPageAction('nextPage'), true);
    assert.equal(isPageAction('save'), false);
});

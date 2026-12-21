import test from 'node:test';
import assert from 'node:assert/strict';
import { createPrintGuard, guardMessage, REPRINT_GUARD_MS } from '../../resources/js/admin/print-guard.js';

const clock = () => {
    let t = 1000;

    return { now: () => t, advance: (ms) => { t += ms; } };
};

test('segundo clique durante o envio é ignorado', () => {
    const c = clock();
    const guard = createPrintGuard({ now: c.now });

    assert.equal(guard.tryStart('65311:cozinha'), 0);
    c.advance(20000);
    assert.equal(guard.tryStart('65311:cozinha'), Infinity);
});

test('clique 3 s depois do envio é ignorado; depois de 15 s imprime de novo', () => {
    const c = clock();
    const guard = createPrintGuard({ now: c.now });

    assert.equal(guard.tryStart('65311:cozinha'), 0);
    guard.finish('65311:cozinha');
    c.advance(3000);
    assert.equal(guard.tryStart('65311:cozinha'), REPRINT_GUARD_MS - 3000);
    c.advance(REPRINT_GUARD_MS - 3000);
    assert.equal(guard.tryStart('65311:cozinha'), 0);
});

test('outra estação ou outro pedido não são travados', () => {
    const guard = createPrintGuard({ now: clock().now });

    assert.equal(guard.tryStart('65311:cozinha'), 0);
    assert.equal(guard.tryStart('65311:geral'), 0);
    assert.equal(guard.tryStart('65312:cozinha'), 0);
});

test('falha libera tentar de novo na hora', () => {
    const guard = createPrintGuard({ now: clock().now });

    assert.equal(guard.tryStart('65311:geral'), 0);
    guard.release('65311:geral');
    assert.equal(guard.tryStart('65311:geral'), 0);
});

test('mensagem diz quanto falta', () => {
    assert.equal(guardMessage(Infinity), 'Este cupom já está sendo impresso. Aguarde.');
    assert.match(guardMessage(11200), /aguarde 12 s/);
});

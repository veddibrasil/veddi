import test from 'node:test';
import assert from 'node:assert/strict';
import qz from 'qz-tray';

async function setup(t) {
    const printer = await import(`../../resources/js/admin/pdv-printer.js?case=${encodeURIComponent(t.name)}`);
    let active = false;
    let closed;
    const stop = (notify = true) => {
        active = false;
        if (notify) closed();
    };
    t.mock.method(qz.websocket, 'isActive', () => active);
    t.mock.method(qz.websocket, 'setClosedCallbacks', (callback) => { closed = callback; });
    t.mock.method(qz.websocket, 'disconnect', async () => stop());
    const connect = t.mock.method(qz.websocket, 'connect', async () => { active = true; });
    const version = t.mock.method(qz.api, 'getVersion', async () => '2.2.6');
    const find = t.mock.method(qz.printers, 'find', async () => ['Caixa']);
    return { ...printer, stop, connect, version, find };
}

test('duas consultas simultâneas compartilham a conexão, inclusive após fechar o QZ', async (t) => {
    const pc = await setup(t);
    for (const notify of [true, false]) {
        assert.deepEqual(await Promise.all([pc.qzReady(), pc.qzReady()]), [true, true]);
        assert.deepEqual(await pc.listInstalledPrinters(), ['Caixa']);
        pc.stop(notify);
    }
    pc.find.mock.mockImplementation(async () => ['Bar']);
    assert.equal(await pc.qzReady(), true);
    assert.deepEqual(await pc.listInstalledPrinters(), ['Bar']);
    assert.equal(pc.connect.mock.callCount(), 3);
});

test('conexão travada libera a fila e respeita o intervalo até reconectar', async (t) => {
    const pc = await setup(t);
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    pc.connect.mock.mockImplementationOnce(() => new Promise(() => {}));
    const ready = pc.qzReady();
    await Promise.resolve();
    t.mock.timers.tick(20000);
    assert.equal(await ready, false);
    assert.equal(await pc.qzReady(), false);
    t.mock.timers.tick(5000);
    assert.equal(await pc.qzReady(), true);
    assert.equal(pc.connect.mock.callCount(), 2);
});

test('socket aberto sem resposta após suspensão é descartado antes da reserva', async (t) => {
    const pc = await setup(t);
    t.mock.timers.enable({ apis: ['setTimeout'] });
    assert.equal(await pc.qzReady(), true);
    pc.version.mock.mockImplementationOnce(() => new Promise(() => {}));
    const ready = pc.qzReady();
    await Promise.resolve();
    t.mock.timers.tick(5000);
    assert.equal(await ready, false);
    assert.equal(await pc.qzReady({ force: true }), true);
    assert.equal(pc.connect.mock.callCount(), 2);
});

test('QZ rejeita consulta no socket antigo e a nova conexão refaz a descoberta USB', async (t) => {
    const pc = await setup(t);
    assert.equal(await pc.qzReady(), true);
    await pc.listInstalledPrinters();
    pc.version.mock.mockImplementationOnce(async () => { throw new Error('Connection closed'); });
    assert.equal(await pc.qzReady(), false);
    assert.equal(await pc.qzReady({ force: true }), true);
    await pc.listInstalledPrinters();
    assert.equal(pc.find.mock.callCount(), 2);
    assert.equal(pc.connect.mock.callCount(), 2);
});

test('falha ao fechar socket de rede preserva o resultado do envio', async (t) => {
    const pc = await setup(t);
    t.mock.method(qz.socket, 'open', async () => {});
    const send = t.mock.method(qz.socket, 'sendData', async () => {});
    t.mock.method(qz.socket, 'close', async () => { throw new Error('socket fechado'); });
    const target = { connection_type: 'network', ip: '192.0.2.1', port: 9100 };
    await pc.sendToPrinter(target, 'YQ==');
    assert.equal(send.mock.callCount(), 1);
    send.mock.mockImplementationOnce(async () => { throw new Error('erro de envio'); });
    await assert.rejects(pc.sendToPrinter(target, 'YQ=='), /erro de envio/);
});

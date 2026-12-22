import test from 'node:test';
import assert from 'node:assert/strict';
import { createBarcodeWedge, looksLikeBarcode } from '../../resources/js/admin/barcode-wedge.js';

test('detecta leitura rapida de leitor USB HID terminada por Enter', () => {
    let now = 1000;
    const scanned = [];
    const wedge = createBarcodeWedge({
        maxGapMs: 50,
        minLength: 4,
        timeoutMs: 0,
        now: () => now,
        onScan: (code) => scanned.push(code),
    });

    for (const ch of '7894900011517') {
        now += 12;
        assert.equal(wedge.handleKey({ key: ch }), null);
    }
    now += 15;
    const result = wedge.handleKey({ key: 'Enter' });

    assert.equal(result, '7894900011517');
    assert.deepEqual(scanned, ['7894900011517']);
});

test('aceita Tab como terminador de leitura HID', () => {
    let now = 1000;
    const wedge = createBarcodeWedge({ maxGapMs: 50, minLength: 4, timeoutMs: 0, now: () => now });

    for (const ch of '78912345') {
        now += 10;
        wedge.handleKey({ key: ch });
    }
    now += 10;
    assert.equal(wedge.handleKey({ key: 'Tab' }), '78912345');
});

test('ignora digitacao humana lenta acima do maxGapMs', () => {
    let now = 1000;
    const wedge = createBarcodeWedge({ maxGapMs: 50, minLength: 4, timeoutMs: 0, now: () => now });

    for (const ch of '78949000') {
        now += 120;
        wedge.handleKey({ key: ch });
    }
    now += 120;
    assert.equal(wedge.handleKey({ key: 'Enter' }), null);
});

test('ignora sequencias menores que minLength e atalhos com modificadores', () => {
    let now = 1000;
    const wedge = createBarcodeWedge({ maxGapMs: 50, minLength: 4, timeoutMs: 0, now: () => now });

    for (const ch of '123') {
        now += 10;
        wedge.handleKey({ key: ch });
    }
    now += 10;
    assert.equal(wedge.handleKey({ key: 'Enter' }), null);

    // Teclas com Ctrl/Alt/Meta não entram no buffer
    assert.equal(wedge.handleKey({ key: 'a', ctrlKey: true }), null);
    assert.equal(wedge.getBuffer(), '');
});

test('looksLikeBarcode reconhece EAN/GTIN numerico com 7+ digitos', () => {
    assert.equal(looksLikeBarcode('7894900011517'), true);
    assert.equal(looksLikeBarcode('12345678'), true);
    assert.equal(looksLikeBarcode('12.50'), false);
    assert.equal(looksLikeBarcode('1234'), false);
});

test('ignora eventos repetidos (event.repeat) ao segurar tecla', () => {
    let now = 1000;
    const wedge = createBarcodeWedge({ maxGapMs: 50, minLength: 4, timeoutMs: 0, now: () => now });

    wedge.handleKey({ key: '7', repeat: false });
    for (let i = 0; i < 10; i++) {
        now += 15;
        assert.equal(wedge.handleKey({ key: '7', repeat: true }), null);
    }
    now += 15;
    assert.equal(wedge.getBuffer(), '7');
    assert.equal(wedge.handleKey({ key: 'Enter', repeat: false }), null);
});

test('descarta terminador tardio apos intervalo maior que maxGapMs', () => {
    let now = 1000;
    const scanned = [];
    const wedge = createBarcodeWedge({
        maxGapMs: 50,
        minLength: 4,
        timeoutMs: 0,
        now: () => now,
        onScan: (code) => scanned.push(code),
    });

    for (const ch of '7894900011517') {
        now += 10;
        wedge.handleKey({ key: ch });
    }
    // Pausa longa antes do Enter (usuário pressiona Enter manualmente depois)
    now += 200;
    assert.equal(wedge.handleKey({ key: 'Enter' }), null);
    assert.equal(wedge.getBuffer(), '');
    assert.deepEqual(scanned, []);
});

test('reset limpa o buffer e impede disparo no Enter seguinte', () => {
    let now = 1000;
    const wedge = createBarcodeWedge({ maxGapMs: 50, minLength: 4, timeoutMs: 0, now: () => now });

    for (const ch of '78949000') {
        now += 10;
        wedge.handleKey({ key: ch });
    }
    assert.equal(wedge.getBuffer(), '78949000');

    wedge.reset();
    assert.equal(wedge.getBuffer(), '');

    now += 10;
    assert.equal(wedge.handleKey({ key: 'Enter' }), null);
});

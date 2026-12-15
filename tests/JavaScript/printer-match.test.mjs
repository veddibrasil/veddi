import test from 'node:test';
import assert from 'node:assert/strict';
import { findInstalledPrinter, isPrinterNotInstalled, PrinterNotInstalledError } from '../../resources/js/admin/printer-match.js';

test('acha a impressora com o nome exato do sistema operacional', () => {
    assert.equal(findInstalledPrinter('Elgin i7 Plus', ['Elgin i7 Plus balcao', 'Elgin i7 Plus']), 'Elgin i7 Plus');
});

test('ignora espaco nas pontas e maiusculas, devolvendo o nome do sistema', () => {
    assert.equal(findInstalledPrinter('elgin i7 plus ', ['Microsoft Print to PDF', 'Elgin i7 Plus']), 'Elgin i7 Plus');
});

test('nunca usa impressora que so comeca com o nome pedido', () => {
    assert.equal(findInstalledPrinter('Elgin i7 Plus ', ['Elgin i7 Plus balcao', 'Microsoft Print to PDF']), null);
});

test('nunca usa impressora que so contem o nome pedido', () => {
    assert.equal(findInstalledPrinter('i7 Plus', ['Elgin i7 Plus']), null);
});

test('sem nome ou sem impressoras nao acha nada', () => {
    assert.equal(findInstalledPrinter('', ['Elgin i7 Plus']), null);
    assert.equal(findInstalledPrinter(null, ['Elgin i7 Plus']), null);
    assert.equal(findInstalledPrinter('Elgin i7 Plus', null), null);
    assert.equal(findInstalledPrinter('Elgin i7 Plus', 'Elgin i7 Plus'), 'Elgin i7 Plus');
});

test('erro de impressora ausente e reconhecido', () => {
    const err = new PrinterNotInstalledError('Elgin i7 Plus');

    assert.ok(isPrinterNotInstalled(err));
    assert.equal(err.printerName, 'Elgin i7 Plus');
    assert.ok(!isPrinterNotInstalled(new Error('QZ Tray fechado')));
    assert.ok(!isPrinterNotInstalled(undefined));
});

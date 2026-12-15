// O QZ Tray, quando nao acha o nome exato, usa a primeira impressora cujo nome
// COMECA com (ou CONTEM) o texto pedido. Num computador sem a impressora da
// cozinha "Elgin i7 Plus", a via da cozinha caia na "Elgin i7 Plus balcao" — e
// como toda tela da filial imprime o pedido da comanda, saia nas duas. Por isso
// o nome so vale se existir igual (sem diferenca de espaco nas pontas e de
// maiusculas) neste computador.

export class PrinterNotInstalledError extends Error {
    constructor(name) {
        super(`Impressora "${name}" não está instalada neste computador`);
        this.name = 'PrinterNotInstalledError';
        this.code = 'printer-not-installed';
        this.printerName = name;
    }
}

export function isPrinterNotInstalled(err) {
    return err?.code === 'printer-not-installed';
}

const normalize = (name) => String(name ?? '').trim().toLowerCase();

/**
 * Nome exato da impressora como o sistema operacional conhece, ou null se ela
 * nao estiver instalada neste computador. Nunca devolve um "parecido".
 */
export function findInstalledPrinter(wanted, installed) {
    const target = normalize(wanted);

    if (target === '') {
        return null;
    }

    return [].concat(installed ?? []).find((name) => normalize(name) === target) ?? null;
}

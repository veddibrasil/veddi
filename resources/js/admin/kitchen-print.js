import { printStationReceipt, printClosingReport, printFiscalNote } from './pdv-printer.js';

// Botões de impressão da fila de cozinha/bar e do pedido. A impressão automática (pedido
// aceito, comanda enviada) sai pela fila de impressão da filial (print-agent.js).
const registerStationPrintListener = () => {
    Alpine.data('stationPrintListener', () => ({
        printStation(orderId, station, fallbackUrl) {
            printStationReceipt(orderId, station, fallbackUrl);
        },
        printClosing(query, fallbackUrl) {
            printClosingReport(query, fallbackUrl);
        },
    }));

    // Botão "Imprimir" da nota fiscal — fica no próprio link, então serve em qualquer tela
    // (pedido, notas fiscais, controle de notas) sem depender do stationPrintListener.
    Alpine.data('fiscalNotePrinter', () => ({
        printFiscalNote(orderId, model, pdfUrl) {
            printFiscalNote(orderId, model, pdfUrl);
        },
    }));
};

document.addEventListener('alpine:init', registerStationPrintListener, { once: true });

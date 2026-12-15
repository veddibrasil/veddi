import { listInstalledPrinters, qzReady } from './pdv-printer.js';
import { describePrinter, getLocalStations, toggleLocalStation } from './print-agent.js';

// Painel "Este computador" da tela de impressoras: mostra o que ESTE computador
// consegue imprimir (pelo QZ Tray) e deixa desligar uma estação aqui. A escolha fica
// neste navegador; o agente da fila (print-agent.js) respeita na próxima consulta.

const register = () => {
    window.Alpine.data('printerComputer', ({ branch, printers }) => ({
        status: 'checking',
        installed: [],
        printers: [],

        async init() {
            if (!(await qzReady())) {
                this.status = 'offline';

                return;
            }

            try {
                this.installed = await listInstalledPrinters(true);
            } catch {
                this.installed = [];
            }

            this.refresh();
            this.status = 'ready';
        },

        refresh() {
            const local = getLocalStations(window.localStorage, branch);
            this.printers = printers.map((printer) => describePrinter(printer, this.installed, local));
        },

        toggle(station, on) {
            toggleLocalStation(window.localStorage, branch, printers.map((p) => p.station), station, on);
            this.refresh();
        },
    }));
};

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', register, { once: true });
}

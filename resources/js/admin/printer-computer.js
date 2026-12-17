import { listInstalledPrinters, qzFailureReason, qzReady, sendToPrinter } from './pdv-printer.js';
import { describePrinter, getLocalStations, toggleLocalStation } from './print-agent.js';

// Painel "Este computador" da tela de impressoras: mostra o que ESTE computador
// consegue imprimir (pelo QZ Tray) e deixa desligar uma estação aqui. A escolha fica
// neste navegador; o agente da fila (print-agent.js) respeita na próxima consulta.
//
// O QZ Tray pode subir depois da página (ou esperar o "Allow" do operador), então
// enquanto estiver offline o painel tenta de novo sozinho e há botão para checar na hora.

const RETRY_MS = 5000;

const register = () => {
    window.Alpine.data('printerComputer', ({ branch, printers }) => ({
        status: 'checking',
        reason: null,
        installed: [],
        printers: [],
        timer: null,
        busy: false,

        init() {
            this.check();
        },

        destroy() {
            clearTimeout(this.timer);
            this.timer = null;
        },

        async check() {
            if (this.busy) {
                return;
            }

            this.busy = true;
            clearTimeout(this.timer);

            try {
                if (!(await qzReady({ force: true }))) {
                    this.status = 'offline';
                    this.reason = qzFailureReason();
                    this.timer = setTimeout(() => this.check(), RETRY_MS);

                    return;
                }

                try {
                    this.installed = await listInstalledPrinters(true);
                } catch (err) {
                    // QZ conectou mas não listou (ex.: assinatura recusada): não é "tudo ausente".
                    this.installed = [];
                    this.status = 'offline';
                    this.reason = 'O QZ Tray conectou, mas não listou as impressoras: ' + (err?.message ?? err);
                    this.timer = setTimeout(() => this.check(), RETRY_MS);

                    return;
                }

                this.reason = null;
                this.refresh();
                this.status = 'ready';
            } finally {
                this.busy = false;
            }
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

// Botão "Imprimir teste" de cada impressora: busca a página de teste de largura (régua de colunas)
// no servidor e a envia pelo QZ Tray deste computador.
const registerTestPrint = () => {
    window.Alpine.data('printerTestPrint', ({ url }) => ({
        state: 'idle',
        message: '',

        async print() {
            this.state = 'busy';
            this.message = '';

            try {
                if (!(await qzReady({ force: true }))) {
                    throw new Error(qzFailureReason() ?? 'QZ Tray indisponível neste computador.');
                }

                const res = await fetch(url, { headers: { Accept: 'application/json' } });

                if (!res.ok) {
                    throw new Error(`Não foi possível montar a página de teste (${res.status}).`);
                }

                const { printer, payload } = await res.json();
                await sendToPrinter(printer, payload);

                this.state = 'done';
                this.message = 'Teste enviado. Confira a régua no papel.';
            } catch (err) {
                this.state = 'error';
                this.message = String(err?.message ?? err);
            }
        },
    }));
};

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', register, { once: true });
    document.addEventListener('alpine:init', registerTestPrint, { once: true });
}

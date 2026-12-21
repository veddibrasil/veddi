import { listInstalledPrinters, qzFailureReason, qzReady, sendToPrinter } from './pdv-printer.js';
import { findInstalledPrinter } from './printer-match.js';
import { describePrinter, getLocalStations, saveStationChanges, toggleLocalStation } from './print-agent.js';

// Painel "Este computador" da tela de impressoras: mostra o que ESTE computador
// consegue imprimir (pelo QZ Tray) e deixa desligar uma estação aqui. A escolha fica
// neste navegador; o agente da fila (print-agent.js) respeita na próxima consulta.
//
// O QZ Tray pode subir depois da página (ou esperar o "Allow" do operador), então
// enquanto estiver offline o painel tenta de novo sozinho e há botão para checar na hora.

const RETRY_MS = 5000;

const register = () => {
    window.Alpine.data('printerDiscovery', () => ({
        busy: false,
        installed: [],
        message: '',
        async discover() {
            if (this.busy) return;
            this.busy = true;
            this.message = 'Procurando impressoras…';
            this.installed = [];
            try {
                if (!(await qzReady({ force: true }))) {
                    this.message = qzFailureReason() ?? 'Abra o QZ Tray e tente novamente.';
                    return;
                }
                this.installed = await listInstalledPrinters(true);
                this.message = this.installed.length ? '' : 'Nenhuma impressora encontrada. Confira o driver.';
            } catch {
                this.message = 'Não foi possível listar as impressoras. Confira a permissão no QZ Tray.';
            } finally {
                this.busy = false;
            }
        },
    }));

    const computer = ({ branch, printers }) => ({
        status: 'checking',
        active: true,
        checkedAt: '',
        reason: null,
        installed: [],
        printers: [],
        timer: null,
        busy: false,

        init() {
            this.check();
        },

        destroy() {
            this.active = false;
            clearTimeout(this.timer);
            this.timer = null;
        },

        async check() {
            if (!this.active || this.busy) {
                return;
            }

            this.busy = true;
            clearTimeout(this.timer);

            try {
                if (!(await qzReady({ force: true }))) {
                    this.status = 'offline';
                    this.reason = qzFailureReason();
                    if (this.active) this.timer = setTimeout(() => this.check(), RETRY_MS);

                    return;
                }

                try {
                    this.installed = await listInstalledPrinters(true);
                } catch (err) {
                    // QZ conectou mas não listou (ex.: assinatura recusada): não é "tudo ausente".
                    this.installed = [];
                    this.status = 'offline';
                    this.reason = 'O QZ Tray conectou, mas não listou as impressoras: ' + (err?.message ?? err);
                    if (this.active) this.timer = setTimeout(() => this.check(), RETRY_MS);

                    return;
                }

                this.reason = null;
                this.refresh();
                this.status = 'ready';
            } finally {
                this.checkedAt = new Date().toLocaleTimeString('pt-BR');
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
    });
    window.Alpine.data('printerComputer', computer);

    window.Alpine.data('printerPanel', (stations) => ({
        ...computer({}),
        branches: [],
        selectedBranch: null,
        loading: false,
        error: '',
        saved: false,
        init() { this.active = false; },
        refresh() {},
        async showPanel() {
            this.$refs.panel.showModal();
            this.active = true;
            this.saved = false;
            this.error = '';
            this.branches = [];
            this.status = 'checking';
            this.check();
            this.loading = true;
            try {
                const branches = await this.$wire.printerPanel();
                for (const branch of branches) {
                    const local = getLocalStations(window.localStorage, branch.id);
                    for (const printer of branch.printers) {
                        printer.original = local === null || local.includes(printer.station);
                        printer.enabled = printer.original;
                    }
                }
                this.selectedBranch = branches[0]?.id ?? null;
                this.branches = branches;
            } catch {
                this.error = 'Não foi possível carregar as estações. Feche e abra novamente.';
            } finally {
                this.loading = false;
            }
        },
        available(printer) {
            return this.status === 'ready' && (!printer.usb || !!findInstalledPrinter(printer.name, this.installed));
        },
        save() {
            try {
                for (const branch of this.branches) {
                    const changes = branch.printers.filter((p) => p.enabled !== p.original);
                    if (changes.length) {
                        saveStationChanges(window.localStorage, branch.id, stations,
                            Object.fromEntries(changes.map((p) => [p.station, p.enabled])));
                    }
                }
            } catch {
                this.error = 'Não foi possível salvar. Verifique o armazenamento deste navegador.';
                return;
            }
            window.dispatchEvent(new Event('print-stations-changed'));
            this.saved = true;
            this.$refs.panel.close();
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
                await sendToPrinter(printer, payload, { source: 'test', printerId: printer?.id ?? null });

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

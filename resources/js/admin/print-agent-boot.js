import { canPrintHere, isPrinterNotInstalled, listInstalledPrinters, qzReady, sendToPrinter } from './pdv-printer.js';
import { createPrintAgent, parseAgentConfig, resolveAgentId } from './print-agent.js';

// Liga o agente da fila de impressão nas telas que têm data-print-agent (PDV e fila da
// cozinha/bar). Roda uma vez por aba; a cada rodada relê a tela aberta, então trocar de
// página (wire:navigate) ou de filial no PDV já vale na próxima consulta.

const randomId = () => (crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

async function request(url, { method = 'GET', body } = {}) {
    const res = await fetch(url, {
        method,
        signal: AbortSignal.timeout(20000),
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: body ? JSON.stringify(body) : undefined,
    });

    return res;
}

let agentId = null;

// Tela aberta, pro controle das filas ("pdv", "orders/queue"...).
const currentPage = () => window.location.pathname.replace(/^\/admin\/?/, '').replace(/\/\d+.*$/, '').slice(0, 30) || 'admin';

const api = {
    async list(branch, stations, status = {}) {
        const query = new URLSearchParams({ branch: String(branch) });
        stations.forEach((station) => query.append('stations[]', station));
        // Quem é este computador: controle das filas na tela de impressoras.
        if (agentId) query.set('agent', agentId);
        query.set('page', currentPage());
        if (status.qz === true || status.qz === false) query.set('qz', status.qz ? '1' : '0');
        (status.printers ?? []).slice(0, 60).forEach((name) => query.append('printers[]', String(name).slice(0, 200)));
        const res = await request(`/admin/print-jobs?${query}`);

        if (!res.ok) {
            const err = new Error(`fila de impressão respondeu ${res.status}`);
            err.status = res.status;
            throw err;
        }

        return res.json();
    },
    async claim(id, agent) {
        const res = await request(`/admin/print-jobs/${id}/claim`, { method: 'POST', body: { agent } });

        return res.ok ? res.json() : null;
    },
    async complete(id, agent) {
        const res = await request(`/admin/print-jobs/${id}/complete`, { method: 'POST', body: { agent } });
        if (!res.ok || res.redirected) {
            throw Object.assign(new Error('Via enviada ao QZ, mas sem confirmação da fila.'), { status: res.status });
        }
    },
    async fail(id, agent, error, countAttempt) {
        await request(`/admin/print-jobs/${id}/fail`, { method: 'POST', body: { agent, error: error.slice(0, 1000), count_attempt: countAttempt } });
    },
};

function readConfig() {
    return parseAgentConfig(document.querySelector('[data-print-agent]')?.getAttribute('data-print-agent'));
}

let started = false;
const subscribed = new Set();

export function startPrintAgent() {
    if (started || typeof window === 'undefined') {
        return;
    }

    let storage;
    try {
        storage = window.localStorage;
        agentId = resolveAgentId(storage, randomId);
    } catch (err) {
        console.warn('[print-agent] armazenamento local bloqueado. Impressão automática suspensa.', err);
        return;
    }
    started = true;

    const agent = createPrintAgent({
        readConfig,
        api,
        printer: { ready: qzReady, installed: () => listInstalledPrinters(), canPrint: canPrintHere, print: sendToPrinter },
        storage,
        agentId,
        isNotHere: isPrinterNotInstalled,
        onError: (job, err) => {
            console.error('[print-agent] falha ao imprimir via', job.id, job.station, err);
            window.dispatchEvent(new CustomEvent('print-agent-error', { detail: { jobId: job.id, station: job.station, message: String(err?.message ?? err) } }));
        },
        log: (...args) => console.info('[print-agent]', ...args),
    });

    let timer = null;

    const schedule = (ms) => {
        clearTimeout(timer);
        timer = setTimeout(run, ms);
    };

    const subscribe = (cfg) => {
        if (!cfg || subscribed.has(cfg.company) || !window.Echo) {
            return;
        }

        window.Echo.private(`orders.${cfg.company}`).listen('.PrintJobQueued', (event) => {
            const current = readConfig();

            if (current?.branches.includes(event.branch_id)) {
                // Pequeno atraso aleatório: as telas não chegam todas juntas no servidor.
                schedule(Math.floor(Math.random() * 400));
            }
        });
        subscribed.add(cfg.company);
    };

    async function run() {
        const cfg = readConfig();
        try {
            subscribe(cfg);
        } catch (err) {
            console.warn('[print-agent] falha ao assinar canal', err);
        }

        try {
            if (cfg) {
                await agent.tick();
            }
        } catch (err) {
            console.warn('[print-agent] rodada falhou', err);
        } finally {
            schedule(agent.pollSeconds() * 1000);
        }
    }

    // Tela nova (wire:navigate) ou filial trocada no PDV: consulta na hora.
    document.addEventListener('livewire:navigated', () => schedule(300));
    window.addEventListener('print-stations-changed', () => schedule(0));
    window.addEventListener('online', () => schedule(300));
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) schedule(300);
    });
    schedule(1000);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', startPrintAgent, { once: true });
} else {
    startPrintAgent();
}

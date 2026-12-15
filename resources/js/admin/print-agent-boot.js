import { canPrintHere, isPrinterNotInstalled, qzReady, sendToPrinter } from './pdv-printer.js';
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

const api = {
    async list(branch, stations) {
        const query = new URLSearchParams({ branch: String(branch) });
        stations.forEach((station) => query.append('stations[]', station));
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
        await request(`/admin/print-jobs/${id}/complete`, { method: 'POST', body: { agent } });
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

    started = true;

    const agent = createPrintAgent({
        readConfig,
        api,
        printer: { ready: qzReady, canPrint: canPrintHere, print: sendToPrinter },
        storage: window.localStorage,
        agentId: resolveAgentId(window.localStorage, randomId),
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

        subscribed.add(cfg.company);
        window.Echo.private(`orders.${cfg.company}`).listen('.PrintJobQueued', (event) => {
            const current = readConfig();

            if (current?.branches.includes(event.branch_id)) {
                // Pequeno atraso aleatório: as telas não chegam todas juntas no servidor.
                schedule(Math.floor(Math.random() * 400));
            }
        });
    };

    async function run() {
        const cfg = readConfig();
        subscribe(cfg);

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
    schedule(1000);
}

document.addEventListener('DOMContentLoaded', startPrintAgent, { once: true });

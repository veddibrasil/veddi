// Agente da fila de impressão (sem QZ Tray nem DOM aqui: tudo injetado, pra testar em node).
//
// Cada via automática (venda do PDV, pedido aceito, comanda) é uma linha na fila da filial
// no servidor. Toda tela de PDV e fila da cozinha/bar aberta roda este agente: consulta a
// fila, e para cada via confere se ESTE computador tem a impressora da estação (USB pelo
// nome exato; rede, qualquer computador com QZ Tray alcança). Só então tenta pegar a via;
// o servidor deixa uma tela só pegar (UPDATE condicional), então a via sai uma vez.

import { findInstalledPrinter } from './printer-match.js';

export const AGENT_ID_KEY = 'veddi.print-agent-id';
export const LOCAL_STATIONS_KEY = 'veddi.print-stations';

const safeParse = (text, fallback) => {
    try {
        return JSON.parse(text) ?? fallback;
    } catch {
        return fallback;
    }
};

/** Id aleatório desta instalação do navegador, só pra amarrar "peguei" a "imprimi". */
export function resolveAgentId(storage, randomId) {
    let id = storage?.getItem(AGENT_ID_KEY);

    if (!id || !/^[A-Za-z0-9-]{8,64}$/.test(id)) {
        id = randomId();
        storage?.setItem(AGENT_ID_KEY, id);
    }

    return id;
}

/** Nome do trabalho na fila do Windows (spooler / evento 307), pra conferir envios na loja. */
export function printJobName(meta) {
    if (!meta?.source) {
        return null;
    }

    if (meta.source === 'queue' && meta.jobId) {
        return `Veddi via ${meta.jobId} ${meta.station ?? ''}`.trim();
    }

    return ['Veddi', meta.source, meta.orderId ? `pedido ${meta.orderId}` : null, meta.station].filter(Boolean).join(' ');
}

/**
 * Estações que este computador aceita imprimir na filial (tela de impressoras, "Este
 * computador"). null = todas as que ele conseguir imprimir (padrão).
 */
export function getLocalStations(storage, branchId) {
    const all = safeParse(storage?.getItem(LOCAL_STATIONS_KEY), {});
    const value = all?.[String(branchId)];

    return Array.isArray(value) ? value : null;
}

export function setLocalStations(storage, branchId, stations) {
    const all = safeParse(storage?.getItem(LOCAL_STATIONS_KEY), {});

    if (stations === null) {
        delete all[String(branchId)];
    } else {
        all[String(branchId)] = [...new Set(stations)];
    }

    storage?.setItem(LOCAL_STATIONS_KEY, JSON.stringify(all));
}

export function allowedStations(screenStations, localStations) {
    const screen = Array.isArray(screenStations) ? screenStations : [];

    return localStations === null ? screen : screen.filter((station) => localStations.includes(station));
}

/** Painel "Este computador": a impressora da estação está aqui? */
export function describePrinter(printer, installed, localStations) {
    const enabled = localStations === null || localStations.includes(printer.station);

    if (printer.connection_type === 'usb') {
        const found = findInstalledPrinter(printer.name, installed);

        return {
            ...printer,
            here: Boolean(found),
            enabled,
            hint: found
                ? `USB "${found}" instalada neste computador`
                : `USB "${printer.name}" não está neste computador (imprime em outro)`,
        };
    }

    return {
        ...printer,
        here: Boolean(printer.ip),
        enabled,
        hint: `Rede ${printer.ip} — qualquer computador com QZ Tray imprime`,
    };
}

// Só altera as estações editadas. Perfis diferentes podem usar o mesmo navegador.
export function saveStationChanges(storage, branchId, allStations, changes) {
    const next = new Set(getLocalStations(storage, branchId) ?? allStations);
    for (const [station, enabled] of Object.entries(changes)) {
        if (enabled) next.add(station);
        else next.delete(station);
    }
    setLocalStations(storage, branchId, allStations.every((s) => next.has(s)) ? null : [...next]);
}

export function toggleLocalStation(storage, branchId, allStations, station, on) {
    saveStationChanges(storage, branchId, allStations, { [station]: on });
}

/** Lê e valida o data-print-agent da tela; null quando a tela não imprime. */
export function parseAgentConfig(raw) {
    const cfg = typeof raw === 'string' ? safeParse(raw, null) : raw;

    if (!cfg || !Number.isInteger(cfg.company) || !Array.isArray(cfg.branches) || !Array.isArray(cfg.stations)) {
        return null;
    }

    const branches = cfg.branches.filter((id) => Number.isInteger(id) && id > 0);
    const stations = cfg.stations.filter((station) => typeof station === 'string' && station !== '');

    return branches.length && stations.length ? { company: cfg.company, branches, stations } : null;
}

/**
 * @param {object} deps
 * @param {() => object|null} deps.readConfig  config da tela aberta (parseAgentConfig)
 * @param {object} deps.api  list(branch, stations, status) -> {jobs, poll_seconds}; claim(id, agent) -> {printer, payload}|null; complete(id, agent); fail(id, agent, message, countAttempt)
 *   status = {qz: bool|null, printers: string[]|null}: o servidor guarda quem é este computador
 *   (controle das filas na tela de impressoras). Sem estações, a consulta só avisa que está vivo.
 * @param {object} deps.printer  ready() -> bool; installed?() -> string[]; canPrint(target) -> bool; print(target, payloadBase64, meta)
 *   meta = {source: 'queue', jobId, station}: vira o nome do trabalho no Windows e o registro de impressão
 * @param {(err) => boolean} deps.isNotHere  erro de "impressora não está neste computador"
 */
export function createPrintAgent({ readConfig, api, printer, storage, agentId, isNotHere = () => false, onError = () => {}, log = () => {} }) {
    let running = false;
    let rerun = false;
    let pollSeconds = 15;
    let waitingForPrinter = false;
    let forbiddenConfig = null;

    // QZ Tray e impressoras deste computador: uma vez por rodada, só se alguma estação imprime aqui.
    function qzStatus(round) {
        round.status ??= (async () => {
            let ok = false;
            try {
                ok = Boolean(await printer.ready());
            } catch {
                ok = false;
            }

            if (!ok) {
                return { qz: false, printers: null };
            }

            try {
                const installed = printer.installed ? await printer.installed() : null;

                return { qz: true, printers: Array.isArray(installed) ? installed.map(String) : null };
            } catch {
                return { qz: true, printers: null };
            }
        })();

        return round.status;
    }

    async function processBranch(branch, cfg, round) {
        const stations = allowedStations(cfg.stations, getLocalStations(storage, branch));
        const status = stations.length > 0 ? await qzStatus(round) : { qz: null, printers: null };

        // Sem estação aqui a consulta continua: o servidor vê o computador vivo (e sem vias).
        const list = await api.list(branch, stations, status);

        if (Number.isInteger(list?.poll_seconds) && list.poll_seconds > 0) {
            pollSeconds = list.poll_seconds;
        }

        const jobs = (list?.jobs ?? []).filter((job) => stations.includes(job.station));

        if (jobs.length === 0) {
            return 0;
        }

        if (!status.qz) {
            waitingForPrinter = true;
            return 0;
        }

        let printed = 0;

        for (const job of jobs) {
            // Impressora da estação não está neste computador: outra tela imprime.
            if (!(await printer.canPrint(job.printer))) {
                log('via ignorada: impressora não está neste computador', job.id, job.station);
                continue;
            }

            // A tela ou as preferências podem mudar durante a consulta ou entre duas vias.
            const current = readConfig();
            if (!current || current.company !== cfg.company || !current.branches.includes(branch)) {
                break;
            }
            if (!allowedStations(current.stations, getLocalStations(storage, branch)).includes(job.station)) {
                continue;
            }

            const claimed = await api.claim(job.id, agentId);

            if (!claimed) {
                log('via já pega por outra tela', job.id);
                continue;
            }

            try {
                await printer.print(claimed.printer, claimed.payload, { source: 'queue', jobId: job.id, station: job.station });
            } catch (err) {
                const notHere = isNotHere(err);
                await api.fail(job.id, agentId, String(err?.message ?? err ?? 'Falha ao imprimir'), !notHere).catch(() => {});

                if (!notHere) {
                    onError(job, err);
                }
                continue;
            }

            // O QZ já aceitou a via. Repetir somente a confirmação ao servidor.
            printed++;
            try {
                await api.complete(job.id, agentId);
            } catch (err) {
                if (err?.status && err.status < 500) {
                    onError(job, err);
                    continue;
                }
                await api.complete(job.id, agentId).catch((retryError) => onError(job, retryError));
            }
        }

        return printed;
    }

    async function runOnce() {
        waitingForPrinter = false;
        const cfg = readConfig();

        if (!cfg) {
            return 0;
        }

        const key = JSON.stringify(cfg);

        if (forbiddenConfig === key) {
            return 0;
        }

        let printed = 0;
        const round = {};

        for (const branch of cfg.branches) {
            try {
                printed += await processBranch(branch, cfg, round);
            } catch (err) {
                if (err?.status === 403) {
                    // Sem acesso à impressão nesta tela: para de consultar até a tela mudar.
                    forbiddenConfig = key;

                    return printed;
                }

                log('falha ao consultar a fila de impressão', err);
            }
        }

        return printed;
    }

    /** Roda uma rodada; chamada durante outra rodada agenda mais uma logo depois. */
    async function tick() {
        if (running) {
            rerun = true;

            return 0;
        }

        running = true;
        let printed = 0;

        try {
            do {
                rerun = false;
                printed += await runOnce();
            } while (rerun);
        } finally {
            running = false;
        }

        return printed;
    }

    return {
        tick,
        pollSeconds: () => waitingForPrinter ? Math.min(5, pollSeconds) : pollSeconds,
    };
}

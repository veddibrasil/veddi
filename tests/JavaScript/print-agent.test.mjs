import test from 'node:test';
import assert from 'node:assert/strict';
import {
    allowedStations,
    createPrintAgent,
    describePrinter,
    getLocalStations,
    parseAgentConfig,
    printJobName,
    resolveAgentId,
    saveStationChanges,
    setLocalStations,
    toggleLocalStation,
} from '../../resources/js/admin/print-agent.js';
import { findInstalledPrinter, PrinterNotInstalledError } from '../../resources/js/admin/printer-match.js';

const memoryStorage = () => {
    const data = new Map();

    return {
        getItem: (key) => (data.has(key) ? data.get(key) : null),
        setItem: (key, value) => data.set(key, String(value)),
    };
};

const KITCHEN_USB = { connection_type: 'usb', name: 'Elgin i7 Plus ', ip: null, port: 9100 };
const COUNTER_USB = { connection_type: 'usb', name: 'Elgin i7 Plus balcao', ip: null, port: 9100 };
const NETWORK = { connection_type: 'network', name: null, ip: '192.168.0.50', port: 9100 };

/** Servidor falso com a mesma regra do PrintQueue::claim: só uma aba pega cada via. */
function fakeServer(jobs) {
    const state = new Map(jobs.map((job) => [job.id, { ...job, status: 'pending', claimedBy: null, attempts: 0 }]));
    const calls = { list: 0, fail: [], status: [] };

    const api = {
        async list(branch, stations, status) {
            calls.list++;
            calls.status.push({ stations: [...stations], ...status });

            return {
                poll_seconds: 15,
                jobs: [...state.values()]
                    .filter((job) => job.branch === branch && job.status === 'pending' && stations.includes(job.station))
                    .map(({ id, station, printer }) => ({ id, station, printer })),
            };
        },
        async claim(id, agent) {
            const job = state.get(id);
            await Promise.resolve();

            if (job.status !== 'pending') {
                return null;
            }

            job.status = 'printing';
            job.claimedBy = agent;

            return { printer: job.printer, payload: `payload-${id}` };
        },
        async complete(id, agent) {
            const job = state.get(id);

            if (job.claimedBy === agent) {
                job.status = 'printed';
            }
        },
        async fail(id, agent, message, countAttempt) {
            const job = state.get(id);
            calls.fail.push({ id, message, countAttempt });
            job.status = 'pending';
            job.claimedBy = null;
            job.attempts += countAttempt ? 1 : 0;
        },
    };

    return { api, state, calls };
}

/** Computador falso: QZ Tray com a lista de impressoras instaladas nele. */
function fakeComputer(installed, { qz = true, failWith = null } = {}) {
    const printed = [];

    return {
        printed,
        printer: {
            ready: async () => qz,
            installed: async () => installed,
            canPrint: async (target) => (target.connection_type === 'usb' ? Boolean(findInstalledPrinter(target.name, installed)) : Boolean(target.ip)),
            print: async (target, payload, meta) => {
                if (failWith) {
                    throw failWith;
                }

                printed.push({ target, payload, meta });
            },
        },
    };
}

const screen = (stations = ['geral', 'cozinha', 'bar', 'entrega']) => () => ({ company: 5, branches: [6], stations });

test('duas telas na filial: a via da cozinha sai uma vez, só no computador da cozinha', async () => {
    const { api, state } = fakeServer([
        { id: 1, branch: 6, station: 'cozinha', printer: KITCHEN_USB },
        { id: 2, branch: 6, station: 'geral', printer: COUNTER_USB },
    ]);
    const kitchenPc = fakeComputer(['Elgin i7 Plus', 'Microsoft Print to PDF']);
    const counterPc = fakeComputer(['Elgin i7 Plus balcao']);

    const kitchen = createPrintAgent({ readConfig: screen(['cozinha']), api, printer: kitchenPc.printer, storage: memoryStorage(), agentId: 'kitchen-agent-1' });
    const counter = createPrintAgent({ readConfig: screen(), api, printer: counterPc.printer, storage: memoryStorage(), agentId: 'counter-agent-1' });

    await Promise.all([kitchen.tick(), counter.tick()]);

    assert.deepEqual(kitchenPc.printed.map((p) => p.payload), ['payload-1']);
    assert.deepEqual(counterPc.printed.map((p) => p.payload), ['payload-2']);
    // Via identificada no envio: nome do trabalho no spooler e registro de impressão.
    assert.deepEqual(kitchenPc.printed.map((p) => p.meta), [{ source: 'queue', jobId: 1, station: 'cozinha' }]);
    assert.deepEqual(counterPc.printed.map((p) => p.meta), [{ source: 'queue', jobId: 2, station: 'geral' }]);
    assert.deepEqual(kitchenPc.printed.map((p) => printJobName(p.meta)), ['Veddi via 1 cozinha']);
    assert.equal(state.get(1).status, 'printed');
    assert.equal(state.get(2).status, 'printed');
});

test('impressora de rede com duas telas abertas: sai uma vez só', async () => {
    const { api, state } = fakeServer([{ id: 7, branch: 6, station: 'cozinha', printer: NETWORK }]);
    const a = fakeComputer([]);
    const b = fakeComputer([]);

    await Promise.all([
        createPrintAgent({ readConfig: screen(), api, printer: a.printer, storage: memoryStorage(), agentId: 'agent-aaaa' }).tick(),
        createPrintAgent({ readConfig: screen(), api, printer: b.printer, storage: memoryStorage(), agentId: 'agent-bbbb' }).tick(),
    ]);

    assert.equal(a.printed.length + b.printed.length, 1);
    assert.equal(state.get(7).status, 'printed');
});

test('computador sem a impressora da estação nem tenta pegar a via', async () => {
    const { api, state } = fakeServer([{ id: 3, branch: 6, station: 'cozinha', printer: KITCHEN_USB }]);
    const counterPc = fakeComputer(['Elgin i7 Plus balcao']);
    let claims = 0;
    const countingApi = { ...api, claim: async (...args) => { claims++; return api.claim(...args); } };

    await createPrintAgent({ readConfig: screen(), api: countingApi, printer: counterPc.printer, storage: memoryStorage(), agentId: 'counter-agent' }).tick();

    assert.equal(claims, 0);
    assert.equal(counterPc.printed.length, 0);
    assert.equal(state.get(3).status, 'pending');
});

test('sem QZ Tray (celular do garçom) a tela não pega nada', async () => {
    const { api, state } = fakeServer([{ id: 4, branch: 6, station: 'cozinha', printer: NETWORK }]);
    const phone = fakeComputer([], { qz: false });

    await createPrintAgent({ readConfig: screen(), api, printer: phone.printer, storage: memoryStorage(), agentId: 'phone-agent' }).tick();

    assert.equal(state.get(4).status, 'pending');
});

test('falha da impressora devolve a via contando tentativa e avisa a tela', async () => {
    const { api, state, calls } = fakeServer([{ id: 5, branch: 6, station: 'geral', printer: NETWORK }]);
    const pc = fakeComputer([], { failWith: new Error('Impressora offline') });
    const errors = [];

    await createPrintAgent({ readConfig: screen(), api, printer: pc.printer, storage: memoryStorage(), agentId: 'agent-fail', onError: (job) => errors.push(job.id) }).tick();

    assert.deepEqual(calls.fail, [{ id: 5, message: 'Impressora offline', countAttempt: true }]);
    assert.deepEqual(errors, [5]);
    assert.equal(state.get(5).status, 'pending');
    assert.equal(state.get(5).attempts, 1);
});

test('impressora sumiu entre a consulta e a impressão: devolve sem gastar tentativa nem avisar', async () => {
    const { api, state, calls } = fakeServer([{ id: 6, branch: 6, station: 'cozinha', printer: NETWORK }]);
    const pc = fakeComputer([], { failWith: new PrinterNotInstalledError('Elgin') });
    const errors = [];

    await createPrintAgent({
        readConfig: screen(), api, printer: pc.printer, storage: memoryStorage(), agentId: 'agent-gone',
        isNotHere: (err) => err?.code === 'printer-not-installed', onError: (job) => errors.push(job.id),
    }).tick();

    assert.equal(calls.fail[0].countAttempt, false);
    assert.deepEqual(errors, []);
    assert.equal(state.get(6).attempts, 0);
});

test('estação desligada em "Este computador" não é consultada nem impressa aqui', async () => {
    const { api, state } = fakeServer([
        { id: 8, branch: 6, station: 'cozinha', printer: NETWORK },
        { id: 9, branch: 6, station: 'geral', printer: NETWORK },
    ]);
    const storage = memoryStorage();
    setLocalStations(storage, 6, ['geral']);
    const pc = fakeComputer([]);

    await createPrintAgent({ readConfig: screen(), api, printer: pc.printer, storage, agentId: 'agent-pref' }).tick();

    assert.deepEqual(pc.printed.map((p) => p.payload), ['payload-9']);
    assert.equal(state.get(8).status, 'pending');
});

test('tela sem acesso (403) para de consultar até a tela mudar', async () => {
    let lists = 0;
    let stations = ['geral'];
    const api = {
        list: async () => {
            lists++;
            const err = new Error('403');
            err.status = 403;
            throw err;
        },
    };
    const agent = createPrintAgent({ readConfig: () => ({ company: 5, branches: [6], stations }), api, printer: fakeComputer([]).printer, storage: memoryStorage(), agentId: 'agent-403' });

    await agent.tick();
    await agent.tick();
    assert.equal(lists, 1);

    stations = ['geral', 'cozinha'];
    await agent.tick();
    assert.equal(lists, 2);
});

test('tela sem data-print-agent não consulta a fila', async () => {
    let lists = 0;
    const agent = createPrintAgent({ readConfig: () => null, api: { list: async () => { lists++; return { jobs: [] }; } }, printer: fakeComputer([]).printer, storage: memoryStorage(), agentId: 'agent-none' });

    assert.equal(await agent.tick(), 0);
    assert.equal(lists, 0);
});

test('aviso durante uma rodada agenda outra logo depois, sem rodar duas ao mesmo tempo', async () => {
    let active = 0;
    let maxActive = 0;
    let lists = 0;
    const api = {
        list: async () => {
            lists++;
            active++;
            maxActive = Math.max(maxActive, active);
            await new Promise((resolve) => setTimeout(resolve, 5));
            active--;

            return { jobs: [] };
        },
    };
    const agent = createPrintAgent({ readConfig: screen(), api, printer: fakeComputer([]).printer, storage: memoryStorage(), agentId: 'agent-rerun' });

    await Promise.all([agent.tick(), agent.tick(), agent.tick()]);

    assert.equal(maxActive, 1);
    assert.equal(lists, 2);
});

test('config da tela é validada', () => {
    assert.deepEqual(parseAgentConfig('{"company":5,"branches":[6],"stations":["cozinha"]}'), { company: 5, branches: [6], stations: ['cozinha'] });
    assert.equal(parseAgentConfig(null), null);
    assert.equal(parseAgentConfig('nao-e-json'), null);
    assert.equal(parseAgentConfig('{"company":5,"branches":[],"stations":["cozinha"]}'), null);
    assert.equal(parseAgentConfig('{"company":"5","branches":[6],"stations":["cozinha"]}'), null);
});

test('id do agente é criado uma vez e reaproveitado', () => {
    const storage = memoryStorage();
    const first = resolveAgentId(storage, () => 'aaaaaaaa-1111');

    assert.equal(first, 'aaaaaaaa-1111');
    assert.equal(resolveAgentId(storage, () => 'outro-id-2222'), 'aaaaaaaa-1111');

    storage.setItem('veddi.print-agent-id', 'inválido!');
    assert.equal(resolveAgentId(storage, () => 'novo-id-3333'), 'novo-id-3333');
});

test('preferências por filial: padrão é tudo, desligar uma estação e religar volta ao padrão', () => {
    const storage = memoryStorage();
    const all = ['geral', 'cozinha'];

    assert.equal(getLocalStations(storage, 6), null);
    assert.deepEqual(allowedStations(all, null), all);

    toggleLocalStation(storage, 6, all, 'cozinha', false);
    assert.deepEqual(getLocalStations(storage, 6), ['geral']);
    assert.deepEqual(allowedStations(all, getLocalStations(storage, 6)), ['geral']);
    assert.equal(getLocalStations(storage, 7), null);

    toggleLocalStation(storage, 6, all, 'cozinha', true);
    assert.equal(getLocalStations(storage, 6), null);
});

test('painel "Este computador" diz onde cada impressora imprime', () => {
    const kitchen = describePrinter({ station: 'cozinha', label: 'Cozinha', ...KITCHEN_USB }, ['Elgin i7 Plus balcao'], null);
    const counter = describePrinter({ station: 'geral', label: 'Geral', ...COUNTER_USB }, ['Elgin i7 Plus balcao'], null);
    const network = describePrinter({ station: 'bar', label: 'Bar', ...NETWORK }, [], ['geral']);

    assert.equal(kitchen.here, false);
    assert.match(kitchen.hint, /não está neste computador/);
    assert.equal(counter.here, true);
    assert.match(counter.hint, /instalada neste computador/);
    assert.equal(network.here, true);
    assert.equal(network.enabled, false);
});

test('QZ inicia depois do navegador e a via pendente sai uma vez', async () => {
    const { api, state, calls } = fakeServer([{ id: 40, branch: 6, station: 'geral', printer: NETWORK }]);
    const pc = fakeComputer([], { qz: false });
    const agent = createPrintAgent({ readConfig: screen(), api, printer: pc.printer, storage: memoryStorage(), agentId: 'pc-restart' });

    await agent.tick();
    assert.equal(agent.pollSeconds(), 5);
    assert.equal(state.get(40).status, 'pending');
    pc.printer.ready = async () => true;
    await agent.tick();
    await agent.tick();
    assert.equal(agent.pollSeconds(), 15);
    assert.equal(pc.printed.length, 1);
    assert.deepEqual(calls.fail, []);
});

test('perda da resposta após envio repete só a confirmação', async () => {
    const { api, calls } = fakeServer([{ id: 41, branch: 6, station: 'geral', printer: NETWORK }]);
    const pc = fakeComputer([]);
    const complete = api.complete;
    let attempts = 0;
    api.complete = async (...args) => {
        if (++attempts === 1) throw new Error('offline');
        return complete(...args);
    };
    const agent = createPrintAgent({ readConfig: screen(), api, printer: pc.printer, storage: memoryStorage(), agentId: 'pc-restart' });

    await agent.tick();
    await agent.tick();
    assert.equal(attempts, 2);
    assert.equal(pc.printed.length, 1);
    assert.deepEqual(calls.fail, []);
});

test('salvar a cozinha não habilita o bar nem altera outra filial', () => {
    const storage = memoryStorage();
    const stations = ['geral', 'cozinha', 'bar', 'entrega'];
    setLocalStations(storage, 6, ['geral']);
    saveStationChanges(storage, 6, stations, { cozinha: true });
    assert.deepEqual(getLocalStations(storage, 6), ['geral', 'cozinha']);
    saveStationChanges(storage, 7, stations, { cozinha: false });
    assert.deepEqual(getLocalStations(storage, 7), ['geral', 'bar', 'entrega']);
    assert.deepEqual(getLocalStations(storage, 6), ['geral', 'cozinha']);
});

for (const change of ['estação desmarcada', 'troca de filial', 'saída da tela']) {
    test('revalida antes de reservar outra via após ' + change, async () => {
        const { api, state } = fakeServer([51, 52].map(id => ({ id, branch: 6, station: 'geral', printer: NETWORK })));
        const storage = memoryStorage();
        const pc = fakeComputer([]);
        let cfg = screen()();
        const print = pc.printer.print;
        pc.printer.print = async (...args) => {
            await print(...args);
            if (change === 'estação desmarcada') setLocalStations(storage, 6, []);
            if (change === 'troca de filial') cfg = { ...cfg, branches: [7] };
            if (change === 'saída da tela') cfg = null;
        };
        const agent = createPrintAgent({ readConfig: () => cfg, api, printer: pc.printer, storage, agentId: 'pc-changed' });
        assert.equal(await agent.tick(), 1);
        assert.equal(state.get(52).status, 'pending');
    });
}

test('consulta diz ao servidor quem é o computador; estação toda desligada só avisa que está vivo', async () => {
    const { api, calls } = fakeServer([{ id: 60, branch: 6, station: 'cozinha', printer: KITCHEN_USB }]);
    const storage = memoryStorage();
    const pc = fakeComputer(['Elgin i7 Plus']);
    let ready = 0;
    const baseReady = pc.printer.ready;
    pc.printer.ready = async () => { ready++; return baseReady(); };

    await createPrintAgent({ readConfig: screen(['cozinha']), api, printer: pc.printer, storage, agentId: 'pc-heartbeat' }).tick();
    assert.deepEqual(calls.status.at(-1), { stations: ['cozinha'], qz: true, printers: ['Elgin i7 Plus'] });
    assert.equal(ready, 1);

    setLocalStations(storage, 6, []);
    await createPrintAgent({ readConfig: screen(['cozinha']), api, printer: pc.printer, storage, agentId: 'pc-heartbeat' }).tick();
    assert.deepEqual(calls.status.at(-1), { stations: [], qz: null, printers: null });
    assert.equal(ready, 1);
});

test('QZ fechado: consulta segue, avisa qz=false e não pega via', async () => {
    const { api, state, calls } = fakeServer([{ id: 61, branch: 6, station: 'geral', printer: NETWORK }]);
    const pc = fakeComputer([], { qz: false });

    await createPrintAgent({ readConfig: screen(), api, printer: pc.printer, storage: memoryStorage(), agentId: 'pc-noqz' }).tick();

    assert.equal(calls.status.at(-1).qz, false);
    assert.equal(state.get(61).status, 'pending');
});

test('nome do trabalho no Windows por origem', () => {
    assert.equal(printJobName({ source: 'queue', jobId: 9, station: 'bar' }), 'Veddi via 9 bar');
    assert.equal(printJobName({ source: 'manual', orderId: 77, station: 'cozinha' }), 'Veddi manual pedido 77 cozinha');
    assert.equal(printJobName({ source: 'closing' }), 'Veddi closing');
    assert.equal(printJobName(null), null);
});

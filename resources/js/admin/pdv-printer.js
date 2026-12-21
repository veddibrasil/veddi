import qz from 'qz-tray';
import { findInstalledPrinter, isPrinterNotInstalled, PrinterNotInstalledError } from './printer-match.js';
import { printJobName, resolveAgentId } from './print-agent.js';
import { createPrintGuard, guardMessage } from './print-guard.js';

export { isPrinterNotInstalled };

// QZ Tray roda na maquina do caixa (nao no servidor) e fala direto com a
// impressora via socket raw na rede local. Sem isso, o Laravel remoto nao
// tem como alcancar o hardware fisico do caixa.
let qzConnection = null;
let closedCallbackRegistered = false;
// Impressoras instaladas neste computador (promise), lidas uma vez por conexao.
let installedPrinters = null;

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

// O terminal fica aberto por horas (turno de caixa) — se a sessao expirar nesse
// meio tempo, o fetch de /qz-certificate segue o redirect pro /login e devolve
// a PAGINA DE LOGIN em HTML com status 200 ("res.ok" fica true, entao o bug nao
// aparece como erro de rede). Sem essa checagem, esse HTML era repassado pro QZ
// Tray como se fosse o certificado, e o QZ Tray acusava "certificado invalido"
// — mascarando o problema real (sessao expirada) atras de um erro de PKI.
function isPemCertificate(text) {
    return typeof text === 'string' && text.includes('-----BEGIN CERTIFICATE-----');
}

// Mesmo risco do certificado: base64 nunca contem '<', entao uma pagina de
// login/erro em HTML fica facil de distinguir de uma assinatura de verdade.
function isBase64Signature(text) {
    return typeof text === 'string' && text.length > 0 && ! text.includes('<');
}

// Só para operações anteriores ao envio. Um timeout após o envio não prova
// que o papel não saiu e não deve disparar uma segunda impressão.
function withQzTimeout(operation, ms) {
    const connection = qzConnection;
    let timer;
    const timeout = new Promise((_, reject) => {
        timer = setTimeout(() => {
            reject(new Error('QZ Tray não respondeu a tempo.'));
            if (connection && connection === qzConnection) {
                resetConnection();
            }
        }, ms);
    });

    return Promise.race([operation, timeout]).finally(() => clearTimeout(timer));
}

function resetConnection() {
    qzConnection = null;
    installedPrinters = null;
    if (qz.websocket.isActive()) {
        qz.websocket.disconnect().catch(() => {});
    }
}

function connectQz() {
    console.log('[auto-print] connectQz: iniciando (qzConnection em cache?', !!qzConnection, '| websocket ativo?', qz.websocket.isActive(), ')');

    // Sem isso, qzConnection guarda a promise resolvida da PRIMEIRA conexao pra
    // sempre — se o QZ Tray fechar ou a rede cair depois, o cache continua
    // "verdadeiro" e o proximo print pula reconexao, batendo direto num socket
    // morto (erro "connection ... has not been established yet" dentro do
    // proprio qz.print). O closedCallback zera o cache quando o socket cai de
    // verdade, forcando reconexao no proximo print.
    if (!closedCallbackRegistered) {
        qz.websocket.setClosedCallbacks(() => {
            console.warn('[auto-print] QZ Tray: socket fechou, limpando cache de conexao');
            qzConnection = null;
            installedPrinters = null;
        });
        closedCallbackRegistered = true;
    }

    // Checa qzConnection (promise em andamento) antes de isActive(): o socket
    // fica em readyState CONNECTING logo apos criado, e isActive() considera
    // isso "ativo" tambem — se checarmos isActive() primeiro, uma segunda
    // impressao disparada em paralelo (varias estacoes) resolve na hora sem
    // esperar o handshake terminar, e connection.sendData ainda nao existe
    // nesse ponto (so e definido apos o "open" completar).
    if (qzConnection?.pending || (qzConnection && qz.websocket.isActive())) {
        return qzConnection.ready;
    }

    installedPrinters = null;
    console.log('[auto-print] connectQz: sem conexao ativa, abrindo websocket com QZ Tray...');

    qz.security.setCertificatePromise((resolve, reject) => {
        fetch('/admin/pdv/qz-certificate')
            .then((res) => (res.ok ? res.text() : Promise.reject(new Error('QZ Tray sem certificado configurado'))))
            .then((text) => {
                if (!isPemCertificate(text)) {
                    throw new Error('Sessao expirada — atualize a pagina para reconectar a impressora.');
                }

                return text;
            })
            .then(resolve)
            .catch((err) => {
                console.error('[auto-print] connectQz: falha ao buscar certificado', err);
                reject(err);
            });
    }, { rejectOnFailure: true });

    qz.security.setSignatureAlgorithm('SHA512');
    qz.security.setSignaturePromise((toSign) => (resolve, reject) => {
        fetch('/admin/pdv/qz-sign', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: new URLSearchParams({ request: toSign }),
        })
            .then((res) => (res.ok ? res.text() : Promise.reject(new Error('falha ao assinar requisicao QZ Tray'))))
            .then((text) => {
                if (!isBase64Signature(text)) {
                    throw new Error('Sessao expirada — atualize a pagina para reconectar a impressora.');
                }

                return text;
            })
            .then(resolve)
            .catch((err) => {
                console.error('[auto-print] connectQz: falha ao assinar requisicao', err);
                reject(err);
            });
    });

    const connection = { pending: true };
    qzConnection = connection;
    connection.ready = withQzTimeout(Promise.resolve().then(() => qz.websocket.connect()), 20000)
        .then(() => {
            if (connection !== qzConnection || !qz.websocket.isActive()) {
                throw new Error('QZ Tray desconectado durante a conexão.');
            }
            connection.pending = false;
        })
        .catch((err) => {
            if (connection === qzConnection) {
                resetConnection();
            }
            throw err;
        });

    return connection.ready;
}

export function listInstalledPrinters(refresh = false) {
    if (refresh || !installedPrinters) {
        installedPrinters = withQzTimeout(qz.printers.find(), 10000)
            .then((found) => [].concat(found ?? []))
            .catch((err) => {
                installedPrinters = null;
                throw err;
            });
    }

    return installedPrinters;
}

// Nome exato da impressora USB neste computador. Sem ela aqui, falha com
// PrinterNotInstalledError em vez de deixar o QZ Tray escolher uma "parecida"
// (ver printer-match.js). Impressora instalada com a tela aberta: relista uma vez.
async function resolveUsbPrinter(name) {
    const found = findInstalledPrinter(name, await listInstalledPrinters())
        ?? findInstalledPrinter(name, await listInstalledPrinters(true));

    if (!found) {
        throw new PrinterNotInstalledError(name);
    }

    return found;
}

// QZ Tray fechado/nao instalado (ex.: celular do garcom): nao tenta de novo a cada
// consulta da fila, so depois de um tempo. A tela de impressoras ("Este computador")
// passa force para checar na hora, sem esperar.
const QZ_RETRY_MS = 5000;
let qzUnavailableUntil = 0;
let qzLastError = null;

/** Motivo da ultima falha ao falar com o QZ Tray (texto para o operador), ou null. */
export function qzFailureReason() {
    const message = String(qzLastError?.message ?? qzLastError ?? '');

    if (message === '') {
        return null;
    }

    if (/sess[aã]o expirada/i.test(message)) {
        return 'Sessão expirada: atualize a página.';
    }

    if (/certificado|assinar|signature|certificate/i.test(message)) {
        return 'O QZ Tray recusou o certificado do sistema. Instale o certificado (override.crt) na estação e abra o QZ Tray de novo.';
    }

    if (/cancel|denied|negad/i.test(message)) {
        return 'O QZ Tray pediu permissão e ela foi negada. Reabra a tela e clique em Allow/Permitir.';
    }

    return 'Não consegui falar com o QZ Tray. Confira se ele está aberto (ícone na bandeja) e atualizado.';
}

export async function qzReady({ force = false } = {}) {
    if (!force && Date.now() < qzUnavailableUntil) {
        return false;
    }

    try {
        const reused = qzConnection?.pending === false ? qzConnection : null;
        await connectQz();
        // Após suspensão do PC, o socket pode parecer aberto sem responder.
        if (reused && reused === qzConnection) {
            try {
                await withQzTimeout(qz.api.getVersion(), 5000);
            } catch (err) {
                if (reused === qzConnection) resetConnection();
                throw err;
            }
        }
        qzUnavailableUntil = 0;
        qzLastError = null;

        return true;
    } catch (err) {
        qzUnavailableUntil = Date.now() + QZ_RETRY_MS;
        qzLastError = err;
        console.info('[print-agent] QZ Tray indisponivel neste computador; nova tentativa em ' + QZ_RETRY_MS / 1000 + 's', err?.message ?? err);

        return false;
    }
}

// Este computador consegue imprimir nessa impressora? USB: so com o nome exato instalado
// aqui. Rede: qualquer computador com QZ Tray alcanca o IP.
export async function canPrintHere(printer) {
    if (!printer) {
        return false;
    }

    if (printer.connection_type !== 'usb') {
        return Boolean(printer.ip);
    }

    try {
        return Boolean(findInstalledPrinter(printer.name, await listInstalledPrinters())
            ?? findInstalledPrinter(printer.name, await listInstalledPrinters(true)));
    } catch {
        return false;
    }
}

// Registro de impressão (tela de impressoras): todo envio ao QZ Tray, de qualquer origem,
// avisa o servidor com o computador (id do agente), a impressora e o resultado. Um papel a
// mais sempre deixa rastro de quem mandou. Nunca atrapalha a impressão.
function printAgentId() {
    try {
        return resolveAgentId(window.localStorage, () => (crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`));
    } catch {
        return null;
    }
}

function printerLabel(printer, resolvedName = null) {
    if (printer?.connection_type === 'usb') {
        return `USB ${resolvedName ?? printer.name ?? ''}`.trim();
    }

    return `Rede ${printer?.ip ?? ''}:${printer?.port ?? ''}`;
}

function reportPrint(meta, printer, label, outcome, err = null) {
    if (!meta?.source || typeof fetch !== 'function') {
        return;
    }

    try {
        const agent = printAgentId();

        if (!agent) {
            return;
        }

        fetch('/admin/print-logs', {
            method: 'POST',
            keepalive: true,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({
                agent,
                source: meta.source,
                outcome,
                print_job_id: meta.jobId ?? null,
                order_id: meta.orderId ?? null,
                printer_id: meta.printerId ?? printer?.id ?? null,
                branch_id: meta.branchId ?? null,
                station: meta.station ?? null,
                printer: label,
                error: err ? String(err?.message ?? err).slice(0, 1000) : null,
            }),
        }).catch(() => {});
    } catch {
        // registro é só diagnóstico
    }
}

// meta: {source, jobId?, orderId?, station?, printerId?, branchId?}. Vira o nome do trabalho
// no Windows e uma linha no registro de impressão (enviado ou falhou).
export async function sendToPrinter(printer, base64Payload, meta = null) {
    const info = meta && typeof meta === 'object' ? meta : null;
    let label = printerLabel(printer);

    try {
        await deliverToPrinter(printer, base64Payload, printJobName(info), (resolved) => {
            label = printerLabel(printer, resolved);
        });
    } catch (err) {
        reportPrint(info, printer, label, 'failed', err);
        throw err;
    }

    reportPrint(info, printer, label, 'sent');
}

async function deliverToPrinter(printer, base64Payload, jobName, onResolved) {
    console.log('[auto-print] sendToPrinter: iniciando', { connection_type: printer.connection_type, ip: printer.ip, port: printer.port, name: printer.name });

    await connectQz();

    if (printer.connection_type === 'usb') {
        const name = await resolveUsbPrinter(printer.name);
        onResolved(name);

        // Impressora USB instalada como impressora do SO (driver do fabricante) —
        // QZ Tray manda os mesmos bytes ESC/POS pelo nome da impressora, sem IP/porta.
        // forceRaw evita que o driver do Windows tente interpretar os bytes ESC/POS
        // como documento normal — sem isso o job "conclui" no QZ Tray mas nao sai
        // nada fisicamente na impressora.
        const config = qz.configs.create(name, jobName ? { forceRaw: true, jobName } : { forceRaw: true });

        console.log('[auto-print] sendToPrinter: enviando via USB pra', name);
        await qz.print(config, [{ type: 'raw', format: 'command', flavor: 'base64', data: base64Payload }]);
        console.log('[auto-print] sendToPrinter: qz.print concluido (USB)', name);

        return;
    }

    console.log('[auto-print] sendToPrinter: abrindo socket de rede', printer.ip, printer.port);
    await withQzTimeout(qz.socket.open(printer.ip, printer.port), 10000);

    try {
        console.log('[auto-print] sendToPrinter: enviando dados pro socket', printer.ip, printer.port);
        await qz.socket.sendData(printer.ip, printer.port, { data: base64Payload, type: 'BASE64' });
        console.log('[auto-print] sendToPrinter: dados enviados com sucesso', printer.ip, printer.port);
    } finally {
        try {
            await withQzTimeout(qz.socket.close(printer.ip, printer.port), 5000);
        } catch (err) {
            console.warn('[auto-print] falha ao fechar socket após envio', err);
        }
    }
}

async function fetchAndPrint(url, meta) {
    console.log('[auto-print] fetchAndPrint: buscando payload em', url);

    const res = await fetch(url, { headers: { Accept: 'application/json' } });

    if (!res.ok) {
        // 404 = filial nao tem impressora configurada pra essa estacao/nota —
        // config valida de quem nao quer auto-print, nao e erro.
        console.warn('[auto-print] fetchAndPrint: resposta não-ok, abortando sem imprimir', url, res.status);

        return;
    }

    const { printer, payload } = await res.json();
    console.log('[auto-print] fetchAndPrint: payload recebido, mandando pra impressora', url, { printer });
    await sendToPrinter(printer, payload, meta);
    console.log('[auto-print] fetchAndPrint: impressão concluída sem erro', url);
}

// Cupom e vias automaticas saem pela fila de impressao (print-agent.js). Daqui so
// sai a nota fiscal da venda desta tela e o que o operador manda imprimir.
export function autoPrintFiscalNote(orderId, onError) {
    fetchAndPrint(`/admin/pdv/print/fiscal-note/${orderId}`, { source: 'fiscal_auto', orderId }).catch((err) => {
        console.warn('[pdv-printer] falha ao imprimir nota fiscal', err);
        onError?.('fiscal-note', err);
    });
}

// Botao manual de "imprimir cupom" (fila de cozinha/bar/entrega e fechamento
// do dia): tenta imprimir sozinho na impressora pareada da estacao; se nao
// tiver impressora configurada (404) ou o QZ Tray falhar por qualquer motivo,
// cai pro comportamento antigo (abre a tela/PDF de impressao manual) em vez
// de deixar o operador sem cupom nenhum.
async function printOrFallback(url, fallbackUrl, fallback = () => window.open(fallbackUrl, '_blank'), meta = null) {
    let res;

    try {
        res = await fetch(url, { headers: { Accept: 'application/json' } });
    } catch (err) {
        console.warn('[print] falha de rede ao buscar payload, abrindo impressao manual', url, err);
        fallback();

        return false;
    }

    if (!res.ok) {
        console.warn('[print] sem impressora configurada, abrindo impressao manual', url, res.status);
        fallback();

        return false;
    }

    try {
        const { printer, payload } = await res.json();
        await sendToPrinter(printer, payload, meta);

        return true;
    } catch (err) {
        console.warn('[print] falha ao imprimir (QZ Tray fechado/offline?), abrindo impressao manual', url, err);
        fallback();

        return false;
    }
}

// Botão de imprimir clicado de novo no mesmo cupom (print-guard.js): ignora durante o envio
// e nos 15 s seguintes, avisando na tela. Falha ou impressão manual libera na hora.
const printGuard = createPrintGuard();

function showPrintNotice(message) {
    if (typeof document === 'undefined' || !document.body) {
        return;
    }

    document.getElementById('print-guard-notice')?.remove();
    const notice = document.createElement('div');
    notice.id = 'print-guard-notice';
    notice.setAttribute('role', 'status');
    notice.textContent = message;
    notice.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:9999;max-width:90vw;padding:10px 16px;border-radius:8px;background:#92400e;color:#fff;font-size:14px;box-shadow:0 4px 12px rgba(0,0,0,.2);';
    document.body.appendChild(notice);
    setTimeout(() => notice.remove(), 4000);
}

async function guardedPrint(key, run) {
    const wait = printGuard.tryStart(key);

    if (wait) {
        console.info('[print] clique repetido ignorado', key);
        showPrintNotice(guardMessage(wait));

        return;
    }

    let printed = false;

    try {
        printed = await run();
    } finally {
        if (printed) {
            printGuard.finish(key);
        } else {
            printGuard.release(key);
        }
    }
}

// Abre a caixa de impressao do navegador ja com o PDF, sem nova aba: o PDF vem
// como blob (mesma origem) num iframe invisivel e o print() sai sozinho. Se nao
// vier PDF (sessao expirada, nota indisponivel), abre a URL numa aba pra mostrar
// o motivo em vez de imprimir uma pagina de erro.
async function printPdfInBrowser(url) {
    try {
        const res = await fetch(url, { headers: { Accept: 'application/pdf' } });

        if (!res.ok || !(res.headers.get('content-type') || '').includes('pdf')) {
            throw new Error(`resposta sem PDF (${res.status})`);
        }

        const blobUrl = URL.createObjectURL(await res.blob());
        const frame = document.createElement('iframe');
        frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
        frame.onload = () => {
            try {
                frame.contentWindow.focus();
                frame.contentWindow.print();
            } catch (err) {
                // Navegador que nao imprime PDF de iframe (Safari): abre o PDF pronto pra imprimir.
                console.warn('[print] navegador recusou imprimir o PDF no iframe, abrindo em nova aba', err);
                window.open(blobUrl, '_blank');
            }
            // Alguns navegadores seguem lendo o PDF depois do print() — remove so bem depois.
            setTimeout(() => {
                frame.remove();
                URL.revokeObjectURL(blobUrl);
            }, 60000);
        };
        frame.src = blobUrl;
        document.body.appendChild(frame);
    } catch (err) {
        console.warn('[print] falha ao imprimir PDF pelo navegador, abrindo em nova aba', url, err);
        window.open(url, '_blank');
    }
}

export function printStationReceipt(orderId, station, fallbackUrl) {
    return guardedPrint(`receipt:${orderId}:${station}`, () => printOrFallback(`/admin/pdv/print/receipt/${orderId}/${station}`, fallbackUrl, undefined, { source: 'manual', orderId, station }));
}

export function printClosingReport(query, fallbackUrl) {
    return printOrFallback(`/admin/pdv/print/closing${query}`, fallbackUrl, undefined, { source: 'closing' });
}

// Botao "Imprimir" da nota (pedido, notas fiscais, controle de notas). NFC-e sai
// direto na termica da filial com o mesmo payload ESC/POS da impressao automatica
// do PDV (impressora marcada pra nota ou a do balcao); sem termica ou com o QZ Tray
// fora, abre a impressao do navegador com o DANFE em bobina. NF-e (A4) vai direto
// pra impressao do navegador com o PDF do DANFE.
export function printFiscalNote(orderId, model, pdfUrl) {
    if (model === '55') {
        return printPdfInBrowser(pdfUrl);
    }

    return guardedPrint(`fiscal:${orderId}`, () => printOrFallback(`/admin/pdv/print/fiscal-note/${orderId}?manual=1`, pdfUrl, () => printPdfInBrowser(pdfUrl), { source: 'fiscal_manual', orderId }));
}

// Assina o canal do pedido so ate a nota autorizar ou falhar (ou por no maximo
// 15min, pra nao acumular inscricoes indefinidamente num turno longo de caixa).
// Consulta o status imediatamente, mesmo sem WebSocket. Enquanto pendente, usa
// consultas com intervalo crescente; evento e consulta compartilham a mesma trava
// para imprimir uma unica vez, inclusive quando a autorizacao chega antes da assinatura.
// NF-e (modelo 55) nao sai na termica: so avisa que o DANFE esta no pedido.
export function listenForFiscalNoteAuthorization(orderId, { onPrintError, onFailed, onNfeAuthorized } = {}) {
    const channelName = 'order.' + orderId;
    const echo = window.Echo;
    let settled = false;
    let timeout = null;
    let pollTimeout = null;
    let attempts = 0;

    const finish = () => {
        if (settled) return;
        settled = true;
        clearTimeout(timeout);
        clearTimeout(pollTimeout);
        echo?.leave(channelName);
    };

    timeout = setTimeout(finish, 15 * 60 * 1000);

    const handleAuthorized = (model) => {
        if (settled) return;
        finish();

        if (model === '55') {
            onNfeAuthorized?.();
            return;
        }

        autoPrintFiscalNote(orderId, onPrintError);
    };

    const handleFailed = (reason) => {
        if (settled) return;
        finish();
        onFailed?.(reason);
    };

    if (echo) {
        const channel = echo.private(channelName);
        channel.listen('.FiscalNoteAuthorized', (event) => handleAuthorized(event.model));
        channel.listen('.FiscalNoteFailed', (event) => handleFailed(event.reason));
    }

    const queryStatus = () => {
        if (settled) return;
        fetch(`/admin/pdv/fiscal-note-status/${orderId}`, { headers: { Accept: 'application/json' } })
            .then((res) => (res.ok ? res.json() : null))
            .then((data) => {
                if (settled) return;
                if (data?.status === 'authorized') {
                    handleAuthorized(data.model);
                } else if (data?.status === 'rejected' || data?.status === 'error') {
                    handleFailed(data.reason);
                }
            })
            .catch((err) => console.warn('[pdv-printer] falha ao consultar status da nota fiscal', err))
            .finally(() => {
                if (!settled) {
                    const delay = [500, 1000, 2000, 5000, 10000][attempts++] ?? 15000;
                    pollTimeout = setTimeout(queryStatus, delay);
                }
            });
    };

    queryStatus();

    return finish;
}

/**
 * Impressora do próprio totem (printer_mode=device). O servidor manda o documento nos dois formatos e o
 * aparelho escolhe o caminho, guardado nele (menu administrativo):
 *   - "qz": QZ Tray na máquina do totem, como no PDV: ESC/POS na impressora escolhida, sem diálogo;
 *   - "usb": ESC/POS direto pela WebUSB (Chrome/Edge no Android, ChromeOS, Linux), sem diálogo;
 *   - "system": impressão do navegador. Só é silenciosa com o Chrome/Edge iniciado com --kiosk-printing e a
 *     térmica como impressora padrão (Windows).
 */
const KEY = 'veddi.kiosk.printer';
const QZ_NAME_KEY = 'veddi.kiosk.printer.qz';
const PRINTER_CLASS = 7;
const CHUNK = 4096;

const usbSupported = () => !!navigator.usb;
const mode = () => {
    const saved = localStorage.getItem(KEY);
    if (saved === 'qz' && localStorage.getItem(QZ_NAME_KEY)) return 'qz';

    return saved === 'usb' && usbSupported() ? 'usb' : 'system';
};

let qzLoading = null;

const csrfToken = () => document.querySelector('meta[name=csrf-token]')?.content ?? '';

// Resposta que não é a esperada (aparelho despareado, sessão vencida) nunca vai para o QZ como certificado.
const textFrom = async (response, valid) => {
    const text = response.ok ? await response.text() : '';
    if (!valid(text)) throw new Error('QZ Tray sem certificado ou assinatura');

    return text;
};

const connectQz = async () => {
    qzLoading ??= import('qz-tray').then(({ default: qz }) => {
        qz.security.setCertificatePromise((resolve, reject) => {
            fetch('/totem/api/qz-certificate', { credentials: 'same-origin' })
                .then((res) => textFrom(res, (text) => text.includes('-----BEGIN CERTIFICATE-----')))
                .then(resolve, reject);
        });
        qz.security.setSignatureAlgorithm('SHA512');
        qz.security.setSignaturePromise((toSign) => (resolve, reject) => {
            fetch('/totem/api/qz-sign', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': csrfToken() },
                body: new URLSearchParams({ request: toSign }),
            })
                .then((res) => textFrom(res, (text) => text !== '' && !text.includes('<')))
                .then(resolve, reject);
        });

        return qz;
    });

    const qz = await qzLoading;
    if (!qz.websocket.isActive()) await qz.websocket.connect();

    return qz;
};

const sendQz = async (base64) => {
    const qz = await connectQz();
    // forceRaw: o driver não pode tratar os bytes ESC/POS como documento (mesmo caso do PDV).
    const config = qz.configs.create(localStorage.getItem(QZ_NAME_KEY), { forceRaw: true });
    await qz.print(config, [{ type: 'raw', format: 'command', flavor: 'base64', data: base64 }]);
};

const send = ({ escpos, html }) => {
    const current = mode();
    if (current === 'qz') return sendQz(escpos);

    return current === 'usb' ? sendUsb(escpos) : sendSystem(html);
};

const pairedDevice = async () => (usbSupported() ? (await navigator.usb.getDevices())[0] ?? null : null);

// Interface de impressora (classe 7) ou, em térmicas que se declaram "vendor", a primeira com saída bulk.
const outEndpoint = (device) => {
    const found = [];
    for (const iface of device.configuration.interfaces) {
        const alt = iface.alternate;
        const endpoint = alt.endpoints.find((e) => e.direction === 'out' && e.type === 'bulk');
        if (endpoint) found.push({ number: iface.interfaceNumber, endpoint: endpoint.endpointNumber, printer: alt.interfaceClass === PRINTER_CLASS });
    }

    return found.find((f) => f.printer) ?? found[0] ?? null;
};

const sendUsb = async (base64) => {
    const device = await pairedDevice();
    if (!device) throw new Error('Nenhuma impressora USB pareada');

    const bytes = Uint8Array.from(atob(base64), (c) => c.charCodeAt(0));
    await device.open();
    try {
        if (!device.configuration) await device.selectConfiguration(1);
        const target = outEndpoint(device);
        if (!target) throw new Error('Impressora sem canal de saída');
        await device.claimInterface(target.number);
        try {
            for (let i = 0; i < bytes.length; i += CHUNK) {
                const result = await device.transferOut(target.endpoint, bytes.slice(i, i + CHUNK));
                if (result.status !== 'ok') throw new Error('Impressora recusou os dados');
            }
        } finally {
            await device.releaseInterface(target.number);
        }
    } finally {
        await device.close();
    }
};

// Iframe escondido: imprime só o documento, sem trocar a tela do cliente. O navegador não diz se saiu papel.
const sendSystem = (html) => new Promise((resolve, reject) => {
    const frame = document.createElement('iframe');
    frame.className = 'k-printframe';
    frame.setAttribute('aria-hidden', 'true');
    frame.setAttribute('tabindex', '-1');
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
    frame.onload = () => {
        try {
            frame.contentWindow.focus();
            frame.contentWindow.print();
            resolve();
        } catch (e) {
            reject(e);
        }
        setTimeout(() => frame.remove(), 60000);
    };
    frame.srcdoc = html;
    document.body.appendChild(frame);
});

// Um documento por vez: dois toques seguidos não embaralham os bytes na impressora.
let queue = Promise.resolve();

const withTimeout = (promise, ms) => Promise.race([
    promise,
    new Promise((_, reject) => setTimeout(() => reject(new Error('Impressora não respondeu')), ms)),
]);

window.kioskPrinter = {
    usbSupported,
    mode,

    print(document) {
        const job = queue.then(() => withTimeout(send(document), 15000))
            .then(() => true)
            .catch((e) => {
                console.warn('[kiosk-print] falha', e);

                return false;
            });
        queue = job;

        return job;
    },

    async connectUsb() {
        try {
            const device = await navigator.usb.requestDevice({ filters: [] });
            // Fica só a impressora escolhida agora.
            for (const other of await navigator.usb.getDevices()) {
                if (other !== device && other.forget) await other.forget();
            }
            localStorage.setItem(KEY, 'usb');

            return true;
        } catch (e) {
            console.warn('[kiosk-print] pareamento USB', e);

            return false;
        }
    },

    useSystem() { localStorage.setItem(KEY, 'system'); },

    // Impressoras instaladas na máquina do totem, vistas pelo QZ Tray.
    async qzPrinters() {
        const qz = await withTimeout(connectQz(), 15000);

        return [].concat(await qz.printers.find());
    },

    useQz(name) {
        localStorage.setItem(QZ_NAME_KEY, name);
        localStorage.setItem(KEY, 'qz');
    },

    async status() {
        if (mode() === 'qz') {
            return { label: `QZ Tray: ${localStorage.getItem(QZ_NAME_KEY)}`, hint: 'Imprime sem perguntar, com o QZ Tray aberto. Toque em "Imprimir teste" para conferir.' };
        }

        if (mode() === 'usb') {
            const device = await pairedDevice();

            return device
                ? { label: `USB: ${device.productName || 'impressora conectada'}`, hint: 'Imprime sem perguntar. Toque em "Imprimir teste" para conferir.' }
                : { label: 'USB: desconectada', hint: 'Ligue a impressora e toque em "Conectar impressora USB".' };
        }

        return { label: 'impressora do sistema', hint: 'O navegador pergunta antes de imprimir. Para sair direto, toque em "Usar QZ Tray" (ou abra o Chrome/Edge com --kiosk-printing).' };
    },
};

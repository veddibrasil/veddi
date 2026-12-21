// Depois de um deploy, o Vite publica o app.js com outro nome (app-HASH.js). Numa aba
// aberta antes do deploy, o primeiro wire:navigate injeta o bundle novo por cima do antigo
// sem recarregar a página: o Livewire só recarrega quando muda a query string do mesmo
// arquivo, não o nome. Ficam dois conjuntos de listeners em window (PDV, impressão, Echo):
// um 'order-paid' imprime a nota fiscal duas vezes e as teclas F disparam em dobro.
// Este módulo roda antes de todos os outros do app.js: se a aba já tem outro bundle,
// recarrega a página inteira e interrompe o bundle novo antes de ele ligar qualquer coisa.

export const BUNDLE_KEY = '__veddiAppBundle';

/** true quando esta aba já rodou um bundle diferente deste (deploy no meio do uso). */
export function claimBundle(win, bundleId) {
    const current = win[BUNDLE_KEY];

    if (current && current !== bundleId) {
        return false;
    }

    win[BUNDLE_KEY] = bundleId;

    return true;
}

if (typeof window !== 'undefined' && !claimBundle(window, import.meta.url)) {
    window.location.reload();

    throw new Error('[bundle-guard] versão nova do sistema: recarregando a página.');
}

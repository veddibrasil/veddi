// Voltar de um cadastro leva à lista como ela estava: filtros, página, rolagem e a linha aberta.
import { isChildPath } from './focus-rules.js';

const KEY = 'veddi:list:';
const PREVIOUS = 'veddi:previous-path';

let currentPath = window.location.pathname;
// Em um redirect interno não grava por cima do que ainda vai ser restaurado.
let restoring = false;

function remember() {
    sessionStorage.setItem(KEY + window.location.pathname, JSON.stringify({ search: window.location.search, y: window.scrollY }));
}

const recall = (path) => JSON.parse(sessionStorage.getItem(KEY + path) ?? 'null');

function highlight(childPath) {
    const link = [...document.querySelectorAll('#main-content a[href]')]
        .find((anchor) => anchor.pathname.startsWith(childPath.match(/^.*\/\d+/)?.[0] ?? childPath));
    const row = link?.closest('tr, li, [wire\\:key]');

    row?.animate(
        [{ backgroundColor: 'rgb(245 158 11 / 0.28)' }, { backgroundColor: 'transparent' }],
        { duration: 2200, easing: 'ease-out' },
    );
}

function arrive(from) {
    currentPath = window.location.pathname;
    if (!isChildPath(from, currentPath)) return;

    const saved = recall(currentPath);
    if (!saved) return;

    // Redirect depois de salvar chega sem os filtros: repõe antes de rolar.
    if (saved.search && !window.location.search) {
        sessionStorage.setItem(PREVIOUS, from);
        restoring = true;
        window.location.replace(currentPath + saved.search);

        return;
    }

    requestAnimationFrame(() => {
        window.scrollTo({ top: saved.y, behavior: 'instant' });
        highlight(from);
    });
}

document.addEventListener('livewire:navigate', (event) => {
    remember();

    const url = new URL(event.detail.url, window.location.href);
    const saved = recall(url.pathname);

    // Seta "Voltar" e "Cancelar" apontam para a lista sem filtros: vai direto para a versão filtrada.
    if (!event.detail.history && !url.search && saved?.search && isChildPath(window.location.pathname, url.pathname)) {
        event.preventDefault();
        window.Livewire.navigate(url.pathname + saved.search);
    }
});

document.addEventListener('livewire:navigated', () => {
    if (window.location.pathname !== currentPath) arrive(currentPath);
});

window.addEventListener('pagehide', () => {
    if (restoring) return;

    remember();
    sessionStorage.setItem(PREVIOUS, window.location.pathname);
});

// Carregamento completo (redirect depois de salvar, link sem wire:navigate).
window.addEventListener('load', () => {
    const from = sessionStorage.getItem(PREVIOUS);
    sessionStorage.removeItem(PREVIOUS);

    if (from && from !== window.location.pathname) arrive(from);
}, { once: true });

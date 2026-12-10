// O wire:navigate troca a sidebar inteira e a nova nasce no topo. Guardamos a rolagem
// e devolvemos antes de pintar (sem @persist: contadores e empresa precisam atualizar).
const KEY = 'veddi:sidebar-scroll';

const sidebar = () => document.querySelector('.veddi-sidebar');

function save() {
    const el = sidebar();
    if (el) sessionStorage.setItem(KEY, String(el.scrollTop));
}

function restore() {
    const el = sidebar();
    if (!el) return;

    el.scrollTop = Number(sessionStorage.getItem(KEY) ?? 0);

    // Link direto ou redirect: o item atual precisa aparecer.
    const current = el.querySelector('[data-flux-sidebar-item][data-current]');
    if (!current) return;

    const box = el.getBoundingClientRect();
    const item = current.getBoundingClientRect();

    if (item.height && (item.top < box.top || item.bottom > box.bottom)) {
        el.scrollTop += item.top - box.top - (box.height - item.height) / 2;
    }
}

document.addEventListener('livewire:navigating', (event) => {
    save();
    event.detail?.onSwap?.(restore);
});
document.addEventListener('livewire:navigated', restore);
window.addEventListener('pagehide', save);

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', restore);
} else {
    restore();
}

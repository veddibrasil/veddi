// O wire:navigate troca a sidebar inteira e a nova nasce no topo. Guardamos a rolagem
// e devolvemos antes de pintar (sem @persist: contadores e empresa precisam atualizar).
const KEY = 'veddi:sidebar-scroll';

const sidebar = () => document.querySelector('.veddi-sidebar');
const groups = (el) => [...el.querySelectorAll('ui-disclosure[data-flux-sidebar-group]')];
const storageKey = (el) => `${KEY}:${el.dataset.sidebarContext}`;

function groupKey(group) {
    if (group.dataset.sidebarSubmenu) return `submenu:${group.dataset.sidebarSubmenu}`;
    if (group.dataset.sidebarBranch) return `branch:${group.dataset.sidebarBranch}`;

    return `menu:${group.querySelector(':scope > button')?.textContent.trim()}`;
}

function setExpanded(group, expanded) {
    group.toggleAttribute('open', expanded);

    if (typeof group.value === 'boolean') {
        group.value = expanded;
    } else {
        // Antes do Flux inicializar, o painel já precisa ocupar sua altura final.
        group.toggleAttribute('data-open', expanded);
        group.querySelector(':scope > button')?.toggleAttribute('data-open', expanded);
        group.lastElementChild?.toggleAttribute('data-open', expanded);
    }
}

function read(el) {
    try {
        return JSON.parse(sessionStorage.getItem(storageKey(el)) ?? 'null');
    } catch {
        return null;
    }
}

// Só guarda o que a pessoa abriu ou fechou com um clique. O grupo aberto sozinho por ter a
// tela atual não fica gravado: assim a sidebar não cresce a cada área visitada.
function save() {
    const el = sidebar();
    if (!el) return;

    sessionStorage.setItem(storageKey(el), JSON.stringify({ top: el.scrollTop, groups: read(el)?.groups ?? {} }));
}

function remember(group) {
    const el = sidebar();
    if (!el) return;

    const saved = read(el) ?? {};
    saved.groups = { ...(saved.groups ?? {}), [groupKey(group)]: typeof group.value === 'boolean' ? group.value : group.hasAttribute('open') };
    sessionStorage.setItem(storageKey(el), JSON.stringify(saved));
}

function restore() {
    const el = sidebar();
    if (!el) return;

    const saved = read(el);

    for (const group of groups(el)) {
        const expanded = saved?.groups?.[groupKey(group)];
        if (typeof expanded === 'boolean') setExpanded(group, expanded);
    }

    // Link direto ou redirect: o item atual precisa aparecer.
    const current = el.querySelector('[data-flux-sidebar-item][data-current]');
    let parent = current?.parentElement;
    while (parent && parent !== el) {
        if (parent.matches('ui-disclosure[data-flux-sidebar-group]')) setExpanded(parent, true);
        parent = parent.parentElement;
    }

    // Restaurar a rolagem antes dos acordeões limita o valor à altura dos menus fechados.
    el.scrollTop = saved?.top ?? 0;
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
document.addEventListener('click', (event) => {
    const button = event.target.closest?.('.veddi-sidebar ui-disclosure[data-flux-sidebar-group] > button');
    if (button) requestAnimationFrame(() => remember(button.parentElement));
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', restore);
} else {
    restore();
}

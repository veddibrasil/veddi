// Regras puras de foco/rolagem (sem DOM), testadas em tests/JavaScript.

const SUBMIT_NAME = /^(save|store|submit|create|register|confirm|finish|process|apply|send|next|add|issue|emit|update|activate|connect|pay|checkout)/i;

// Ações do Livewire que podem ser um envio de formulário (nunca poll, model.live ou "$...").
export function isUserAction(action) {
    const name = String(action?.name ?? '');
    const type = action?.metadata?.type;

    return name !== '' && !name.startsWith('$') && !name.startsWith('__') && type !== 'poll' && type !== 'model.live';
}

export const isAddRow = (name) => /^add[A-Z]/.test(String(name ?? ''));

export const looksLikeSubmit = (name) => SUBMIT_NAME.test(String(name ?? ''));

export function errorKeys(snapshot) {
    snapshot = typeof snapshot === 'string' ? JSON.parse(snapshot) : snapshot;
    const errors = snapshot?.memo?.errors;

    return errors && !Array.isArray(errors) ? Object.keys(errors) : [];
}

// Rola até o erro quando ele é novo, ou quando a pessoa tentou enviar de novo.
export function shouldFocusErrors(actions, before, after) {
    const user = actions.filter(isUserAction);

    if (after.length === 0 || user.length === 0) return false;

    return after.some((key) => !before.includes(key)) || user.some((action) => looksLikeSubmit(action.name));
}

// Avanço automático só em campo de tamanho fixo, digitando com o cursor no fim.
export function shouldAutoAdvance({ value, inputType, caretAtEnd, length }) {
    if (!caretAtEnd || !String(inputType ?? '').startsWith('insert')) return false;

    return String(value ?? '').replace(/\D/g, '').length >= length;
}

export const cardNumberLength = (value) => (/^3[47]/.test(String(value ?? '').replace(/\D/g, '')) ? 15 : 16);

// Salvar que recarrega a própria tela: vale manter a rolagem.
export function isSameScreen(redirect, current) {
    const target = new URL(redirect, current);
    const here = new URL(current);

    return target.origin === here.origin && target.pathname === here.pathname && target.search === here.search;
}

export const isPageAction = (name) => ['gotoPage', 'nextPage', 'previousPage'].includes(name);

// Tela filha de uma lista: criar, editar ou detalhe de um registro dela,
// incluindo transições entre /admin/stock/* e /admin/products/* (ficha técnica / edição).
export function isChildPath(child, parent) {
    if (child.startsWith(`${parent}/`) && /^(create|\d+)(\/|$)/.test(child.slice(parent.length + 1))) {
        return true;
    }

    if (parent.startsWith('/admin/stock') && /^\/admin\/products\/\d+(\/(edit|recipe))?\/?$/.test(child)) {
        return true;
    }

    return false;
}

// Foco e rolagem do painel, super admin e chat: x-reveal, x-enter-next, x-advance-at
// e ida automática ao primeiro erro de validação. Regras puras em focus-rules.js.
import { createBarcodeWedge } from './barcode-wedge.js';
import { cardNumberLength, errorKeys, isAddRow, isPageAction, isSameScreen, shouldAutoAdvance, shouldFocusErrors } from './focus-rules.js';

const FIELDS = 'input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]):not([type=submit]):not([type=button]), select, textarea';

const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const finePointer = () => window.matchMedia('(pointer: fine)').matches;
const visible = (el) => el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
const usable = (el) => !el.disabled && !el.readOnly && el.tabIndex !== -1 && visible(el);

export const fieldsIn = (root) => [...root.querySelectorAll(FIELDS)].filter(usable);

function focusField(el) {
    el.focus({ preventScroll: true });
    if (el.matches('input:not([type=date]):not([type=time]):not([type=number])')) el.select();
}

function scrollToElement(el, block) {
    // Folga para cabeçalho e barra fixos não cobrirem o alvo.
    el.style.scrollMarginTop ||= '5rem';
    el.style.scrollMarginBottom ||= '6rem';
    el.scrollIntoView({ block, behavior: reducedMotion() ? 'auto' : 'smooth' });
}

const KEEP_SCROLL = 'veddi:keep-scroll';

function restoreScroll() {
    const saved = JSON.parse(sessionStorage.getItem(KEEP_SCROLL) ?? 'null');
    sessionStorage.removeItem(KEEP_SCROLL);

    if (saved?.url !== window.location.href) return;

    requestAnimationFrame(() => window.scrollTo({ top: saved.y, behavior: 'instant' }));
}

// Leva a tela até a seção que acabou de abrir. No toque só rola: não abre o teclado sozinho.
export function reveal(el, { focus = true } = {}) {
    requestAnimationFrame(() => {
        if (!el.isConnected || !visible(el)) return;

        const box = el.getBoundingClientRect();
        if (box.top < 0 || box.top > window.innerHeight * 0.5) scrollToElement(el, 'start');

        if (!focus || !finePointer()) return;
        const first = fieldsIn(el)[0];
        if (first && !el.contains(document.activeElement)) focusField(first);
    });
}

function errorTarget(root, keys) {
    const bound = [...root.querySelectorAll(`${FIELDS}, [data-flux-control]`)].filter((el) => [...el.attributes]
        .some((attr) => (attr.name.startsWith('wire:model') || attr.name === 'name') && keys.includes(attr.value)));
    const invalid = [...root.querySelectorAll('[aria-invalid="true"], [data-invalid], [data-flux-error]:not(.hidden), [data-field-error]')];
    let found = [...new Set([...bound, ...invalid])].filter(visible);

    if (found.length === 0) {
        found = [...root.querySelectorAll('[role="alert"], p[class*="text-red-"]')].filter(visible);
    }

    return found.sort((a, b) => (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1))[0];
}

function focusFirstError(root, keys) {
    // O PDV tem foco próprio.
    if (!root.isConnected || root.closest('[data-no-error-focus]') || root.querySelector('[x-data^="pdvApp"]')) return;

    const target = errorTarget(root, keys);
    if (!target) return;

    scrollToElement(target, 'center');

    const field = target.matches(FIELDS) ? target
        : target.closest('[data-flux-field]')?.querySelector(FIELDS) ?? target.parentElement?.querySelector(FIELDS);

    if (field && usable(field)) focusField(field);
}

// Campos ligados ao Livewire que existem no componente, pelo nome da propriedade.
const boundFields = (root) => new Map(fieldsIn(root)
    .map((el) => [[...el.attributes].find((attr) => attr.name.startsWith('wire:model'))?.value, el])
    .filter(([name]) => name));

// "Adicionar bairro/opção/faixa": o foco vai para o primeiro campo da linha nova.
function focusAddedRow(root, known) {
    const added = [...boundFields(root)].find(([name]) => !known.has(name))?.[1];
    if (!added) return;

    scrollToElement(added, 'center');
    if (finePointer()) focusField(added);
}

let pagedNav = null;

document.addEventListener('click', (event) => {
    pagedNav = event.target.closest?.('nav[aria-label="Pagination Navigation"]') ?? pagedNav;
}, true);

// Trocar de página leva ao começo da lista, não ao topo da tela.
function revealList(root) {
    // A lista é o bloco logo antes da paginação.
    let el = pagedNav?.isConnected ? pagedNav : root;
    while (el !== root && el.parentElement && !el.previousElementSibling) el = el.parentElement;
    const list = el === root ? root : el.previousElementSibling;

    if (list.getBoundingClientRect().top < 0) scrollToElement(list, 'start');
}

function registerAfterRender() {
    window.Livewire.interceptMessage(({ message, onSuccess }) => {
        onSuccess(({ payload, onRender }) => {
            const actions = [...message.actions];
            const root = message.component.el;
            const before = errorKeys(message.component.snapshot);
            const after = errorKeys(payload.snapshot);
            const { redirect, redirectUsingNavigate } = payload.effects;

            if (redirect && !redirectUsingNavigate && isSameScreen(redirect, window.location.href)) {
                sessionStorage.setItem(KEEP_SCROLL, JSON.stringify({ url: window.location.href, y: window.scrollY }));

                return;
            }

            if (actions.some((action) => isPageAction(action.name))) {
                onRender(() => requestAnimationFrame(() => revealList(root)));

                return;
            }

            if (shouldFocusErrors(actions, before, after)) {
                onRender(() => requestAnimationFrame(() => focusFirstError(root, after)));

                return;
            }

            // Só no painel; o PDV e o chat cuidam do próprio foco.
            if (after.length === 0 && actions.some((action) => isAddRow(action.name))
                && root.closest('#main-content') && !root.querySelector('[x-data^="pdvApp"]')) {
                const known = boundFields(root);
                onRender(() => requestAnimationFrame(() => focusAddedRow(root, known)));
            }
        });
    });
}

// Campo seguinte (por ordem na tela) dentro do container.
function nextField(container, from) {
    return fieldsIn(container).find((el) => el !== from && from.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING);
}

const skipsEnter = (el) => el.tagName === 'TEXTAREA'
    || el.closest('[data-no-enter-next], [data-barcode-input], [role="combobox"]')
    || el.getAttribute('aria-expanded') === 'true'
    // Campo com Enter próprio só avança junto se marcado com data-then-next.
    || (!el.hasAttribute('data-then-next') && [...el.attributes].some((attr) => attr.name.includes('keydown.enter')));

function registerDirectives(Alpine) {
    // x-reveal             revela ao entrar na tela (formulário dentro de @if)
    // x-reveal="editingId" revela sempre que a propriedade do Livewire recebe um valor
    // x-reveal.mount="editingId" as duas coisas
    Alpine.directive('reveal', (el, { expression, modifiers }, { cleanup }) => {
        if (!expression) return reveal(el);

        const wire = Alpine.evaluate(el, '$wire');
        if (modifiers.includes('mount') || wire[expression]) reveal(el);

        const stop = wire.$watch(expression, (value) => value && reveal(el));
        if (typeof stop === 'function') cleanup(stop);
    });

    // x-enter-next="$wire.save()": Enter avança; no último campo executa a expressão.
    Alpine.directive('enter-next', (el, { expression }, { evaluate, cleanup }) => {
        const scanner = createBarcodeWedge({ minLength: 6, maxGapMs: 35 });

        const onKeydown = (event) => {
            const scanned = scanner.handleKey(event);
            const field = event.target;

            if (event.key !== 'Enter' || scanned || event.defaultPrevented || event.isComposing) return;
            if (event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) return;
            if (!field.matches(FIELDS) || skipsEnter(field)) return;

            const next = nextField(el, field);
            if (next) {
                event.preventDefault();
                focusField(next);
            } else if (el.tagName !== 'FORM' && expression) {
                event.preventDefault();
                evaluate(expression);
            }
        };
        const onFocus = (event) => {
            if (event.target.matches(FIELDS) && event.target.tagName !== 'TEXTAREA') {
                event.target.enterKeyHint = nextField(el, event.target) ? 'next' : 'done';
            }
        };

        el.addEventListener('keydown', onKeydown);
        el.addEventListener('focusin', onFocus);
        cleanup(() => {
            el.removeEventListener('keydown', onKeydown);
            el.removeEventListener('focusin', onFocus);
        });
    });

    // x-advance-at="8" (dígitos) ou x-advance-at.card: passa ao próximo campo ao completar.
    Alpine.directive('advance-at', (el, { expression, modifiers }, { cleanup }) => {
        const onInput = (event) => {
            const input = event.target;
            const length = modifiers.includes('card') ? cardNumberLength(input.value) : Number(expression);

            if (!shouldAutoAdvance({
                value: input.value,
                inputType: event.inputType,
                caretAtEnd: input.selectionStart === null || input.selectionStart >= input.value.length,
                length,
            })) return;

            // Depois da máscara e dos outros handlers do campo.
            setTimeout(() => {
                const scope = input.closest('[data-advance-scope], form') ?? document.body;
                const next = nextField(scope, input);
                if (next) focusField(next);
            });
        };

        el.addEventListener('input', onInput);
        cleanup(() => el.removeEventListener('input', onInput));
    });
}

window.veddiFocus = { reveal, focusField };

if (document.readyState === 'complete') {
    restoreScroll();
} else {
    window.addEventListener('load', restoreScroll, { once: true });
}

document.addEventListener('livewire:init', registerAfterRender, { once: true });

if (window.Alpine) {
    registerDirectives(window.Alpine);
} else {
    document.addEventListener('alpine:init', () => registerDirectives(window.Alpine), { once: true });
}

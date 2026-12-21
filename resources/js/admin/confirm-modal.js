import { buildConfirmConfig } from './confirm-modal-helpers.js';

const MODAL_NAME = 'veddi-confirm';
const CONFIRM_EVENT = 'veddi:confirm';

/**
 * Abre o modal padronizado de confirmação do sistema e retorna uma Promise<boolean>.
 * Caso o modal não esteja montado no layout atual (PWAs em tela cheia, como o app do entregador),
 * cai no confirm nativo: sem isso o botão com wire:confirm ficava mudo, sem ação nem aviso.
 */
function openConfirmModal(options = {}) {
    const config = {
        title: options.title || 'Confirmar ação?',
        message: options.message || '',
        confirmLabel: options.confirmLabel || 'Confirmar',
        cancelLabel: options.cancelLabel || 'Cancelar',
        variant: options.variant || 'primary',
        promptExpected: options.promptExpected || null,
    };

    return new Promise((resolve) => {
        let handled = false;
        const event = new CustomEvent(CONFIRM_EVENT, {
            detail: {
                ...config,
                accept: () => {
                    handled = true;
                    resolve(true);
                },
                reject: () => {
                    handled = true;
                    resolve(false);
                },
                markHandled: () => {
                    handled = true;
                },
            },
        });

        window.dispatchEvent(event);

        if (!handled) {
            console.warn('[veddiConfirm] Modal de confirmação não montado nesta página.');
            resolve(config.promptExpected ? false : window.confirm(config.message || config.title));
        }
    });
}

window.veddiConfirm = openConfirmModal;

/**
 * Componente Alpine para o <x-admin.confirm-modal />.
 */
function registerAlpineComponent() {
    if (!window.Alpine || window.__veddiConfirmAlpineRegistered) {
        return;
    }
    window.__veddiConfirmAlpineRegistered = true;

    window.Alpine.data('veddiConfirmModal', () => ({
        title: '',
        message: '',
        confirmLabel: 'Confirmar',
        cancelLabel: 'Cancelar',
        variant: 'primary',
        promptExpected: null,
        promptInput: '',
        _pending: null,
        _onRequest: null,

        get canConfirm() {
            if (!this.promptExpected) {
                return true;
            }
            return this.promptInput === this.promptExpected;
        },

        init() {
            this._onRequest = (event) => {
                const detail = event.detail;
                if (!detail) return;

                // Se houver um pedido anterior aberto, cancela antes de abrir o novo.
                if (this._pending) {
                    const prev = this._pending;
                    this._pending = null;
                    prev.reject();
                }

                detail.markHandled();
                this.title = detail.title || 'Confirmar ação?';
                this.message = detail.message || '';
                this.confirmLabel = detail.confirmLabel || 'Confirmar';
                this.cancelLabel = detail.cancelLabel || 'Cancelar';
                this.variant = detail.variant || 'primary';
                this.promptExpected = detail.promptExpected || null;
                this.promptInput = '';
                this._pending = {
                    accept: detail.accept,
                    reject: detail.reject,
                };

                this._showDialog();
            };

            window.addEventListener(CONFIRM_EVENT, this._onRequest);
        },

        destroy() {
            if (this._onRequest) {
                window.removeEventListener(CONFIRM_EVENT, this._onRequest);
                this._onRequest = null;
            }
            if (this._pending) {
                const prev = this._pending;
                this._pending = null;
                prev.reject();
            }
        },

        _getDialog() {
            return this.$el.querySelector(`dialog[data-modal="${MODAL_NAME}"]`)
                || document.querySelector(`dialog[data-modal="${MODAL_NAME}"]`);
        },

        _showDialog() {
            const dialog = this._getDialog();
            if (dialog && typeof dialog.showModal === 'function') {
                document.dispatchEvent(new CustomEvent('modal-show', { detail: { name: MODAL_NAME } }));
                if (!dialog.open) {
                    dialog.showModal();
                }
            }

            this.$nextTick(() => {
                if (this.promptExpected) {
                    this.$el.querySelector('#veddi-confirm-prompt-input')?.focus();
                    return;
                }
                const selector = this.variant === 'danger'
                    ? '[data-test="veddi-confirm-cancel"]'
                    : '[data-test="veddi-confirm-accept-primary"]';
                this.$el.querySelector(selector)?.focus();
            });
        },

        _closeDialog() {
            const dialog = this._getDialog();
            document.dispatchEvent(new CustomEvent('modal-close', { detail: { name: MODAL_NAME } }));
            if (dialog && dialog.open && typeof dialog.close === 'function') {
                dialog.close();
            }
        },

        confirm() {
            if (!this.canConfirm) return;
            const pending = this._pending;
            this._pending = null;
            this._closeDialog();
            if (pending) {
                pending.accept();
            }
        },

        cancel() {
            const pending = this._pending;
            this._pending = null;
            this._closeDialog();
            if (pending) {
                pending.reject();
            }
        },

        handleDialogClose() {
            if (this._pending) {
                const pending = this._pending;
                this._pending = null;
                pending.reject();
            }
        },
    }));
}

/**
 * Vincula o handler de confirmação padronizada em um elemento com wire:confirm.
 */
function bindConfirmElement(el, fallbackMessage = '', shouldPrompt = false) {
    const isSwitch = el.localName === 'ui-switch' || el.hasAttribute('data-flux-switch');

    // Captura o estado anterior de um ui-switch antes de o clique alterná-lo visualmente.
    if (isSwitch && !el.__veddiSwitchGuardBound) {
        el.__veddiSwitchGuardBound = true;
        const snapshotState = () => {
            el.__veddiPrevChecked = typeof el.checked === 'boolean'
                ? el.checked
                : el.hasAttribute('data-checked');
        };
        el.addEventListener('pointerdown', snapshotState, { capture: true });
        el.addEventListener('keydown', (e) => {
            if (e.key === ' ' || e.key === 'Enter') {
                snapshotState();
            }
        }, { capture: true });
    }

    el.__livewire_confirm = (action, instead) => {
        const attrName = shouldPrompt ? 'wire:confirm.prompt' : 'wire:confirm';
        const attrValue = el.hasAttribute(attrName)
            ? el.getAttribute(attrName)
            : (el.getAttribute('wire:confirm') ?? fallbackMessage);

        const trimmed = String(attrValue ?? '').trim();
        if (trimmed === '') {
            action();
            return;
        }

        // Restaura visualmente o ui-switch enquanto o usuário decide no modal.
        if (isSwitch && typeof el.__veddiPrevChecked === 'boolean') {
            el.checked = el.__veddiPrevChecked;
        }

        const config = buildConfirmConfig({
            rawMessage: trimmed,
            shouldPrompt,
            title: el.dataset.confirmTitle || '',
            actionLabel: el.dataset.confirmAction || '',
            cancelLabel: el.dataset.confirmCancel || '',
            variant: el.dataset.confirmVariant || '',
            buttonVariant: el.getAttribute('data-variant') || '',
            className: typeof el.className === 'string' ? el.className : '',
        });

        openConfirmModal(config).then((confirmed) => {
            if (confirmed) {
                action();
            } else {
                if (isSwitch && typeof el.__veddiPrevChecked === 'boolean') {
                    el.checked = el.__veddiPrevChecked;
                }
                instead();
            }
        });
    };
}

/**
 * Substitui o handler de wire:confirm padrão do Livewire (window.confirm/window.prompt)
 * pelo modal padronizado Flux do sistema.
 *
 * No Livewire 4, Livewire.directive('confirm', ...) é ignorado se 'confirm' já existe em
 * customDirectiveNames; usar Livewire.hook('directive.init', ...) executa logo após a
 * diretiva nativa e sobrescreve el.__livewire_confirm de forma determinística.
 */
function registerLivewireConfirmDirective() {
    if (!window.Livewire || window.__veddiConfirmDirectiveRegistered) {
        return;
    }
    window.__veddiConfirmDirectiveRegistered = true;

    window.Livewire.hook('directive.init', ({ el, directive, cleanup }) => {
        if (directive.value !== 'confirm') {
            return;
        }
        const shouldPrompt = directive.modifiers.includes('prompt');
        bindConfirmElement(el, directive.expression, shouldPrompt);

        if (typeof cleanup === 'function') {
            cleanup(() => {
                delete el.__livewire_confirm;
            });
        }
    });

    // Garante cobertura caso algum elemento já tenha sido inicializado antes do módulo carregar.
    document.querySelectorAll('[wire\\:confirm], [wire\\:confirm\\.prompt]').forEach((el) => {
        const shouldPrompt = el.hasAttribute('wire:confirm.prompt');
        const msg = el.getAttribute(shouldPrompt ? 'wire:confirm.prompt' : 'wire:confirm') ?? '';
        bindConfirmElement(el, msg, shouldPrompt);
    });
}

if (window.Alpine) {
    registerAlpineComponent();
} else {
    document.addEventListener('alpine:init', registerAlpineComponent);
}

if (window.Livewire) {
    registerLivewireConfirmDirective();
} else {
    document.addEventListener('livewire:init', registerLivewireConfirmDirective);
}

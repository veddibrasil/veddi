import { autoPrintOrderReceipt, autoPrintTabOrderTicket, listenForFiscalNoteAuthorization, printStationReceipt } from './pdv-printer.js';
import { createBarcodeWedge } from './barcode-wedge.js';
import { looksLikeBarcode, nextSplitPartIndex, parseQuickQtySearch, resolvePdvShortcut, resolveTabViewShortcut, worksOutsideCheckout } from './pdv-shortcuts.js';

// O terminal usa wire:navigate (SPA, sem reload de pagina) — cada vez que o
// caixa sai e volta pra tela do PDV, o Alpine destroi e recria o <div
// x-data="pdvApp()">, rodando init() de novo. window.addEventListener cru
// (diferente de x-on) nao e limpo automaticamente nessa troca, entao sem
// esse guard cada visita empilha mais um listener em window: um so evento
// 'order-paid' (ou uma so tecla F10) passa a disparar N vezes — reimprime
// cupom/nota fiscal N vezes e pode chamar processOrder() N vezes.
// pdvActiveInstance sempre aponta pro componente Alpine montado no momento;
// os listeners globais sao registrados uma unica vez e delegam pra ele.
let pdvActiveInstance = null;
let pdvGlobalListenersBound = false;

function bindPdvGlobalListenersOnce() {
    if (pdvGlobalListenersBound) return;
    pdvGlobalListenersBound = true;

    window.addEventListener('pdv-barcode-processed', () => pdvActiveInstance?._focusBarcode());
    window.addEventListener('product-added-to-cart', (e) => {
        const qty = Number(e.detail?.quantity || 1);
        const prefix = qty > 1 ? `${qty}x ` : '';
        const suffix = e.detail?.isTab ? 'lançado na comanda' : 'adicionado ao carrinho';
        pdvActiveInstance?.showToast(`${prefix}${e.detail.name} ${suffix}`);
    });
    window.addEventListener('order-paid', (e) => pdvActiveInstance?._handleOrderPaid(e.detail));
    window.addEventListener('tab-order-finalized', (e) => pdvActiveInstance?._handleTabOrderFinalized(e.detail));
    window.addEventListener('tab-prebill-print', (e) => pdvActiveInstance?._handlePrebillPrint(e.detail));
    window.addEventListener('pdv-toast', (e) => pdvActiveInstance?.showToast(e.detail.message, e.detail.duration));

    window.addEventListener('focusin', (e) => {
        if (e.target.closest?.('.pdv-checkout')) pdvActiveInstance?._trackCheckoutFocus(e.target);
    });
    window.addEventListener('resize', () => {
        const active = document.activeElement;
        if (active?.closest('.pdv-checkout')) pdvActiveInstance?._trackCheckoutFocus(active);
    });

    const pdvWedge = createBarcodeWedge({
        maxGapMs: 50,
        minLength: 3,
        timeoutMs: 1000,
        terminators: ['Enter'],
    });

    window.addEventListener('keydown', (e) => {
        const instance = pdvActiveInstance;
        if (!instance) return;

        // Skip if user is actively typing in a text input/textarea
        const tag = e.target.tagName;
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
        if (e.target.isContentEditable) return;

        // No mapa de mesas / escolha de comanda não há leitura de EAN de produto.
        const pdvView = instance._currentPdvView();
        if (pdvView === 'tables' || pdvView === 'table-choice') return;

        const code = pdvWedge.handleKey(e);
        if (code) {
            const wire = instance._wire();
            if (wire) {
                wire.set('barcodeInput', code).then(() => {
                    wire.call('lookupByBarcode');
                });
            }
        }
    });

    window.addEventListener('keydown', (e) => {
        const instance = pdvActiveInstance;
        if (!instance) return;

        const tag = e.target.tagName;
        const typing = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.target.isContentEditable;
        const wire = instance._wire();

        if (!wire) return;
        const step = document.querySelector('[data-pdv-tab-payment]') ? 'payment' : wire.get('step');
        const pdvView = instance._currentPdvView();

        // Modal bloqueante (transferir/unir, dados da nota, cancelar pedido): Esc fecha se for o
        // modal de transferir/unir; o restante das teclas pertence ao modal.
        const blockingEl = document.querySelector('dialog[open], [data-pdv-blocking]');
        if (blockingEl) {
            if (e.key === 'Escape' && blockingEl.hasAttribute('data-pdv-blocking') && wire.get('showTransferMergeModal')) {
                e.preventDefault();
                wire.call('closeTransferMergeModal');
            }
            return;
        }

        const modal = document.querySelector('[data-pdv-modal]');

        if (e.key === 'Enter' && e.target.id === 'pdv-cash-received-input' && looksLikeBarcode(e.target.value)) {
            e.preventDefault();
            e.target.value = '';
            e.target.dispatchEvent(new Event('input', { bubbles: true }));
            instance.showToast('Leitura de código ignorada no "Valor recebido"', 4000);
            return;
        }

        // Dividindo: Enter num campo do pagamento vai para o valor do próximo (no último, não faz nada).
        if (e.key === 'Enter' && step === 'payment' && modal && !e.altKey && !e.ctrlKey && !e.metaKey && !e.shiftKey
            && e.target.matches?.('input:not([type=checkbox]):not([type=radio])') && e.target.closest('[data-pdv-split-part]')) {
            e.preventDefault();
            instance._moveSplitPart(modal, 'next');
            return;
        }

        if (e.key === 'Enter' && step === 'payment' && modal && !e.altKey && !e.ctrlKey && !e.metaKey && !e.shiftKey
            && !e.isComposing && !e.defaultPrevented && !e.target.hasAttribute('wire:keydown.enter')
            && e.target.matches?.('input:not([type=checkbox]):not([type=radio])')) {
            e.preventDefault();
            if (e.target.reportValidity()) instance.advanceCheckoutFocus(modal);
            return;
        }

        // Overlay de opções/adicionais aberto: 1..9 marca opção, Enter confirma, Esc fecha.
        if (instance.selectingProduct !== null && step !== 'payment') {
            if (e.key === 'Escape') {
                e.preventDefault();
                instance.selectingProduct = null;
                instance.pendingSelections = {};
                instance.pendingItemNotes = '';
                instance.pendingOptionQty = 1;
                return;
            }
            const optShortcut = resolveTabViewShortcut('options', {
                key: e.key, code: e.code, altKey: e.altKey, ctrlKey: e.ctrlKey, metaKey: e.metaKey, shiftKey: e.shiftKey, typing,
            });
            if (optShortcut) {
                e.preventDefault();
                if (!e.repeat) instance._runTabViewShortcut(optShortcut, wire);
                return;
            }
        }

        // Atalhos contextuais das telas de Mesas/Comandas (fora do checkout).
        if (step !== 'payment' && pdvView && pdvView !== 'payment') {
            // Digitar dígito direto no mapa de mesas joga o foco pro salto rápido de mesa (ex: "12" + Enter).
            if (pdvView === 'tables' && !typing && !e.altKey && !e.ctrlKey && !e.metaKey && !e.shiftKey && /^[0-9]$/.test(e.key)) {
                const tableSearch = document.getElementById('pdv-table-search');
                if (tableSearch) {
                    tableSearch.focus();
                    return;
                }
            }

            // Navegação por setas entre cards de mesa no mapa.
            if (pdvView === 'tables' && !typing && ['ArrowRight', 'ArrowLeft', 'ArrowDown', 'ArrowUp'].includes(e.key)) {
                if (instance._navigateTableCards(e.key)) {
                    e.preventDefault();
                    return;
                }
            }

            const tabShortcut = resolveTabViewShortcut(pdvView, {
                key: e.key, code: e.code, altKey: e.altKey, ctrlKey: e.ctrlKey, metaKey: e.metaKey, shiftKey: e.shiftKey, typing,
            });
            if (tabShortcut) {
                e.preventDefault();
                if (!e.repeat) instance._runTabViewShortcut(tabShortcut, wire);
                return;
            }
        }

        // Teclas de função e Alt+tecla não digitam nada, então funcionam mesmo com foco num campo.
        const shortcut = resolvePdvShortcut(e);

        if (shortcut) {
            // Fora do checkout só F1/F2/F10 e os atalhos do catálogo são nossos; o resto fica com o navegador.
            if (step === 'awaiting_terminal') {
                if (shortcut.type !== 'help' && !shortcut.awaiting) return;
            } else if (step !== 'payment' && !worksOutsideCheckout(shortcut)) return;

            e.preventDefault();
            if (!e.repeat) instance._runShortcut(shortcut, step, modal);
            return;
        }

        if (e.key === 'Escape') {
            if (instance.shortcutsHelp) {
                instance.shortcutsHelp = false;
                return;
            }

            // Num campo, o 1º Esc limpa busca ou só sai do campo; o 2º volta. Um Esc de hábito não descarta o pagamento.
            if (typing) {
                if (modal && modal.contains(e.target)) {
                    modal.focus({ preventScroll: true });
                } else if ((e.target.id === 'pdv-product-search' || e.target.id === 'pdv-table-search') && e.target.value !== '') {
                    e.preventDefault();
                    e.target.value = '';
                    e.target.dispatchEvent(new Event('input', { bubbles: true }));
                    instance.pendingQtyPrefix = 1;
                    instance.highlightedProductIndex = 0;
                    wire.set(e.target.id === 'pdv-table-search' ? 'tableSearch' : 'search', '');
                } else {
                    e.target.blur?.();
                }
                return;
            }

            instance.selectingProduct = null;
            instance.pendingSelections = {};
            instance.pendingItemNotes = '';
            instance.pendingOptionQty = 1;

            if (step === 'payment') {
                e.preventDefault();
                wire.call(modal?.hasAttribute('data-pdv-tab-payment') ? 'closeTabPaymentModal' : 'backToCatalog');
                instance._focusBarcode();
            } else if (pdvView === 'table-choice' || pdvView === 'tab-catalog') {
                e.preventDefault();
                wire.call('deselectOpenTab');
            }
            return;
        }

        if (!typing && e.key === '?') {
            instance.shortcutsHelp = !instance.shortcutsHelp;
            return;
        }

        if (!typing && e.key === '/' && step !== 'payment') {
            e.preventDefault();
            if (pdvView === 'tables') {
                instance._focusTableSearch();
            } else {
                instance._focusSearch();
            }
        }
    });
}

function registerPdvApp() {
window.Alpine.data('pdvApp', () => ({
    selectingProduct: null,
    pendingSelections: {},
    pendingItemNotes: '',
    pendingOptionQty: 1,
    sidebarHidden: false,
    compactCatalog: false,
    highlightedProductIndex: 0,
    pendingQtyPrefix: 1,
    mobileCartOpen: false,
    shortcutsHelp: false,
    checkoutFocusLabel: 'Escolha como receber',
    _checkoutLastFocused: null,
    _prevPdvStep: null,
    toastMessage: '',
    _toastTimer: null,

    // Barcode scanner state
    _barcodeBuffer: '',
    _barcodeLastKeyTime: 0,
    _barcodeClearTimer: null,
    _barcodeThreshold: 50, // ms between keystrokes — USB scanners type at < 30ms

    init() {
        pdvActiveInstance = this;
        bindPdvGlobalListenersOnce();

        this.sidebarHidden = localStorage.getItem('pdv_sidebar_hidden') === '1';
        this.compactCatalog = localStorage.getItem('pdv_compact_catalog') === '1';
        this._applySidebarState();
        this._focusBarcode();
    },

    _currentPdvView() {
        return this.$el?.getAttribute?.('data-pdv-view') ?? document.querySelector('[data-pdv-view]')?.getAttribute('data-pdv-view') ?? null;
    },

    toggleCompactCatalog() {
        this.compactCatalog = !this.compactCatalog;
        localStorage.setItem('pdv_compact_catalog', this.compactCatalog ? '1' : '0');
    },

    onProductSearchInput(event) {
        const parsed = parseQuickQtySearch(event.target.value);
        this.pendingQtyPrefix = parsed.qty;
        this.highlightedProductIndex = 0;
    },

    moveProductHighlight(delta) {
        const items = [...document.querySelectorAll('[data-pdv-product-item]')].filter((el) => el.offsetParent !== null);
        if (items.length === 0) return;

        const next = (this.highlightedProductIndex + delta + items.length) % items.length;
        this.highlightedProductIndex = next;
        items[next]?.scrollIntoView({ block: 'nearest' });
    },

    async launchHighlightedProduct(wire) {
        if (this._launchingProduct) return;
        this._launchingProduct = true;

        try {
            const searchEl = document.getElementById('pdv-product-search');
            const raw = searchEl?.value ?? '';

            // Enter logo depois de digitar chega antes do debounce da busca: a lista na tela ainda
            // é a antiga e o Enter lançaria o produto errado. Manda a busca e espera a lista nova
            // (mesmo com o valor já no estado local, a resposta pode ainda não ter chegado).
            if (raw !== '') {
                await wire.set('search', raw);
                await new Promise((resolve) => requestAnimationFrame(resolve));
            }

            const items = [...document.querySelectorAll('[data-pdv-product-item]')].filter((el) => el.offsetParent !== null);
            if (items.length === 0) {
                if (raw !== '') this.showToast('Nenhum produto encontrado.');
                return;
            }

            const target = items[this.highlightedProductIndex] ?? items[0];
            if (!target || target.disabled) return;

            const { qty } = parseQuickQtySearch(raw);
            const productId = Number(target.getAttribute('data-product-id'));
            const hasOptions = target.getAttribute('data-has-options') === '1';

            if (hasOptions) {
                this.pendingOptionQty = qty;
                target.click();
            } else if (productId > 0) {
                wire.addProduct(productId, qty);
            }

            if (searchEl) {
                searchEl.value = '';
                wire.set('search', '');
            }
            this.pendingQtyPrefix = 1;
            this.highlightedProductIndex = 0;
        } finally {
            this._launchingProduct = false;
        }
    },

    _navigateTableCards(arrowKey) {
        const cards = [...document.querySelectorAll('[data-pdv-table-card]')].filter((el) => el.offsetParent !== null);
        if (cards.length === 0) return false;

        const currentIdx = cards.indexOf(document.activeElement);
        if (currentIdx === -1) {
            cards[0].focus();
            return true;
        }

        // Estima colunas reais da grade pela posição vertical dos primeiros cards.
        const firstTop = cards[0].getBoundingClientRect().top;
        let cols = cards.findIndex((el) => Math.abs(el.getBoundingClientRect().top - firstTop) > 10);
        if (cols <= 0) cols = cards.length;

        let nextIdx = currentIdx;
        if (arrowKey === 'ArrowRight') nextIdx = Math.min(cards.length - 1, currentIdx + 1);
        else if (arrowKey === 'ArrowLeft') nextIdx = Math.max(0, currentIdx - 1);
        else if (arrowKey === 'ArrowDown') nextIdx = Math.min(cards.length - 1, currentIdx + cols);
        else if (arrowKey === 'ArrowUp') nextIdx = Math.max(0, currentIdx - cols);

        cards[nextIdx]?.focus();
        cards[nextIdx]?.scrollIntoView({ block: 'nearest' });
        return true;
    },

    _runTabViewShortcut(shortcut, wire) {
        const press = (el) => {
            if (!el || el.disabled || el.hasAttribute('disabled')) return false;
            el.click();
            return true;
        };

        if (shortcut.type === 'help') {
            this.shortcutsHelp = !this.shortcutsHelp;
            return;
        }

        this.shortcutsHelp = false;

        if (shortcut.type === 'table-filter') {
            press(document.querySelector(`[data-pdv-table-filter="${shortcut.value}"]`));
        } else if (shortcut.type === 'focus-kiosk') {
            const firstKiosk = document.querySelector('[data-pdv-kiosk-card]');
            if (firstKiosk) {
                firstKiosk.focus();
                firstKiosk.scrollIntoView({ block: 'nearest' });
            } else {
                this.showToast('Nenhum pedido do totem aguardando no caixa.');
            }
        } else if (shortcut.type === 'go-checkout-terminal') {
            press(document.querySelector('[data-pdv-go-checkout-terminal]'));
        } else if (shortcut.type === 'go-tabs-terminal') {
            // O carrinho da Venda Direta não sobrevive à troca de tela: um Alt+M sem querer não pode apagá-lo.
            if (Object.keys(wire.get('cart') ?? {}).length > 0) {
                this.showToast('Finalize ou limpe o carrinho (Alt+L) antes de ir para as mesas.', 4000);
                return;
            }
            press(document.querySelector('[data-pdv-go-tabs-terminal]'));
        } else if (shortcut.type === 'pick-choice') {
            press(document.querySelector(`[data-pdv-choice-index="${shortcut.value}"]`));
        } else if (shortcut.type === 'select-category') {
            press(document.querySelector(`[data-pdv-cat-index="${shortcut.value}"]`));
            this.highlightedProductIndex = 0;
        } else if (shortcut.type === 'press') {
            press(document.querySelector(`[data-pdv-press="${shortcut.value}"]`));
        } else if (shortcut.type === 'focus-tab-notes') {
            const el = document.getElementById('pdv-tab-notes-input');
            el?.focus();
            el?.select();
        } else if (shortcut.type === 'focus-tab-customer') {
            const el = document.getElementById('pdv-tab-customer-name-input');
            el?.focus();
            el?.select();
        } else if (shortcut.type === 'adjust-last-item') {
            wire.call('adjustLastTabItem', shortcut.value);
        } else if (shortcut.type === 'adjust-last-cart-item') {
            wire.call('adjustLastCartItem', shortcut.value);
        } else if (shortcut.type === 'pick-option') {
            // Só o seletor tem esses botões; não filtra por visível porque logo após abrir ele
            // ainda está na transição de entrada.
            const buttons = [...document.querySelectorAll('[data-pdv-option-plus]')];
            press(buttons[shortcut.value - 1]);
        } else if (shortcut.type === 'confirm-options') {
            press(document.querySelector('[data-pdv-option-confirm]'));
        }
    },

    // Cupom imprime na hora (config auto_print da filial); a nota fiscal so
    // fica pronta depois (emissao assincrona), entao so assina o canal do
    // pedido e imprime quando o evento de autorizacao chegar — e so faz isso
    // se o operador marcou "Emitir e imprimir nota fiscal" no pagamento (o
    // backend so manda printFiscalNote quando a emissao foi enfileirada).
    _handleOrderPaid({ orderId, stations, printFiscalNote }) {
        autoPrintOrderReceipt(orderId, stations, () => this.showToast('Falha ao imprimir cupom automaticamente'));

        if (printFiscalNote) {
            listenForFiscalNoteAuthorization(orderId, {
                onPrintError: () => this.showToast('Falha ao imprimir nota fiscal automaticamente', 5000),
                onFailed: (reason) => this.showToast(`Nota fiscal não emitida${reason ? ': ' + reason : ''}. O pedido ficou no Controle de notas.`, 8000),
                onNfeAuthorized: () => this.showToast('NF-e autorizada. O DANFE está disponível no pedido.', 5000),
            });
        }

        // Terminal nao entra mais em step 'success' (card flutuante mostra o resultado
        // por cima do catalogo) — no mobile, garante que a tela volta pro catalogo em
        // vez de ficar presa no carrinho em tela cheia.
        this.mobileCartOpen = false;
    },

    // Garçom/caixa manda a comanda pra produção — quando há batchId (envio incremental),
    // imprime apenas os itens novos na cozinha/bar.
    _handleTabOrderFinalized({ orderId, stations, batchId = null }) {
        autoPrintTabOrderTicket(orderId, stations, () => this.showToast('Falha ao imprimir pedido da mesa'), batchId);
    },

    // Pré-conta (conferência da mesa): imprime na térmica 'geral' se pareada, ou cai pro PDF.
    _handlePrebillPrint({ orderId, fallbackUrl }) {
        if (!orderId) return;
        printStationReceipt(orderId, 'geral', fallbackUrl);
    },

    showToast(message, duration = 2200) {
        this.toastMessage = message;
        clearTimeout(this._toastTimer);
        this._toastTimer = setTimeout(() => { this.toastMessage = ''; }, duration);
    },

    startResize(el, event) {
        if (el._resizing) return;
        event.preventDefault();

        const handle = event.currentTarget;
        const pointerY = event.clientY;
        const startHeight = el.offsetHeight;
        el.style.flex = 'none';
        el._resizing = true;

        let captured = false;
        try {
            handle.setPointerCapture(event.pointerId);
            captured = true;
        } catch (e) {
            captured = false;
        }
        const target = captured ? handle : window;

        const move = (e) => {
            const desired = startHeight + (e.clientY - pointerY);
            el.style.height = Math.max(48, desired) + 'px';
        };
        const stop = () => {
            el._resizing = false;
            if (captured) {
                try {
                    handle.releasePointerCapture(event.pointerId);
                } catch (e) {
                    // já liberado (ex.: pointercancel) — ignora
                }
            }
            target.removeEventListener('pointermove', move);
            target.removeEventListener('pointerup', stop);
            target.removeEventListener('pointercancel', stop);
            target.removeEventListener('lostpointercapture', stop);
        };

        target.addEventListener('pointermove', move);
        target.addEventListener('pointerup', stop);
        target.addEventListener('pointercancel', stop);
        target.addEventListener('lostpointercapture', stop);
    },

    _runShortcut(shortcut, step, modal) {
        // Aciona o próprio botão/campo da tela: o atalho herda as regras de quem está visível e
        // habilitado, sem duplicá-las aqui, e vale igual em Terminal e TabTerminal.
        const press = (el) => {
            if (!el || el.disabled || el.hasAttribute('disabled') || el.getAttribute('aria-disabled') === 'true' || !el.getClientRects().length) return false;
            el.click();
            return true;
        };

        if (shortcut.type === 'help') {
            this.shortcutsHelp = !this.shortcutsHelp;
            return;
        }

        if (shortcut.type === 'proceed') {
            // Só a partir do catálogo: proceedToPayment() zera o formulário de pagamento.
            if (step === 'catalog') press(document.getElementById('pdv-proceed-payment-btn'));
            return;
        }

        if (shortcut.catalog) {
            // Há duas versões do botão (tela baixa e normal): vale a que está visível.
            if (step === 'catalog') {
                press([...document.querySelectorAll(`[data-pdv-press="${shortcut.value}"]`)].find((el) => el.offsetParent !== null));
            }
            return;
        }

        if (shortcut.type === 'confirm' && step === 'catalog') {
            // Comanda: F10 manda os itens novos para a produção (botão "Enviar à produção").
            press(document.getElementById('pdv-finalize-tab-btn'));
            return;
        }

        if (!['payment', 'awaiting_terminal'].includes(step) || !modal) return;

        if (shortcut.type === 'confirm') {
            // O clique reaproveita o botão, que envia o valor atual de "Valor recebido" (o campo
            // sincroniza com debounce) e fica disabled enquanto há requisição em curso.
            if (!press(document.getElementById('pdv-confirm-order-btn'))) {
                this.showToast('Confirmar ainda indisponível. Aguarde e aperte F10 de novo.');
            }
            return;
        }

        this.shortcutsHelp = false;

        if (shortcut.type === 'method') {
            this._chooseMethod(shortcut.value, modal);
        } else if (shortcut.type === 'card') {
            this._chooseCard(shortcut.value, modal);
        } else if (shortcut.type === 'cycle') {
            // Grupo de duas opções (maquininha/manual, já pago/na entrega): troca para a outra.
            const options = [...modal.querySelectorAll(`[data-pdv-cycle="${shortcut.value}"]`)];
            press(options.find((option) => !option.hasAttribute('data-checked')));
        } else if (shortcut.type === 'checkout-tab') {
            const tabs = [...modal.querySelectorAll('[data-pdv-scope-tab]')];
            const current = tabs.findIndex((tab) => tab.getAttribute('aria-pressed') === 'true' || tab === document.activeElement);
            const next = current < 0 ? (shortcut.value > 0 ? 0 : tabs.length - 1) : (current + shortcut.value + tabs.length) % tabs.length;
            press(tabs[next]);
        } else if (shortcut.type === 'split-nav') {
            this._moveSplitPart(modal, shortcut.value);
        } else if (shortcut.type === 'press') {
            // Com o foco numa ficha, vale só ela (Alt+R completa o valor dela, não o de outra).
            const { part } = this._paymentScope(modal);
            const selector = `[data-pdv-press="${shortcut.value}"]`;
            const before = modal.querySelectorAll('[data-pdv-split-part]').length;
            const pressed = press(shortcut.value === 'split-fill' && part ? part.querySelector(selector) : modal.querySelector(selector));

            // Alt+=: a ficha nova chega na resposta do Livewire; o cursor vai para o valor dela.
            if (pressed && shortcut.value === 'split-add') this._focusNewSplitPart(modal, before);
        } else if (shortcut.type === 'order-type') {
            const orderTypeBtn = modal.querySelector(`[data-pdv-order-type="${shortcut.value}"]`);
            if (orderTypeBtn) {
                press(orderTypeBtn);
            } else {
                // Em Mesas/Comandas não existe tipo de pedido: Alt+2 e Alt+3 dividem igualmente.
                const equalMap = { entrega: 2, retirar: 3 };
                const people = equalMap[shortcut.value];
                if (people) press(modal.querySelector(`[data-pdv-split-equal="${people}"]`));
            }
        } else if (shortcut.type === 'split-equal') {
            press(modal.querySelector(`[data-pdv-split-equal="${shortcut.value}"]`));
        } else if (shortcut.type === 'toggle') {
            press(modal.querySelector(`[data-pdv-toggle="${shortcut.value}"]`));
        } else if (shortcut.type === 'field') {
            const { part } = this._paymentScope(modal);
            const splitInput = part?.querySelector(shortcut.value === 'cash-received' ? 'input[data-split-cash]' : shortcut.value === 'current-amount' ? 'input[data-split-amount]' : ':not(*)');
            if (splitInput) {
                splitInput.focus();
                splitInput.select();
                return;
            }
            const field = modal.querySelector(`[data-pdv-field="${shortcut.value}"]`);
            const input = field?.matches('input, textarea') ? field : field?.querySelector('input, textarea');
            input?.focus();
            input?.select();
        }
    },

    // Dividindo o pagamento, a forma vale para a ficha onde está o foco; sem foco numa ficha, a última
    // que teve foco (destacada na tela) ou, na falta dela, a primeira aberta.
    _paymentScope(modal) {
        const part = document.activeElement?.closest('[data-pdv-split-part]')
            ?? modal.querySelector('[data-pdv-split-part][data-split-active]')
            ?? modal.querySelector('[data-pdv-split-part]');
        const parts = [...modal.querySelectorAll('[data-pdv-split-part]')];

        return { part, index: part ? parts.indexOf(part) : -1 };
    },

    // O Livewire pode trocar o elemento da ficha ao redesenhar: busca de novo pela posição.
    _scopeAt(modal, index) {
        return index >= 0 ? modal.querySelectorAll('[data-pdv-split-part]')[index] ?? null : modal;
    },

    // Foca e seleciona o valor de uma ficha (pronto para digitar por cima).
    _focusSplitAmount(part) {
        const input = part?.querySelector('input[data-split-amount]');
        if (!input) return false;
        input.focus();
        input.select();
        return true;
    },

    // Alt+↓ / Alt+↑ (step 1/-1, dá a volta) e Enter ('next', para no último).
    _moveSplitPart(modal, step) {
        const parts = [...modal.querySelectorAll('[data-pdv-split-part]')];
        const { part } = this._paymentScope(modal);
        const focusedInPart = !!document.activeElement?.closest('[data-pdv-split-part]');
        // Sem foco em nenhuma ficha, Alt+↓/↑ começa pela destacada (não pula ela).
        const current = parts.indexOf(part);
        const target = !focusedInPart && step !== 'next' && current >= 0
            ? current
            : nextSplitPartIndex(current, parts.length, step);

        if (target >= 0) this._focusSplitAmount(parts[target]);
    },

    _focusNewSplitPart(modal, before, attempts = 120) {
        const parts = modal.isConnected ? modal.querySelectorAll('[data-pdv-split-part]') : [];
        if (parts.length > before) {
            this._focusSplitAmount(parts[parts.length - 1]);
        } else if (attempts > 0) {
            requestAnimationFrame(() => this._focusNewSplitPart(modal, before, attempts - 1));
        }
    },

    _chooseMethod(method, modal) {
        const { part, index } = this._paymentScope(modal);
        const option = (part ?? modal).querySelector(`[data-pdv-method="${method}"]`);

        if (!option) return;

        // Dividindo: F7 de novo numa ficha que já é dinheiro vai para o "valor entregue" (troco).
        if (part && method === 'cash' && option.hasAttribute('data-checked')) {
            const cash = part.querySelector('input[data-split-cash]');
            if (cash) {
                cash.focus();
                cash.select();
                return;
            }
        }

        option.click();

        if (part) {
            // Mantém o cursor na ficha escolhida mesmo que o Livewire a redesenhe.
            this._focusSplitAmount(part.isConnected ? part : this._scopeAt(modal, index));
        } else if (method === 'cash') {
            this._focusWhenReady(modal.querySelector('[data-pdv-table-amount]')
                ? '[data-pdv-modal] [data-pdv-table-amount]' : '[data-pdv-modal] [data-pdv-field="cash-received"]');
        } else {
            this._focusWhenReady(`[data-pdv-modal] [data-pdv-method="${method}"][data-checked]`);
        }
    },

    // F9 = Crédito, F4 = Débito: escolhe Cartão (se ainda não estiver) e o tipo, numa tecla só.
    // Crédito/Débito só aparecem depois da resposta do Livewire, então espera o botão surgir.
    _chooseCard(type, modal) {
        const directOption = modal.querySelector(`[data-pdv-card-method="${type}"]`);
        if (directOption) {
            directOption.click();
            directOption.focus();
            return;
        }

        const { part, index } = this._paymentScope(modal);
        const option = (part ?? modal).querySelector('[data-pdv-method="credit_card"]');

        if (!option) return;
        if (!option.hasAttribute('data-checked')) option.click();

        const pickType = (attempts) => {
            const scope = this._scopeAt(modal, index);
            const target = scope?.querySelector(`[data-pdv-card-type="${type}"]`);

            if (target) {
                if (!target.hasAttribute('data-checked')) target.click();
                if (!part) target.focus();
                this.showToast(type === 'debit' ? 'Cartão de débito' : 'Cartão de crédito', 1500);
            } else if (attempts > 0 && scope?.querySelector('[data-pdv-method="credit_card"]')) {
                setTimeout(() => pickType(attempts - 1), 50);
            }
        };

        pickType(60);

    },

    // O campo só existe depois da resposta do Livewire.
    _focusWhenReady(selector, attempts = 120) {
        const el = document.querySelector(selector);
        if (el) {
            el.focus();
            el.select?.();
            this._trackCheckoutFocus(el);
        } else if (attempts > 0) {
            requestAnimationFrame(() => this._focusWhenReady(selector, attempts - 1));
        }
    },

    // Foco inicial do checkout. Em tela de toque não foca campo (abriria o teclado virtual).
    focusCheckout(modal) {
        this.shortcutsHelp = false;
        this.checkoutFocusLabel = 'Escolha como receber';
        this._checkoutLastFocused = null;

        setTimeout(() => {
            // O split já foca o 1º valor sozinho.
            if (modal.querySelector('input[data-split-amount]')) return;

            const initial = modal.querySelector('[data-pdv-press="checkout-all"][data-checked]')
                ?? modal.querySelector('#pdv-cash-received-input')
                ?? modal.querySelector('[data-pdv-method][data-checked]');
            if (initial && window.matchMedia('(pointer: fine)').matches) {
                initial.focus({ preventScroll: true });
            } else {
                modal.focus({ preventScroll: true });
            }
        }, 60);
    },

    _trackCheckoutFocus(el) {
        if (el.closest('[data-pdv-focus-guide]')) {
            this.checkoutFocusLabel = 'Próximo campo';
            return;
        }
        if (el.hasAttribute('data-pdv-modal')) {
            this.checkoutFocusLabel = 'Escolha um campo ou use Próximo campo';
            return;
        }
        this._checkoutLastFocused = el;
        const isField = el.matches('input, textarea, select');
        const label = el.labels?.[0] ?? (isField ? el.closest('[data-flux-field]')?.querySelector(':scope > [data-flux-label]') : null);
        const copy = (label ?? el).cloneNode(true);
        copy.querySelectorAll('kbd').forEach((kbd) => kbd.remove());
        const labelledBy = (el.getAttribute('aria-labelledby') || '').split(/\s+/)
            .map((id) => document.getElementById(id)?.textContent.trim()).filter(Boolean).join(' ');
        this.checkoutFocusLabel = el.getAttribute('aria-label') || labelledBy || (label || !isField
            ? copy.textContent.trim().replace(/\s+/g, ' ') : el.getAttribute('placeholder')) || 'Campo de pagamento';
        requestAnimationFrame(() => {
            if (el.isConnected && document.activeElement === el) el.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        });
    },

    // Avança o foco sem clicar: receber ou fechar continua exigindo confirmação explícita.
    advanceCheckoutFocus(modal) {
        const fields = [...modal.querySelectorAll('[data-pdv-checkout-fields] :is(input, textarea, select, button, ui-radio, ui-checkbox, ui-switch)')]
            .filter((el) => el.tabIndex >= 0 && !el.disabled && !el.readOnly && !el.closest('[disabled], [aria-disabled="true"], [data-disabled]') && el.getClientRects().length);
        const current = fields.indexOf(this._checkoutLastFocused);
        const next = current < 0 ? fields[0] : fields[current + 1];
        const target = next ?? modal.querySelector('#pdv-confirm-order-btn:not([disabled])');
        target?.focus();
        if (target?.matches('input:not([type=checkbox]):not([type=radio])')) target.select();
    },

    toggleSidebar() {
        this.sidebarHidden = !this.sidebarHidden;
        localStorage.setItem('pdv_sidebar_hidden', this.sidebarHidden ? '1' : '0');
        this._applySidebarState();
    },

    _applySidebarState() {
        document.body.classList.toggle('pdv-fullscreen', this.sidebarHidden);
    },

    // Auto-abre o carrinho em tela cheia (mobile) ao concluir pedido,
    // auto-fecha ao sair da tela de sucesso (ex: "Novo pedido").
    watchPdvStep(step) {
        if (step === 'success' && this._prevPdvStep !== 'success') {
            this.mobileCartOpen = true;
        } else if (this._prevPdvStep === 'success' && step !== 'success') {
            this.mobileCartOpen = false;
        }
        this._prevPdvStep = step;
    },

    _wire() {
        return this.$wire;
    },

    _focusSearch() {
        requestAnimationFrame(() => {
            const el = document.getElementById('pdv-product-search');
            el?.focus();
            el?.select();
        });
    },

    _focusTableSearch() {
        requestAnimationFrame(() => {
            const el = document.getElementById('pdv-table-search');
            el?.focus();
            el?.select();
        });
    },

    _focusBarcode() {
        requestAnimationFrame(() => {
            document.getElementById('pdv-barcode-input')?.focus();
        });
    },

    openOptionSelector(product) {
        this.selectingProduct = product;
        this.pendingSelections = {};
        this.pendingItemNotes = '';
        product.groups.forEach(group => {
            this.pendingSelections[group.id] = {};
            group.options.forEach(opt => {
                this.pendingSelections[group.id][opt.id] = opt.prefilledQty || 0;
            });
        });

        // Aberto pelo Enter da busca, o foco ficaria no campo e o "1" digitaria lá em vez de
        // marcar a opção: tira o foco do campo pra 1..9 e Enter valerem no seletor.
        if (document.activeElement?.id === 'pdv-product-search') document.activeElement.blur();
    },

    addOrOpenOptionSelector(product, wire) {
        if (product.allFixed) {
            const selections = {};
            product.groups.forEach(group => {
                selections[group.id] = { group_name: group.name, total_qty: group.total_qty, selections: {} };
                group.options.forEach(opt => {
                    if (opt.prefilledQty > 0) {
                        selections[group.id].selections[opt.id] = {
                            name: opt.name, qty: opt.prefilledQty, additional_price: opt.additional_price,
                        };
                    }
                });
            });
            const qty = this.pendingOptionQty || 1;
            this.pendingOptionQty = 1;
            if (qty > 1) {
                wire.addProductWithOptions(product.id, selections, qty);
            } else {
                wire.addProductWithOptions(product.id, selections);
            }
        } else {
            this.openOptionSelector(product);
        }
    },

    getGroupTotal(groupId) {
        const sels = this.pendingSelections[groupId] || {};
        return Object.values(sels).reduce((sum, qty) => sum + (parseInt(qty) || 0), 0);
    },

    clearGroup(group) {
        if (group.fixed || !group.allow_skip) return;
        this.pendingSelections[group.id] = {};
        group.options.forEach(option => { this.pendingSelections[group.id][option.id] = 0; });
    },

    groupSatisfied(group) {
        if (group.fixed) return true;
        const total = this.getGroupTotal(group.id);
        if (group.allow_skip && total === 0) return true;

        return total <= group.total_qty && total >= (group.min_qty || 0);
    },

    canConfirm() {
        if (!this.selectingProduct) return false;
        return this.selectingProduct.groups.every(group => this.groupSatisfied(group));
    },

    getTotalWithOptions() {
        if (!this.selectingProduct) return 0;
        let base = this.selectingProduct.price || 0;
        let extra = 0;
        this.selectingProduct.groups.forEach(group => {
            group.options.forEach(opt => {
                const qty = group.fixed
                    ? (opt.prefilledQty || 0)
                    : (parseInt(this.pendingSelections[group.id]?.[opt.id]) || 0);
                extra += qty * (opt.additional_price || 0);
            });
        });
        return base + extra;
    },

    confirmOptions(wire) {
        if (!this.canConfirm()) return;
        const selections = {};
        this.selectingProduct.groups.forEach(group => {
            selections[group.id] = {
                group_name: group.name,
                total_qty: group.total_qty,
                selections: {},
            };
            group.options.forEach(opt => {
                const qty = group.fixed
                    ? (opt.prefilledQty || 0)
                    : (parseInt(this.pendingSelections[group.id]?.[opt.id]) || 0);
                if (qty > 0) {
                    selections[group.id].selections[opt.id] = {
                        name: opt.name,
                        qty: qty,
                        additional_price: opt.additional_price,
                    };
                }
            });
        });

        const qty = this.pendingOptionQty || 1;
        const itemNotes = (this.pendingItemNotes || '').trim() || null;

        if (qty > 1 || itemNotes !== null) {
            wire.addProductWithOptions(this.selectingProduct.id, selections, qty, itemNotes);
        } else {
            wire.addProductWithOptions(this.selectingProduct.id, selections);
        }

        this.selectingProduct = null;
        this.pendingSelections = {};
        this.pendingItemNotes = '';
        this.pendingOptionQty = 1;
    },
}));
}

// Páginas sem Alpine (ex.: /docs) também carregam o app.js.
if (window.Alpine) {
    registerPdvApp();
} else {
    document.addEventListener('alpine:init', registerPdvApp, { once: true });
}

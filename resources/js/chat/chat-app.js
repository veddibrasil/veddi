// Busca do cardápio: "cafe" acha "Café", "  coxinha " acha "Coxinha".
window.mcNorm = (text) => String(text ?? '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
window.mcMatches = (text, query) => window.mcNorm(text).includes(window.mcNorm(query).trim());

function registerChatApp() {
window.Alpine.data('chatApp', () => ({
    copied: false,
    cepLoading: false,

    formatPhone(v) {
        v = v.replace(/\D/g, '').slice(0, 11);
        if (v.length === 0) return '';
        if (v.length <= 2) return '(' + v;
        if (v.length <= 6) return '(' + v.slice(0,2) + ') ' + v.slice(2);
        if (v.length <= 10) return '(' + v.slice(0,2) + ') ' + v.slice(2,6) + '-' + v.slice(6);
        return '(' + v.slice(0,2) + ') ' + v.slice(2,7) + '-' + v.slice(7);
    },

    formatCep(v) {
        v = v.replace(/\D/g, '').slice(0, 8);
        return v.length > 5 ? v.slice(0,5) + '-' + v.slice(5) : v;
    },

    formatCpf(v) {
        v = v.replace(/\D/g, '').slice(0, 11);
        if (v.length <= 3) return v;
        if (v.length <= 6) return v.slice(0,3) + '.' + v.slice(3);
        if (v.length <= 9) return v.slice(0,3) + '.' + v.slice(3,6) + '.' + v.slice(6);
        return v.slice(0,3) + '.' + v.slice(3,6) + '.' + v.slice(6,9) + '-' + v.slice(9);
    },

    optionQty: 1,
    repeatPrompt: null,

    openOptionSelector(product) {
        this.repeatPrompt = null;
        this.selectingProduct = product;
        this.optionQty = 1;
        this.pendingSelections = {};
        product.groups.forEach(group => {
            this.pendingSelections[group.id] = {};
            group.options.forEach(opt => {
                this.pendingSelections[group.id][opt.id] = opt.prefilledQty || 0;
            });
        });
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
            wire.addToCartWithOptions(product.id, selections);
        } else if (product.lastChoice) {
            this.repeatPrompt = product;
        } else {
            this.openOptionSelector(product);
        }
    },

    repeatLastChoice(wire) {
        if (!this.repeatPrompt) return;
        wire.repeatLastCartItem(this.repeatPrompt.id);
        this.repeatPrompt = null;
    },

    changeOptionQty(delta) {
        this.optionQty = Math.min(99, Math.max(1, this.optionQty + delta));
    },

    getGroupTotal(groupId) {
        const sels = this.pendingSelections[groupId] || {};
        return Object.values(sels).reduce((sum, qty) => sum + (parseInt(qty) || 0), 0);
    },

    incrementOption(group, option) {
        if (this.getGroupTotal(group.id) >= group.total_qty) return;
        if (option.max_qty && (this.pendingSelections[group.id]?.[option.id] || 0) >= option.max_qty) return;

        const wasSatisfied = this.getGroupTotal(group.id) >= (group.min_qty || 0);

        if (!this.pendingSelections[group.id]) this.pendingSelections[group.id] = {};
        this.pendingSelections[group.id][option.id] = (this.pendingSelections[group.id]?.[option.id] || 0) + 1;

        const nowSatisfied = this.getGroupTotal(group.id) >= (group.min_qty || 0);
        if (nowSatisfied && !wasSatisfied) {
            this.scrollToNextGroup(group.id);
        }
    },

    decrementOption(group, option) {
        if ((this.pendingSelections[group.id]?.[option.id] || 0) > 0) {
            this.pendingSelections[group.id][option.id]--;
        }
    },

    clearGroup(group) {
        this.pendingSelections[group.id] = {};
        group.options.forEach(opt => { this.pendingSelections[group.id][opt.id] = 0; });
        this.scrollToNextGroup(group.id);
    },

    scrollToNextGroup(currentGroupId) {
        if (!this.selectingProduct) return;
        const groups = this.selectingProduct.groups;
        const idx = groups.findIndex(g => g.id === currentGroupId);
        const next = groups.slice(idx + 1).find(g => !g.fixed && this.getGroupTotal(g.id) < (g.min_qty || 0));
        if (!next) return;

        this.$nextTick(() => {
            document.getElementById('option-group-' + next.id)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    },

    groupSatisfied(group) {
        if (group.fixed) return true;
        const total = this.getGroupTotal(group.id);
        if (group.allow_skip && total === 0) return true;

        return total <= group.total_qty && total >= (group.min_qty || 0);
    },

    // Item sem preço final não entra no carrinho (o servidor recusa também): sem isso, um produto de
    // preço 0 cujo grupo tem mínimo 0 virava um item de R$ 0,00 sem nenhuma escolha.
    canConfirm() {
        if (!this.selectingProduct) return false;

        return this.selectingProduct.groups.every(group => this.groupSatisfied(group))
            && this.getTotalWithOptions() > 0;
    },

    confirmHint() {
        if (!this.selectingProduct || this.canConfirm()) return '';

        const pending = this.selectingProduct.groups.find(group => !this.groupSatisfied(group));
        if (pending) {
            const min = pending.min_qty || 1;
            return 'Escolha ' + (min > 1 ? 'pelo menos ' + min + ' opções' : 'uma opção') + ' em "' + pending.name + '".';
        }

        return 'Escolha ao menos uma opção para continuar.';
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
        wire.addToCartWithOptions(this.selectingProduct.id, selections, this.optionQty);
        this.selectingProduct = null;
        this.optionQty = 1;
        this.pendingSelections = {};
    },

    async lookupCep(cep, wire) {
        const digits = cep.replace(/\D/g, '');
        if (digits.length !== 8) return;
        this.cepLoading = true;
        try {
            const res = await fetch('https://viacep.com.br/ws/' + digits + '/json/');
            const data = await res.json();
            if (!data.erro) {
                if (data.logradouro) wire.set('address', data.logradouro);
                if (data.bairro) wire.set('neighborhood', data.bairro);
                if (data.localidade) wire.set('city', data.localidade);
            }
            // Só se a pessoa ainda estiver no CEP: número quando achou a rua, senão a rua.
            if (document.activeElement?.id === 'addr-cep') {
                document.getElementById(data.logradouro ? 'addr-number' : 'addr-street')?.focus();
            }
        } catch(e) {}
        this.cepLoading = false;
    },
}));
}

// Páginas sem Alpine (ex.: /docs) também carregam o app.js.
if (window.Alpine) {
    registerChatApp();
} else {
    document.addEventListener('alpine:init', registerChatApp, { once: true });
}

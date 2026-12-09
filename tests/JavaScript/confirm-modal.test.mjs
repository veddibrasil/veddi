import assert from 'node:assert/strict';
import test from 'node:test';

import {
    buildConfirmConfig,
    inferConfirmVariant,
    splitConfirmMessage,
} from '../../resources/js/admin/confirm-modal-helpers.js';

test('splitConfirmMessage separa pergunta e contexto', () => {
    const result = splitConfirmMessage('Excluir este item? Os dados não podem ser recuperados.');
    assert.equal(result.title, 'Excluir este item?');
    assert.equal(result.message, 'Os dados não podem ser recuperados.');
});

test('splitConfirmMessage mantém mensagem simples apenas como título', () => {
    const result = splitConfirmMessage('Remover esta impressora?');
    assert.equal(result.title, 'Remover esta impressora?');
    assert.equal(result.message, '');
});

test('inferConfirmVariant respeita variante explícita e infere danger/warning/primary', () => {
    assert.equal(inferConfirmVariant({ explicitVariant: 'warning', title: 'Excluir?' }), 'warning');
    assert.equal(inferConfirmVariant({ buttonVariant: 'danger', title: 'Continuar?' }), 'danger');
    assert.equal(inferConfirmVariant({ className: '!text-red-600', title: 'Continuar?' }), 'danger');
    assert.equal(inferConfirmVariant({ title: 'Remover linha da ficha?' }), 'danger');
    assert.equal(inferConfirmVariant({ title: 'Substituir ficha técnica?' }), 'warning');
    assert.equal(inferConfirmVariant({ title: 'Confirmar pagamento recebido?' }), 'primary');
});

test('buildConfirmConfig combina atributos explícitos e suporta wire:confirm.prompt', () => {
    const standard = buildConfirmConfig({
        rawMessage: 'Todos os itens serão removidos.',
        title: 'Limpar carrinho?',
        actionLabel: 'Limpar carrinho',
        variant: 'danger',
    });

    assert.deepEqual(standard, {
        title: 'Limpar carrinho?',
        message: 'Todos os itens serão removidos.',
        confirmLabel: 'Limpar carrinho',
        cancelLabel: 'Cancelar',
        variant: 'danger',
        promptExpected: null,
    });

    const promptCfg = buildConfirmConfig({
        rawMessage: 'Digite EXCLUIR para confirmar.|EXCLUIR',
        shouldPrompt: true,
        title: 'Excluir conta?',
        variant: 'danger',
    });

    assert.equal(promptCfg.title, 'Excluir conta?');
    assert.equal(promptCfg.message, 'Digite EXCLUIR para confirmar.');
    assert.equal(promptCfg.promptExpected, 'EXCLUIR');
});

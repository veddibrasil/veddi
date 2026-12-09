const DANGER_KEYWORDS = /^(excluir|remover|apagar|descartar|estornar|desativar|desligar|inativar|arquivar|limpar|desconectar|cancelar)\b/i;
const WARNING_KEYWORDS = /^(voltar|desfazer|substituir|trocar|abrir rascunho|sair|este pedido já passou|você conferiu que o valor não)/i;

/**
 * Divide uma mensagem única em título e descrição quando houver pergunta seguida de contexto.
 */
export function splitConfirmMessage(rawMessage) {
    const text = String(rawMessage ?? '').replaceAll('\\n', '\n').trim();
    if (!text) {
        return { title: '', message: '' };
    }

    const questionIdx = text.indexOf('?');
    if (questionIdx > 0 && questionIdx < text.length - 1) {
        const title = text.slice(0, questionIdx + 1).trim();
        const message = text.slice(questionIdx + 1).trim();
        if (title && message) {
            return { title, message };
        }
    }

    return { title: text, message: '' };
}

/**
 * Infere variante visual (danger, warning, primary) quando não declarada explicitamente.
 */
export function inferConfirmVariant({ explicitVariant, buttonVariant, className, title, message }) {
    if (explicitVariant === 'danger' || explicitVariant === 'warning' || explicitVariant === 'primary') {
        return explicitVariant;
    }

    if (buttonVariant === 'danger' || /\b!?text-red-\d{3}\b/.test(className ?? '')) {
        return 'danger';
    }

    const combined = `${title ?? ''} ${message ?? ''}`.trim();
    if (DANGER_KEYWORDS.test(combined)) {
        return 'danger';
    }
    if (WARNING_KEYWORDS.test(combined)) {
        return 'warning';
    }

    return 'primary';
}

/**
 * Monta a configuração normalizada do modal de confirmação a partir de um elemento ou payload.
 */
export function buildConfirmConfig({
    rawMessage = '',
    shouldPrompt = false,
    title = '',
    actionLabel = '',
    cancelLabel = '',
    variant = '',
    buttonVariant = '',
    className = '',
} = {}) {
    let promptExpected = null;
    let bodyText = String(rawMessage ?? '').replaceAll('\\n', '\n').trim();

    if (shouldPrompt) {
        const parts = bodyText.split('|');
        bodyText = (parts[0] ?? '').trim();
        promptExpected = (parts[1] ?? '').trim() || null;
    }

    let resolvedTitle = String(title ?? '').trim();
    let resolvedMessage = bodyText;

    if (!resolvedTitle) {
        const split = splitConfirmMessage(bodyText);
        resolvedTitle = split.title;
        resolvedMessage = split.message;
    }

    const resolvedVariant = inferConfirmVariant({
        explicitVariant: String(variant ?? '').trim(),
        buttonVariant,
        className,
        title: resolvedTitle,
        message: resolvedMessage,
    });

    return {
        title: resolvedTitle || 'Confirmar ação?',
        message: resolvedMessage,
        confirmLabel: String(actionLabel ?? '').trim() || 'Confirmar',
        cancelLabel: String(cancelLabel ?? '').trim() || 'Cancelar',
        variant: resolvedVariant,
        promptExpected,
    };
}

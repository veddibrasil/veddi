// Trava do botão de imprimir: o mesmo cupom (pedido + estação) não sai de novo enquanto o
// envio anterior está em andamento nem nos 15 s seguintes. Maringá (21/12): dois cliques
// com 3 s de intervalo imprimiram o mesmo pedido duas vezes na cozinha. Vale por aba; a
// reimpressão de propósito continua possível depois da janela.

export const REPRINT_GUARD_MS = 15000;

const IN_FLIGHT = Number.POSITIVE_INFINITY;

export function createPrintGuard({ now = () => Date.now(), windowMs = REPRINT_GUARD_MS } = {}) {
    const last = new Map();

    return {
        /**
         * 0 = pode imprimir (e o cupom fica "em andamento"); senão, quantos ms faltam
         * (Infinity = o envio anterior ainda não terminou).
         */
        tryStart(key) {
            const previous = last.get(key);

            if (previous === IN_FLIGHT) {
                return IN_FLIGHT;
            }

            if (previous !== undefined) {
                const elapsed = now() - previous;

                if (elapsed < windowMs) {
                    return windowMs - elapsed;
                }
            }

            last.set(key, IN_FLIGHT);

            return 0;
        },

        /** Papel enviado: a janela de 15 s conta a partir daqui. */
        finish(key) {
            last.set(key, now());
        },

        /** Não imprimiu (sem impressora, QZ fora): libera tentar de novo na hora. */
        release(key) {
            last.delete(key);
        },
    };
}

export function guardMessage(remainingMs) {
    if (!Number.isFinite(remainingMs)) {
        return 'Este cupom já está sendo impresso. Aguarde.';
    }

    return `Este cupom acabou de ser impresso. Para imprimir de novo, aguarde ${Math.ceil(remainingMs / 1000)} s.`;
}

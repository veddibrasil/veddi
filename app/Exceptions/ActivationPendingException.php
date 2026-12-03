<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Pagamento da ativação ainda sem desfecho conhecido (em análise no Asaas ou resposta perdida): cobrar de
 * novo agora poderia cobrar duas vezes. A mensagem é a que o cliente vê.
 */
class ActivationPendingException extends RuntimeException {}

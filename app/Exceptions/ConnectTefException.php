<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Falha na API do ConnectTEF. `code` é o `erro.codigo` da resposta (ex.: SMARTPOS_NAO_ENCONTRADO)
 * ou CONEXAO/HTTP_<status> quando não há corpo. O corpo da requisição nunca entra na mensagem.
 */
class ConnectTefException extends RuntimeException
{
    public function __construct(
        public readonly string $codigo,
        string $message,
        public readonly int $httpStatus = 0,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }
}

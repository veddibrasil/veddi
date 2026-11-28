<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Evento do ConnectTEF que não pode ser aplicado (referência desconhecida, documento de outra
 * empresa, estorno ainda não tratado). Não é retentado: fica no log de eventos com o motivo.
 */
class CardTerminalEventRejected extends RuntimeException {}

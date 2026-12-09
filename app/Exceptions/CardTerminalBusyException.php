<?php

namespace App\Exceptions;

/** A maquininha já está com outra cobrança (PDV e totem podem dividir a mesma). Nada foi enviado a ela. */
class CardTerminalBusyException extends PdvPaymentException
{
    public function __construct()
    {
        parent::__construct('A maquininha está com outra cobrança em andamento. Aguarde ela terminar.');
    }
}

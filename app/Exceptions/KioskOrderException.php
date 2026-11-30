<?php

namespace App\Exceptions;

use DomainException;

/** Regra do totem violada (fechado, forma indisponível, limite, CPF). A mensagem é segura para a tela do cliente. */
class KioskOrderException extends DomainException {}

<?php

namespace App\Exceptions\Finance;

use RuntimeException;

/** Regra de negócio do financeiro violada (módulo inativo, mês fechado, baixa maior que o saldo...). */
class FinanceException extends RuntimeException {}

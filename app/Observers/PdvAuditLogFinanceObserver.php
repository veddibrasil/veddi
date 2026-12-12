<?php

namespace App\Observers;

use App\Models\PdvAuditLog;
use App\Services\Finance\CashFinanceService;
use App\Services\Finance\PaymentReceivableService;

/** Sangria, suprimento e fechamento do caixa viram transferências e quebra no financeiro. Nunca derruba o caixa. */
class PdvAuditLogFinanceObserver
{
    public function created(PdvAuditLog $log): void
    {
        if (! in_array($log->action, ['cash_withdrawal', 'cash_supply', 'cash_closed'], true)
            || ! PaymentReceivableService::enabledFor((int) $log->company_id)) {
            return;
        }

        PaymentReceivableService::safely(fn () => app(CashFinanceService::class)->handle($log));
    }
}

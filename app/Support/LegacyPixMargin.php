<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;

/**
 * Margem que a plataforma cobrava sobre o PIX via Vindi. Não é mais cobrada; os relatórios do
 * super admin somam só o que foi retido nos pagamentos antigos.
 */
class LegacyPixMargin
{
    /** Pagamentos anteriores à coluna platform_fee não têm o valor gravado. */
    private const RATE_BEFORE_SPLIT_COLUMNS = 0.0014;

    /** @param  Builder  $paidPix  consulta de payments (PIX Vindi pagos) com join em orders */
    public static function sum(Builder $paidPix): float
    {
        // platform_fee gravado inclui a comissão do plano da época, já contada em orders.fee.
        return round((float) $paidPix->selectRaw(
            'SUM(CASE
                WHEN payments.platform_fee IS NULL THEN payments.amount * ?
                WHEN payments.platform_fee > COALESCE(orders.fee, 0) THEN payments.platform_fee - COALESCE(orders.fee, 0)
                ELSE 0
            END) as margin',
            [self::RATE_BEFORE_SPLIT_COLUMNS],
        )->value('margin'), 2);
    }
}

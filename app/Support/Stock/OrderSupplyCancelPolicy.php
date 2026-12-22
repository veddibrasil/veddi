<?php

namespace App\Support\Stock;

use App\Models\Order;
use App\Support\Modules\ModuleAccess;

class OrderSupplyCancelPolicy
{
    public const ALWAYS_KEEP_STATUSES = ['ready', 'out_for_delivery', 'delivered'];

    public const DEFAULT_KEEP_STATUSES = ['preparing', 'ready', 'out_for_delivery', 'delivered'];

    /**
     * Indica se o cancelamento manual deve perguntar ao operador "Já foi produzido?".
     */
    public static function requiresProductionPrompt(Order $order): bool
    {
        $company = $order->company;

        if (! $company || ! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
            return false;
        }

        if ($order->branch_id && ! app(ModuleAccess::class)->has((int) $order->branch_id, 'stock')) {
            return false;
        }

        if (in_array($order->status, self::ALWAYS_KEEP_STATUSES, true)) {
            return false;
        }

        return $order->status === 'preparing'
            || ($order->status === 'paid' && ($order->order_type === 'pdv' || $order->production_sent_at !== null || $order->kiosk_released_at !== null))
            || ($order->status === 'pending' && $order->production_sent_at !== null);
    }

    /**
     * Regra automática (sem interação do operador) para manter ou devolver insumos ao cancelar/estornar.
     */
    public static function defaultKeepOnCancel(?Order $order, ?string $previousStatus = null): bool
    {
        $status = $previousStatus ?? $order?->status;

        if (in_array($status, self::DEFAULT_KEEP_STATUSES, true)) {
            return true;
        }

        if ($order && ($order->production_sent_at !== null || $order->kiosk_released_at !== null)) {
            return true;
        }

        return false;
    }
}

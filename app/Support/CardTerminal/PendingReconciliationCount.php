<?php

namespace App\Support\CardTerminal;

use App\Models\Company;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;

/**
 * Conta as pendências de conciliação da maquininha visíveis para o usuário na empresa atual
 * (mesmos critérios de CardChargeReconciliation), para exibir badge no menu lateral.
 */
class PendingReconciliationCount
{
    private const IDLE_SPLIT_MINUTES = 10;

    public static function for(?Company $company, ?User $user): int
    {
        if (! $company || ! $company->pdv_module_enabled) {
            return 0;
        }

        $lockedBranchId = $user?->lockedBranchId($company);
        $orderScope = fn ($order) => $order->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId));

        $pendingCharges = Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereHas('order', $orderScope)
            ->count();

        $mismatches = Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'paid')
            ->where('terminal_status', Payment::TERMINAL_AMOUNT_MISMATCH)
            ->whereHas('order', $orderScope)
            ->count();

        $approvedAfterCancel = Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'paid')
            ->where('terminal_status', 'needs_review')
            ->where(fn ($q) => $q->whereNull('terminal_message')->orWhere('terminal_message', '!=', Payment::TERMINAL_RECONCILED_MANUALLY))
            ->whereHas('order', fn ($order) => $orderScope($order)->whereIn('status', ['cancelled', 'refunded']))
            ->count();

        $incompleteSplits = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('order_type', 'pdv')
            ->where('status', 'awaiting_payment')
            ->where('payment_method', 'split')
            ->whereHas('payments', fn ($payment) => $payment->where('payment_gateway', 'connecttef')->where('status', 'paid'))
            ->whereDoesntHave('payments', fn ($payment) => $payment->where('status', 'pending'))
            ->whereDoesntHave('payments', fn ($payment) => $payment->where('updated_at', '>', now()->subMinutes(self::IDLE_SPLIT_MINUTES)))
            ->count();

        return $pendingCharges + $mismatches + $approvedAfterCancel + $incompleteSplits;
    }
}

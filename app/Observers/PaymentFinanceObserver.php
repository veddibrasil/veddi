<?php

namespace App\Observers;

use App\Jobs\PostPaymentToFinanceJob;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Finance\PaymentReceivableService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Ponto único do financeiro para pagamento: `Payment` vira `paid` em muitos lugares (webhooks, PDV,
 * totem, maquininha), mas todos passam por `saved`. Pago -> lança recebível; deixou de estar pago
 * (estorno/cancelamento) -> desfaz. Empresa sem o módulo: uma checagem em cache e nada mais.
 */
class PaymentFinanceObserver
{
    public function saved(Payment $payment): void
    {
        if (! $payment->order_id || ! ($payment->wasRecentlyCreated || $payment->wasChanged('status'))) {
            return;
        }

        $wasPaid = ($payment->getPrevious()['status'] ?? null) === 'paid';

        if ($payment->status === 'paid') {
            $reverse = false;
        } elseif ($wasPaid) {
            $reverse = true;
        } else {
            return;
        }

        if (! $this->financeEnabled($payment->order_id)) {
            return;
        }

        // Fila `sync` (local/testes) rodaria o job dentro do webhook e propagaria a exceção: aqui o financeiro
        // nunca derruba o pagamento. Em fila de verdade o job repete com espera e registra a falha.
        if (config('queue.default') === 'sync') {
            PaymentReceivableService::safely(fn () => $reverse
                ? app(PaymentReceivableService::class)->reverse($payment)
                : app(PaymentReceivableService::class)->post($payment));

            return;
        }

        try {
            PostPaymentToFinanceJob::dispatch($payment->id, $reverse);
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('Financeiro: job do recebível não enfileirado', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);
        }
    }

    private function financeEnabled(int $orderId): bool
    {
        if (! config('finance.enabled')) {
            return false;
        }

        $companyId = Cache::remember("finance:order-company:{$orderId}", 3600, fn () => Order::withoutGlobalScopes()->whereKey($orderId)->value('company_id'));

        return $companyId && PaymentReceivableService::enabledFor((int) $companyId);
    }
}

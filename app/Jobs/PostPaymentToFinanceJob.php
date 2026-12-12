<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Services\Finance\PaymentReceivableService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Lança (ou desfaz) o recebível de um Payment no financeiro. Roda fora da transação do pagamento:
 * falha aqui nunca derruba pagamento, pedido ou caixa; o job é idempotente e repete com espera.
 */
class PostPaymentToFinanceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public int $paymentId, public bool $reverse = false)
    {
        $this->afterCommit();
    }

    public function handle(PaymentReceivableService $service): void
    {
        $payment = Payment::find($this->paymentId);
        if (! $payment) {
            return;
        }

        $this->reverse ? $service->reverse($payment) : $service->post($payment);
    }

    public function failed(\Throwable $e): void
    {
        Log::channel('payments')->error('Financeiro: recebível do pagamento não lançado', [
            'payment_id' => $this->paymentId,
            'reverse' => $this->reverse,
            'error' => $e->getMessage(),
        ]);
    }
}

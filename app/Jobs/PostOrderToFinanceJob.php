<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\Finance\PaymentReceivableService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Lança (ou desfaz) a venda de um pedido de marketplace no financeiro. Idempotente, repete com espera. */
class PostOrderToFinanceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public int $orderId, public bool $reverse = false)
    {
        $this->afterCommit();
    }

    public function handle(PaymentReceivableService $service): void
    {
        $order = Order::withoutGlobalScopes()->find($this->orderId);
        if (! $order) {
            return;
        }

        $this->reverse ? $service->reverseOrder($order) : $service->postOrder($order);
    }

    public function failed(\Throwable $e): void
    {
        Log::channel('payments')->error('Financeiro: venda do marketplace não lançada', ['order_id' => $this->orderId, 'reverse' => $this->reverse, 'error' => $e->getMessage()]);
    }
}

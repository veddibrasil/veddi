<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\Supply\SupplyStockService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncOrderSuppliesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(public readonly int $orderId) {}

    public function handle(SupplyStockService $service): void
    {
        $order = Order::withoutGlobalScopes()
            ->with(['company', 'branch', 'items.product'])
            ->find($this->orderId);

        if (! $order) {
            return;
        }

        $service->sync($order);
    }

    public function failed(\Throwable $e): void
    {
        Log::channel('stock')->error('SyncOrderSuppliesJob falhou', [
            'order_id' => $this->orderId,
            'error' => $e->getMessage(),
        ]);
    }
}

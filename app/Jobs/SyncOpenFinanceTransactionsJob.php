<?php

namespace App\Jobs;

use App\Models\BankOpenFinanceConnection;
use App\Services\Finance\Bank\OpenFinanceSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncOpenFinanceTransactionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly ?int $connectionId = null)
    {
        $this->onQueue('low');
    }

    public function handle(OpenFinanceSyncService $service): void
    {
        if (! config('finance.open_finance_enabled', false)) {
            return;
        }

        $query = BankOpenFinanceConnection::withoutGlobalScopes()
            ->where('status', BankOpenFinanceConnection::STATUS_ACTIVE);

        if ($this->connectionId !== null) {
            $query->whereKey($this->connectionId);
        }

        $query->chunkById(50, function ($connections) use ($service) {
            foreach ($connections as $conn) {
                $service->syncConnection($conn);
            }
        });

        if ($this->connectionId === null) {
            $service->notifyExpiringConsents();
        }
    }
}

<?php

namespace App\Jobs;

use App\Models\FinanceAccountingPackage;
use App\Services\Finance\Accountant\AccountingPackageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Monta o pacote do contador fora da requisição (docs/plano-modulo-financeiro.md §11.1). */
class BuildAccountingPackageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $packageId) {}

    public function handle(AccountingPackageService $service): void
    {
        $package = FinanceAccountingPackage::withoutGlobalScopes()->find($this->packageId);

        if (! $package || $package->status === FinanceAccountingPackage::STATUS_READY) {
            return;
        }

        $service->build($package);
    }
}

<?php

namespace App\Jobs;

use App\Mail\AccountingPackageReady;
use App\Models\Company;
use App\Models\FinanceAccountingPackage;
use App\Models\User;
use App\Services\Finance\Accountant\AccountantAccessService;
use App\Services\Finance\Accountant\AccountingPackageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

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

        $package->refresh();

        if ($package->isReady()) {
            $this->notifyReady($package);
        }
    }

    /**
     * Avisa quem pediu o pacote e os contadores da empresa. Falha de e-mail nunca desfaz o pacote.
     * E-mail sem anexo e sem valores; o download exige login e escopo da empresa.
     */
    private function notifyReady(FinanceAccountingPackage $package): void
    {
        try {
            $company = Company::findOrFail($package->company_id);

            // Contador = papel `contador` ou tipo da empresa com finance.export (AccountantAccessService).
            $recipients = app(AccountantAccessService::class)->accountants($company);

            if ($package->requested_by && ($requester = User::find($package->requested_by))) {
                $recipients->push($requester);
            }

            foreach ($recipients->filter(fn (User $u) => filled($u->email))->unique('id') as $user) {
                Mail::to($user->email)->queue(new AccountingPackageReady($user, $company, $package));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

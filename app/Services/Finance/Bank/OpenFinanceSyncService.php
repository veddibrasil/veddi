<?php

namespace App\Services\Finance\Bank;

use App\Contracts\OpenFinanceProviderInterface;
use App\Models\BankOpenFinanceConnection;
use App\Models\BankStatementImport;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\FinanceAccount;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sincronização incremental de extrato via Open Finance (M-Fin-2, onda 4).
 * Grava em `bank_transactions` (idempotente por `unique(account_id, external_id)`)
 * e delega conciliação segura ao `BankReconciliationService`.
 */
class OpenFinanceSyncService
{
    public function __construct(
        private readonly OpenFinanceProviderInterface $provider,
        private readonly BankReconciliationService $reconciler,
    ) {}

    public static function enabledFor(int $companyId): bool
    {
        $ids = config('finance.open_finance_company_ids', []);

        return $companyId > 0
            && (bool) config('finance.open_finance_enabled', false)
            && ($ids === [] || in_array($companyId, $ids, true));
    }

    /** @return array{imported: int, auto_reconciled: int, status: string} */
    public function syncConnection(
        BankOpenFinanceConnection $connection,
        ?CarbonInterface $from = null,
        ?CarbonInterface $to = null,
    ): array {
        if ($connection->status === BankOpenFinanceConnection::STATUS_REVOKED) {
            return ['imported' => 0, 'auto_reconciled' => 0, 'status' => 'revoked'];
        }

        if ($connection->consent_expires_at && $connection->consent_expires_at->isPast()) {
            $connection->update(['status' => BankOpenFinanceConnection::STATUS_EXPIRED]);

            return ['imported' => 0, 'auto_reconciled' => 0, 'status' => 'expired'];
        }

        $account = FinanceAccount::withoutGlobalScopes()->findOrFail($connection->finance_account_id);
        $company = Company::withoutGlobalScopes()->findOrFail($connection->company_id);

        if (! $company->hasFinanceModule() || ! self::enabledFor($company->id)) {
            return ['imported' => 0, 'auto_reconciled' => 0, 'status' => 'disabled'];
        }

        $windowFrom = $from ?? ($connection->last_synced_at ? $connection->last_synced_at->copy()->subDays(2) : now()->subDays(30));
        $windowTo = $to ?? now();

        try {
            $lines = $this->provider->fetchTransactions($connection->external_account_id, $windowFrom, $windowTo);
        } catch (Throwable $e) {
            $connection->update([
                'status' => BankOpenFinanceConnection::STATUS_LOGIN_ERROR,
                'last_error' => mb_substr($e->getMessage(), 0, 255),
            ]);

            return ['imported' => 0, 'auto_reconciled' => 0, 'status' => 'error'];
        }

        $newCount = 0;
        if ($lines !== []) {
            $newCount = DB::transaction(function () use ($company, $account, $lines, $windowFrom, $windowTo) {
                $ids = array_column($lines, 'external_id');
                $existing = BankTransaction::withoutGlobalScopes()
                    ->where('account_id', $account->id)
                    ->whereIn('external_id', $ids)
                    ->pluck('external_id')
                    ->flip()
                    ->all();

                $toInsert = array_values(array_filter($lines, fn (array $l) => ! isset($existing[$l['external_id']])));
                if ($toInsert === []) {
                    return 0;
                }

                $hash = hash('sha256', 'open_finance:'.$account->id.':'.implode('|', array_column($toInsert, 'external_id')));
                $import = BankStatementImport::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'account_id' => $account->id,
                    'format' => 'open_finance',
                    'file_hash' => $hash,
                    'file_name' => 'Open Finance '.$windowTo->format('Y-m-d'),
                    'period_start' => $windowFrom->toDateString(),
                    'period_end' => $windowTo->toDateString(),
                    'lines' => count($lines),
                    'new_lines' => count($toInsert),
                    'user_id' => null,
                ]);

                $now = now();
                BankTransaction::withoutGlobalScopes()->insert(array_map(fn (array $l) => [
                    'company_id' => $company->id,
                    'account_id' => $account->id,
                    'import_id' => $import->id,
                    'external_id' => mb_substr((string) $l['external_id'], 0, 120),
                    'posted_at' => $l['posted_at'],
                    'amount' => Money::toDecimal((int) $l['amount_cents']),
                    'memo' => mb_substr((string) $l['memo'], 0, 255),
                    'payee' => $l['payee'] ?? null,
                    'check_number' => null,
                    'status' => 'unmatched',
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $toInsert));

                return count($toInsert);
            });
        }

        $autoReconciled = 0;
        if ($newCount > 0) {
            $autoResult = $this->reconciler->autoMatch($account);
            $autoReconciled = (int) (($autoResult['rule'] ?? 0) + ($autoResult['entries'] ?? 0));
        }

        $connection->update([
            'status' => BankOpenFinanceConnection::STATUS_ACTIVE,
            'last_synced_at' => now(),
            'last_error' => null,
        ]);

        return ['imported' => $newCount, 'auto_reconciled' => $autoReconciled, 'status' => 'ok'];
    }

    public function revoke(BankOpenFinanceConnection $connection): void
    {
        $this->provider->revokeConnection($connection->external_item_id);
        $connection->update(['status' => BankOpenFinanceConnection::STATUS_REVOKED]);
    }

    /** Avisa empresas cujo consentimento Open Finance expira em até 15 dias. */
    public function notifyExpiringConsents(): int
    {
        $expiring = BankOpenFinanceConnection::withoutGlobalScopes()
            ->where('status', BankOpenFinanceConnection::STATUS_ACTIVE)
            ->whereNotNull('consent_expires_at')
            ->whereNull('expiry_notified_at')
            ->where('consent_expires_at', '>', now())
            ->where('consent_expires_at', '<=', now()->addDays(15))
            ->get();

        foreach ($expiring as $conn) {
            CompanyNotification::create([
                'company_id' => $conn->company_id,
                'type' => 'open_finance_expiring',
                'is_admin_only' => true,
                'title' => 'Consentimento Open Finance vence em '.$conn->consent_expires_at->format('d/m/Y'),
                'subtitle' => 'Renove a conexão na tela de Conciliação para manter o extrato automático ativo.',
                'link' => route('admin.finance.reconciliation'),
            ]);
            $conn->update(['expiry_notified_at' => now()]);
        }

        return $expiring->count();
    }
}

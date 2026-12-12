<?php

namespace App\Services\Finance;

use App\Models\Company;
use App\Models\PdvAuditLog;
use App\Support\Money;

/**
 * Caixa físico do PDV no financeiro (docs/plano-modulo-financeiro.md §6.4): a venda em dinheiro já entra
 * na conta `cash:{filial}` pelo PaymentReceivableService; aqui entram sangria, suprimento e quebra.
 *
 * - sangria: transferência caixa -> cofre da filial; suprimento: cofre -> caixa;
 * - fechamento: diferença contado x esperado vira "Quebra de caixa" (falta = saída, sobra = entrada), já baixada;
 * - tudo idempotente pela linha de auditoria do PDV (source_key), e roda fora da tela do caixa.
 */
class CashFinanceService
{
    public function __construct(
        private readonly FinanceLedger $ledger,
        private readonly FinanceSetupService $setup,
    ) {}

    public function handle(PdvAuditLog $log): void
    {
        if (! in_array($log->action, ['cash_withdrawal', 'cash_supply', 'cash_closed'], true) || ! $log->branch_id) {
            return;
        }

        $company = Company::withoutGlobalScopes()->find($log->company_id);
        if (! $company || ! $company->hasFinanceModule()) {
            return;
        }

        $this->setup->ensure($company);
        $cash = $this->setup->cashAccount($company, $log->branch_id);
        $date = $log->created_at ?? now();

        if ($log->action === 'cash_closed') {
            $this->shortage($company, $log, $cash, $date);

            return;
        }

        $amount = Money::toCents($log->amount);
        if ($amount <= 0) {
            return;
        }

        $safe = $this->setup->safeAccount($company, $log->branch_id);
        $withdrawal = $log->action === 'cash_withdrawal';

        $this->ledger->transfer($company, $withdrawal ? $cash : $safe, $withdrawal ? $safe : $cash, $amount, $date, [
            'description' => ($withdrawal ? 'Sangria' : 'Suprimento').($log->reason ? ': '.$log->reason : ''),
            'source_type' => 'pdv_cash',
            'source_id' => $log->id,
            'source_key' => "audit:{$log->id}",
            'user_id' => $log->user_id,
        ]);
    }

    private function shortage(Company $company, PdvAuditLog $log, $cash, $date): void
    {
        $difference = Money::toCents(data_get($log->metadata, 'difference'));
        if ($difference === 0) {
            return;
        }

        $short = $difference < 0;
        $entry = $this->ledger->createEntry($company, [
            'direction' => $short ? 'out' : 'in',
            'description' => ($short ? 'Quebra' : 'Sobra').' de caixa no fechamento',
            'amount' => abs($difference),
            'competence_date' => $date,
            'branch_id' => $log->branch_id,
            'category_id' => $this->setup->categoryId($company->id, $short ? 'admin.cash_shortage' : 'sales.other'),
            'account_id' => $cash->id,
            'source_type' => 'cash_difference',
            'source_key' => "session:{$log->pdv_cash_session_id}",
            'created_by' => $log->user_id,
            'meta' => ['pdv_cash_session_id' => $log->pdv_cash_session_id, 'audit_id' => $log->id],
        ]);

        if ($entry->openCents() > 0) {
            $this->ledger->settle($entry, $cash, $entry->openCents(), $date, ['user_id' => $log->user_id, 'notes' => 'Diferença do fechamento']);
        }
    }
}

<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\CompanyTransaction;
use App\Models\FinanceAccount;
use App\Models\FinancePaymentPosting;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * R6 (docs/plano-modulo-financeiro.md §7.2): confere os pagamentos Vindi pagos nos últimos dias contra o que o
 * sistema deveria ter gravado, e avisa no Discord quando falta algo (webhook perdido, listener que falhou).
 *
 *   1. `CompanyTransaction` (o que a Vindi deve à empresa; base do saldo): toda empresa.
 *   2. Recebível do financeiro (`finance_payment_postings`, ref `payment:{id}`): só empresa com o módulo contratado,
 *      e só pagamento posterior à ativação (a 1ª conta financeira criada); o anterior é do `finance:backfill`.
 *
 * Só loga e alerta, nunca corrige sozinho: reprocessar crédito automaticamente arrisca duplicar. O texto do alerta
 * leva só ids, nunca valor de cliente, telefone ou token.
 */
class VindiReconciliationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(private readonly int $days = 7)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $since = now()->subDays($this->days)->startOfDay();
        $until = now();

        $missingTransactions = 0;
        $missingReceivables = 0;
        $checked = 0;
        $activation = [];

        Payment::query()
            ->where('payment_gateway', 'vindi')
            ->where('status', 'paid')
            ->whereBetween('paid_at', [$since, $until])
            ->orderBy('id')
            ->chunkById(200, function ($payments) use (&$missingTransactions, &$missingReceivables, &$checked, &$activation) {
                foreach ($payments as $payment) {
                    $order = Order::withoutGlobalScopes()->find($payment->order_id);
                    if (! $order) {
                        continue;
                    }

                    $checked++;
                    $companyId = (int) $order->company_id;

                    $hasTransaction = CompanyTransaction::withoutGlobalScopes()
                        ->where('company_id', $companyId)->where('payment_id', $payment->id)->exists();

                    if (! $hasTransaction) {
                        $missingTransactions++;
                        Log::channel('discord')->critical('Reconciliação Vindi: pagamento pago sem CompanyTransaction (saldo da carteira não conta)', [
                            'type' => 'reconciliation',
                            'company_id' => $companyId,
                            'payment_id' => $payment->id,
                            'order_id' => $payment->order_id,
                            'action_needed' => 'Webhook perdido ou falha no crédito; conferir o pagamento na Vindi antes de recriar a transação',
                        ]);
                    }

                    if ($this->missingReceivable($companyId, $payment, $activation)) {
                        $missingReceivables++;
                        Log::channel('discord')->critical('Reconciliação Vindi: pagamento pago sem recebível no financeiro', [
                            'type' => 'reconciliation',
                            'company_id' => $companyId,
                            'payment_id' => $payment->id,
                            'order_id' => $payment->order_id,
                            'action_needed' => 'Listener do financeiro falhou; rodar finance:backfill {empresa} (idempotente)',
                        ]);
                    }
                }
            });

        Log::channel('payments')->info('Reconciliação Vindi concluída', [
            'period' => $since->toDateString().' → '.$until->toDateString(),
            'checked' => $checked,
            'missing_transactions' => $missingTransactions,
            'missing_receivables' => $missingReceivables,
        ]);
    }

    /** @param  array<int, ?string>  $activation  cache por empresa da data de ativação do financeiro */
    private function missingReceivable(int $companyId, Payment $payment, array &$activation): bool
    {
        if (! array_key_exists($companyId, $activation)) {
            $company = Company::withoutGlobalScopes()->find($companyId);
            $activation[$companyId] = $company?->hasFinanceModule()
                ? FinanceAccount::withoutGlobalScopes()->where('company_id', $companyId)->min('created_at')
                : null;
        }

        $since = $activation[$companyId];

        // Módulo desligado, ou ainda sem a base criada (a ativação cria as contas): nada a conferir.
        if ($since === null || $payment->paid_at->lt($since)) {
            return false;
        }

        return ! FinancePaymentPosting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where(fn ($q) => $q->where('ref', "payment:{$payment->id}")->orWhere('ref', 'like', "payment:{$payment->id}:p%"))
            ->exists();
    }

    public function failed(\Throwable $exception): void
    {
        Log::channel('discord')->error('Job de reconciliação Vindi falhou', [
            'type' => 'reconciliation',
            'error' => $exception->getMessage(),
        ]);
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\FinancePaymentPosting;
use App\Models\Payment;
use App\Services\Finance\PaymentReceivableService;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * Lança no financeiro os pagamentos pagos de antes da contratação do módulo (docs/plano-modulo-financeiro.md R3).
 * Idempotente (`finance_payment_postings`): rodar de novo não soma nada; `--dry-run` só conta.
 * Marketplaces (sem Payment) entram quando o pedido é aceito/salvo de novo, não por este comando.
 */
class FinanceBackfill extends Command
{
    protected $signature = 'finance:backfill {company? : Id da empresa; sem ele, todas com o módulo} {--months=13 : Quantos meses para trás} {--dry-run : Só mostra o que seria lançado}';

    protected $description = 'Lança os pagamentos pagos dos últimos meses nos recebíveis do financeiro (idempotente).';

    public function handle(PaymentReceivableService $service): int
    {
        $dry = (bool) $this->option('dry-run');
        $since = now()->subMonths(max(1, (int) $this->option('months')))->startOfDay();

        $companies = Company::withoutGlobalScopes()
            ->when($this->argument('company'), fn ($q, $id) => $q->whereKey((int) $id))
            ->get()
            ->filter(fn (Company $company) => $company->hasFinanceModule());

        if ($companies->isEmpty()) {
            $this->warn('Nenhuma empresa com o módulo financeiro ativo.');

            return self::SUCCESS;
        }

        foreach ($companies as $company) {
            $scanned = $posted = $skipped = $failed = 0;
            $grossCents = 0;

            Payment::query()
                ->whereHas('order', fn ($q) => $q->withoutGlobalScopes()->where('company_id', $company->id))
                ->where('status', 'paid')->where('paid_at', '>=', $since)
                ->orderBy('id')
                ->chunkById(200, function ($payments) use ($service, $company, $dry, &$scanned, &$posted, &$skipped, &$failed, &$grossCents) {
                    foreach ($payments as $payment) {
                        $scanned++;

                        $already = FinancePaymentPosting::withoutGlobalScopes()
                            ->where('company_id', $company->id)->where('payment_id', $payment->id)->whereNull('reversed_at')->exists();
                        if ($already) {
                            $skipped++;

                            continue;
                        }

                        if ($dry) {
                            $posted++;
                            $grossCents += Money::toCents($payment->amount);

                            continue;
                        }

                        try {
                            if ($service->post($payment)) {
                                $posted++;
                                $grossCents += Money::toCents($payment->amount);
                            } else {
                                $skipped++;
                            }
                        } catch (\Throwable $e) {
                            $failed++;
                            $this->error("Empresa {$company->id}, pagamento {$payment->id}: {$e->getMessage()}");
                        }
                    }
                });

            $this->line(sprintf(
                'Empresa %d: %d pagamentos lidos, %d %s (%s), %d já lançados/ignorados, %d falhas.',
                $company->id, $scanned, $posted, $dry ? 'a lançar' : 'lançados', Money::format($grossCents), $skipped, $failed,
            ));
        }

        if ($dry) {
            $this->info('Simulação: nada foi gravado.');
        }

        return self::SUCCESS;
    }
}

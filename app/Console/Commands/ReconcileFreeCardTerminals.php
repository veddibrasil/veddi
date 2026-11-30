<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Company\SubscriptionBillingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReconcileFreeCardTerminals extends Command
{
    protected $signature = 'billing:reconcile-free-card-terminals {--apply : Atualiza as assinaturas no Asaas}';

    protected $description = 'Remove a cobrança legada de maquininhas das assinaturas existentes';

    public function handle(SubscriptionBillingService $billing): int
    {
        $pending = DB::table('card_terminal_billing_reconciliations')->whereNull('reconciled_at');
        $count = (clone $pending)->count();

        if (! $this->option('apply')) {
            $this->info("{$count} assinatura(s) para conferir. Use --apply para atualizar o Asaas.");

            return self::SUCCESS;
        }

        $failed = 0;

        $pending->orderBy('company_id')->chunkById(100, function ($rows) use ($billing, &$failed) {
            foreach ($rows as $row) {
                $company = Company::find($row->company_id);

                if (! $company) {
                    $failed++;
                    $this->error("Empresa {$row->company_id} não encontrada.");

                    continue;
                }

                try {
                    // Uma assinatura criada após a remoção já usa os preços sem maquininhas.
                    $result = $company->asaas_subscription_id !== $row->subscription_id_at_removal
                        ? 'assinatura substituída'
                        : $billing->reconcileFreeCardTerminals($company);
                    DB::table('card_terminal_billing_reconciliations')
                        ->where('company_id', $row->company_id)
                        ->update(['reconciled_at' => now()]);
                    $this->line("Empresa {$row->company_id}: {$result}.");
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                    $this->error("Empresa {$row->company_id}: {$e->getMessage()}");
                }
            }
        }, 'company_id');

        $this->info("Conferência concluída; {$failed} falha(s). Execute novamente para tentar as pendentes.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

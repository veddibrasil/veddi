<?php

namespace App\Console\Commands;

use App\Services\Sales\SalesNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SalesNotify extends Command
{
    protected $signature = 'sales:notify
        {--weekly : Resumo da semana anterior em vez dos alertas urgentes do dia}
        {--company= : Só esta empresa (id)}';

    protected $description = 'Avisa o administrador (sino do painel) sobre vendas e estoque: alertas urgentes do dia ou resumo semanal.';

    public function handle(SalesNotifier $notifier): int
    {
        $weekly = (bool) $this->option('weekly');
        $companyId = $this->option('company') ? (int) $this->option('company') : null;
        $companies = $notifier->companies($weekly ? 14 : 28, $companyId);
        $created = 0;
        $failed = 0;

        // Best effort: falha de uma empresa não impede os avisos das demais.
        foreach ($companies as $company) {
            try {
                $created += $weekly ? $notifier->weekly($company) : $notifier->daily($company);
            } catch (Throwable $e) {
                $failed++;
                Log::warning('Vendas: falha ao gerar avisos do sino', [
                    'company_id' => $company->id,
                    'weekly' => $weekly,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Alertas de estoque baixo: roda só no diário (não faz sentido no semanal).
        if (! $weekly) {
            $stockCompanies = $notifier->stockCompanies($companyId);

            foreach ($stockCompanies as $company) {
                // Empresa já processada acima: só adiciona o stock se ela não entrou no loop de vendas.
                if ($companies->contains('id', $company->id)) {
                    continue;
                }

                try {
                    $created += $notifier->stockLow($company);
                } catch (Throwable $e) {
                    $failed++;
                    Log::warning('Estoque: falha ao gerar alertas de item abaixo do mínimo', [
                        'company_id' => $company->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Empresas que já estavam no loop de vendas também recebem o alerta de estoque.
            foreach ($companies as $company) {
                try {
                    $created += $notifier->stockLow($company);
                } catch (Throwable $e) {
                    $failed++;
                    Log::warning('Estoque: falha ao gerar alertas de item abaixo do mínimo', [
                        'company_id' => $company->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->info(sprintf('%d empresa(s) verificada(s), %d aviso(s) criado(s), %d falha(s).', $companies->count(), $created, $failed));

        // Falha de qualquer empresa marca a execução como falha (agendador/monitoramento enxergam).
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

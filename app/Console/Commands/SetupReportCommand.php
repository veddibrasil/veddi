<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Company\SetupProgress;
use Illuminate\Console\Command;

/** Onde as empresas param no guia de configuração (abandono por passo). */
class SetupReportCommand extends Command
{
    protected $signature = 'onboarding:setup-report {--all : Inclui as empresas anteriores ao guia}';

    protected $description = 'Conta as empresas pelo primeiro passo obrigatório pendente do guia de configuração';

    public function handle(SetupProgress $progress): int
    {
        $total = 0;
        $ready = 0;
        $stoppedAt = [];

        Company::query()
            ->where('active', true)
            ->when(! $this->option('all'), fn ($query) => $query->whereNotNull('setup_state'))
            ->chunkById(100, function ($companies) use ($progress, &$total, &$ready, &$stoppedAt) {
                foreach ($companies as $company) {
                    $total++;
                    $pending = collect($progress->steps($company))->first(fn (array $step) => $step['required'] && ! $step['done']);

                    if ($pending === null) {
                        $ready++;

                        continue;
                    }

                    $stoppedAt[$pending['title']] = ($stoppedAt[$pending['title']] ?? 0) + 1;
                }
            });

        $this->info("Empresas: {$total} | prontas: {$ready}");

        if ($stoppedAt !== []) {
            arsort($stoppedAt);
            $this->table(['Parada no passo', 'Empresas'], collect($stoppedAt)->map(fn ($count, $title) => [$title, $count])->values()->all());
        }

        return self::SUCCESS;
    }
}

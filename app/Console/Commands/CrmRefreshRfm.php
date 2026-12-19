<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Crm\CrmAccess;
use App\Services\Crm\CustomerProfileService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CrmRefreshRfm extends Command
{
    protected $signature = 'crm:refresh-rfm {company? : id da empresa}';

    protected $description = 'Recalcula estatísticas e segmento RFM dos clientes (só empresas com CRM liberado).';

    public function handle(CustomerProfileService $profiles): int
    {
        $companies = Company::query()
            ->where('active', true)
            ->when($this->argument('company'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->get();

        foreach ($companies as $company) {
            if (! CrmAccess::enabledFor($company)) {
                continue;
            }

            try {
                $segmented = $profiles->refreshCompany($company->id);
                $this->line("Empresa {$company->id}: {$segmented} clientes com segmento.");
            } catch (Throwable $e) {
                Log::error('CRM: falha ao recalcular RFM', ['company_id' => $company->id, 'error' => class_basename($e)]);
            }
        }

        return self::SUCCESS;
    }
}

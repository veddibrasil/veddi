<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\FiscalTemplateApplication;
use App\Models\Product;
use App\Models\Scopes\CompanyScope;
use App\Services\Fiscal\FiscalNoteService;
use App\Support\Fiscal\IbscbsNcmDefaults;
use App\Support\Fiscal\ProductFiscalProfile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Preenche CST e cClassTrib de IBS/CBS (NT 2025.002) a partir do NCM dos produtos que ainda
 * não têm classificação preenchida. Nunca sobrescreve valores existentes e registra histórico
 * em fiscal_template_applications para permitir reversão.
 */
class BackfillFiscalIbscbs extends Command
{
    protected $signature = 'fiscal:backfill-ibscbs {company? : ID da empresa (opcional; omite para todas com módulo fiscal)} {--dry-run : Simula sem gravar alterações}';

    protected $description = 'Preenche CST e cClassTrib de IBS/CBS pelo NCM em produtos ainda sem classificação (NT 2025.002).';

    public function handle(): int
    {
        $companyId = $this->argument('company');
        $dryRun = (bool) $this->option('dry-run');

        $companies = Company::withoutGlobalScopes()
            ->where('fiscal_notes_enabled', true)
            ->when($companyId !== null, fn ($q) => $q->whereKey((int) $companyId))
            ->orderBy('id')
            ->get(['id', 'name']);

        if ($companies->isEmpty()) {
            $this->info('Nenhuma empresa com módulo fiscal ativo encontrada.');

            return self::SUCCESS;
        }

        $totalUpdated = 0;

        foreach ($companies as $company) {
            $updated = $this->processCompany($company, $dryRun);
            $totalUpdated += $updated;
            $label = $dryRun ? '[dry-run] seria(m) atualizado(s)' : 'atualizado(s)';
            $this->line("Empresa #{$company->id} ({$company->name}): {$updated} produto(s) {$label}.");
        }

        $this->info("Total: {$totalUpdated} produto(s).");

        return self::SUCCESS;
    }

    private function processCompany(Company $company, bool $dryRun): int
    {
        $products = Product::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->orderBy('id')
            ->get(['id', 'name', 'fiscal_data']);

        $changes = [];

        foreach ($products as $product) {
            $before = is_array($product->fiscal_data) ? $product->fiscal_data : [];
            $hasCst = ProductFiscalProfile::filled($before['ibs_cbs_cst'] ?? null);
            $hasClass = ProductFiscalProfile::filled($before['ibs_cbs_class_trib'] ?? null);

            if ($hasCst && $hasClass) {
                continue;
            }

            $ncm = ProductFiscalProfile::filled($before['ncm'] ?? null)
                ? (string) $before['ncm']
                : FiscalNoteService::NFCE_CONSUMER_FALLBACK['ncm'];
            $suggested = IbscbsNcmDefaults::resolve($ncm);

            $after = $before;
            if (! $hasCst) {
                $after['ibs_cbs_cst'] = $suggested['ibs_cbs_cst'];
            }
            if (! $hasClass) {
                $after['ibs_cbs_class_trib'] = $suggested['ibs_cbs_class_trib'];
            }

            $changes[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'before' => $before,
                'after' => $after,
            ];
        }

        if ($changes === [] || $dryRun) {
            return count($changes);
        }

        DB::transaction(function () use ($company, $changes) {
            foreach ($changes as $change) {
                Product::withoutGlobalScope(CompanyScope::class)
                    ->where('company_id', $company->id)
                    ->whereKey($change['product_id'])
                    ->update(['fiscal_data' => json_encode($change['after'], JSON_THROW_ON_ERROR)]);
            }

            FiscalTemplateApplication::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'fiscal_template_id' => null,
                'template_name' => 'Padrão IBS/CBS por NCM (NT 2025.002)',
                'user_id' => null,
                'branch_id' => null,
                'target' => 'general',
                'mode' => 'fill',
                'products_count' => count($changes),
                'changes' => $changes,
            ]);
        });

        return count($changes);
    }
}

<?php

namespace App\Services\Finance\Tax;

use App\Exceptions\Finance\FinanceException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\FinanceSettlement;
use App\Models\TaxEstimate;
use App\Models\TaxProfile;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Perfis tributários por CNPJ raiz, estimativa mensal e provisão do imposto como conta a pagar
 * (docs/plano-modulo-financeiro.md §10). Estimativa para planejamento; quem apura e declara é o contador.
 */
class TaxEstimationService
{
    public function __construct(
        private readonly TaxRevenueService $revenue,
        private readonly SimplesEstimator $simples,
        private readonly MeiEstimator $mei,
        private readonly PresumidoEstimator $presumido,
        private readonly FinanceLedger $ledger,
        private readonly FinanceSetupService $setup,
    ) {}

    /**
     * Cria um perfil por CNPJ raiz das filiais (filial sem CNPJ usa o do dono da empresa) e liga cada filial
     * ao perfil. Idempotente: perfil existente não muda de regime; filial já ligada fica onde está.
     *
     * @return \Illuminate\Support\Collection<int, TaxProfile>
     */
    public function ensureProfiles(Company $company): \Illuminate\Support\Collection
    {
        $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->get(['id', 'cnpj']);
        $linked = DB::table('tax_profile_branches')->whereIn('branch_id', $branches->pluck('id'))->pluck('branch_id')->all();
        $ownerRoot = $this->root((string) $company->owner_cpf_cnpj);

        foreach ($branches->whereNotIn('id', $linked) as $branch) {
            $root = $this->root((string) $branch->cnpj) ?: $ownerRoot ?: '00000000';

            $profile = TaxProfile::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'cnpj_root' => $root],
                ['name' => $company->name, 'regime' => 'simples', 'simples_annex' => 'I'],
            );
            DB::table('tax_profile_branches')->insertOrIgnore(['tax_profile_id' => $profile->id, 'branch_id' => $branch->id]);
        }

        return TaxProfile::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('cnpj_root')->get();
    }

    private function root(string $document): string
    {
        $digits = preg_replace('/\D/', '', $document);

        return strlen($digits) === 14 ? substr($digits, 0, 8) : '';
    }

    /**
     * Estima o mês, grava em tax_estimates e (com $provision) mantém o título a pagar do imposto.
     */
    public function estimate(Company $company, TaxProfile $profile, CarbonInterface $month, bool $provision = false): TaxEstimate
    {
        $month = Carbon::instance($month)->startOfMonth();
        $sales = $this->revenue->monthFromOrders($company, $profile, $month);
        $warnings = [];
        $result = ['table_version' => null, 'bracket' => null, 'nominal_rate' => 0.0, 'deduction' => 0, 'effective_rate' => 0.0, 'rbt12' => 0, 'estimated' => 0, 'breakdown' => []];
        $quarterly = 0;

        if ($profile->regime === 'simples') {
            $rbt = $this->revenue->rbt12($company, $profile, $month, $sales['total']);
            $outside = $month->gte(TaxRevenueService::STARTUP_RULE_FROM) && (bool) data_get($profile->ibs_cbs_mode, 'regular', false);
            $calc = $this->simples->estimate($month, $rbt['rbt12'], $sales['total'], $sales['st'], $sales['monophasic'], $profile->simples_annex ?: 'I', $rbt['first_bracket'], $outside);
            $result = ['rbt12' => $rbt['rbt12']] + $calc;
            $warnings = array_merge($rbt['warnings'], $calc['warnings']);

            if ($sales['monophasic'] > 0) {
                $warnings[] = 'Receita monofásica segregada ('.Money::format($sales['monophasic']).'): só vale para empresa varejista (75% da receita a consumidor final) e bebida listada na Lei 13.097/2015. Confirme com o contador.';
            }
        } elseif ($profile->regime === 'mei') {
            $year = $this->revenue->yearToDate($company, $profile, $month);
            $calc = $this->mei->estimate($month, $year, $profile->simples_annex === 'IS');
            $result['table_version'] = $calc['table_version'];
            $result['estimated'] = $sales['total'] > 0 || $year > 0 ? $calc['estimated'] : 0;
            $result['breakdown'] = ['das_mei' => $result['estimated'], 'year_revenue' => $year, 'annual_limit' => $calc['limit']];
            $warnings = $calc['warnings'];
        } elseif ($profile->regime === 'presumido') {
            $quarterRevenue = 0;
            if ($month->month % 3 === 0) {
                for ($i = 0; $i < 3; $i++) {
                    $quarterRevenue += $this->revenue->monthForRbt($company, $profile, $month->copy()->subMonths($i));
                }
            }
            $calc = $this->presumido->estimate($month, $sales['total'], $sales['monophasic'], $quarterRevenue,
                $profile->icms_rate_default !== null ? (float) $profile->icms_rate_default : null, $this->revenue->icmsFromNotes($company, $profile, $month));
            $result['table_version'] = $calc['table_version'];
            $result['estimated'] = $calc['monthly'];
            // icms_notes é só detalhe (parte do ICMS que veio das notas); não soma de novo no total.
            $result['breakdown'] = $calc['breakdown'] + ($calc['icms_from_notes'] !== null ? ['icms_notes' => $calc['icms_from_notes']] : []);
            $quarterly = $calc['quarterly'];
            $warnings = $calc['warnings'];
        } else {
            $warnings[] = 'Lucro Real não é estimado pelo sistema: o cálculo é do contador.';
        }

        if ($profile->cnpj_root === '00000000') {
            $warnings[] = 'Perfil sem CNPJ: confirme o CNPJ da empresa ou das filiais.';
        }

        $attributes = [
            'company_id' => $company->id, 'rbt12' => Money::toDecimal($result['rbt12'] ?? 0), 'bracket' => $result['bracket'],
            'nominal_rate' => $result['nominal_rate'], 'deduction' => Money::toDecimal($result['deduction']), 'effective_rate' => $result['effective_rate'],
            'revenue' => Money::toDecimal($sales['total']), 'revenue_st' => Money::toDecimal($sales['st']), 'revenue_monophasic' => Money::toDecimal($sales['monophasic']),
            'estimated_amount' => Money::toDecimal($result['estimated'] + $quarterly), 'breakdown' => $result['breakdown'] + ($quarterly ? ['quarterly' => $quarterly] : []),
            'warnings' => array_values(array_unique($warnings)), 'table_version' => $result['table_version'], 'computed_at' => now(),
        ];

        // whereDate: o banco pode guardar a coluna date com hora (SQLite nos testes) e a igualdade simples não acharia.
        $estimate = TaxEstimate::withoutGlobalScopes()->where('tax_profile_id', $profile->id)->whereDate('month', $month->toDateString())->first();
        $estimate ? $estimate->update($attributes) : $estimate = TaxEstimate::withoutGlobalScopes()->create($attributes + ['tax_profile_id' => $profile->id, 'month' => $month->toDateString()]);

        if ($provision && in_array($profile->regime, ['simples', 'mei', 'presumido'], true)) {
            $this->provision($company, $profile, $estimate, $result['estimated'], $quarterly);
        }

        $this->syncPaid($estimate);

        return $estimate->fresh();
    }

    /** Título "DAS competência MM/AAAA" com vencimento no dia 20 do mês seguinte (e IRPJ/CSLL do trimestre no Presumido). */
    private function provision(Company $company, TaxProfile $profile, TaxEstimate $estimate, int $monthly, int $quarterly): void
    {
        $month = $estimate->month->copy();
        $label = $month->format('m/Y');
        $monthLabel = $profile->regime === 'presumido' ? 'Impostos' : 'DAS';

        try {
            $this->upsertEntry($company, $profile, $estimate, 'tax:'.$profile->id.':'.$month->format('Ym'), "{$monthLabel} competência {$label} · {$profile->name}",
                $monthly, $month->copy()->addMonth()->day(20), 'deductions.taxes');

            if ($quarterly > 0) {
                $this->upsertEntry($company, $profile, $estimate, 'tax:'.$profile->id.':'.$month->format('Ym').':q', "IRPJ/CSLL trimestre até {$label} · {$profile->name}",
                    $quarterly, $month->copy()->addMonth()->endOfMonth(), 'income_tax.irpj');
            }
        } catch (FinanceException $e) {
            // Mês fechado ou módulo sem contrato: a estimativa fica gravada, só não vira título.
            $estimate->update(['warnings' => array_values(array_unique(array_merge($estimate->warnings ?? [], [$e->getMessage()])))]);
        }
    }

    private function upsertEntry(Company $company, TaxProfile $profile, TaxEstimate $estimate, string $key, string $description, int $amount, CarbonInterface $due, string $categoryKey): void
    {
        $existing = FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'tax_estimate')->where('source_key', $key)->first();

        if ($existing) {
            // Já baixado (total ou parcial) ou cancelado à mão: o lojista mexeu, a estimativa não sobrescreve.
            if ($existing->status === FinanceEntry::STATUS_OPEN || ($existing->status === FinanceEntry::STATUS_CANCELLED && $amount > 0)) {
                if (Money::toCents($existing->amount) !== $amount) {
                    $this->ledger->resizeEntry($existing, $amount);
                }
            }
            $this->linkEntry($estimate, $key === 'tax:'.$profile->id.':'.$estimate->month->format('Ym') ? $existing : null);

            return;
        }

        if ($amount <= 0) {
            return;
        }

        $entry = $this->ledger->createEntry($company, [
            'direction' => 'out', 'description' => $description, 'amount' => $amount,
            'competence_date' => $estimate->month->copy()->endOfMonth()->toDateString(), 'due_date' => $due->toDateString(),
            'category_id' => $this->setup->categoryId($company->id, $categoryKey),
            'source_type' => 'tax_estimate', 'source_key' => $key,
            'meta' => ['tax_profile_id' => $profile->id, 'estimate' => true],
        ]);
        $this->linkEntry($estimate, str_ends_with($key, ':q') ? null : $entry);
    }

    private function linkEntry(TaxEstimate $estimate, ?FinanceEntry $entry): void
    {
        if ($entry && $estimate->entry_id !== $entry->id) {
            $estimate->update(['entry_id' => $entry->id]);
        }
    }

    /**
     * Quanto saiu do caixa de fato para o título (baixas, com juros e desconto, menos estornos), para comparar com o
     * estimado. Vem da baixa à mão ou da guia casada na conciliação (BankReconciliationService::applyTax).
     */
    private function syncPaid(TaxEstimate $estimate): void
    {
        if (! $estimate->entry_id) {
            return;
        }

        $estimate->update(['paid_amount' => Money::toDecimal($this->paidCents($estimate->entry_id))]);
    }

    /** @param  list<int>  $entryIds */
    public function refreshPaid(array $entryIds): void
    {
        TaxEstimate::withoutGlobalScopes()->whereIn('entry_id', $entryIds)->get()->each(fn (TaxEstimate $e) => $this->syncPaid($e));
    }

    private function paidCents(int $entryId): int
    {
        return (int) FinanceSettlement::withoutGlobalScopes()->where('entry_id', $entryId)->get()
            ->sum(fn (FinanceSettlement $s) => $s->cashCents());
    }
}

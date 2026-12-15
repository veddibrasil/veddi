<?php

namespace App\Services\Finance\Tax;

use App\Models\Company;
use App\Models\Order;
use App\Models\TaxProfile;
use App\Models\TaxRevenueHistory;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Receita bruta do mês por perfil tributário (CNPJ raiz), pelas vendas confirmadas do Veddi, e o RBT12
 * (docs/plano-modulo-financeiro.md §10.2 e §10.4). Base = todas as vendas, com ou sem NFC-e.
 *
 * Limitações conhecidas: segregação ST/monofásico usa o cadastro geral do produto (exceção por filial
 * não entra) e o valor dos itens antes do desconto do pedido; item sem produto (avulso) é receita normal.
 */
class TaxRevenueService
{
    /** Competência a partir da qual vale a regra de início de atividade da Resolução CGSN 190/2026. */
    public const STARTUP_RULE_FROM = '2027-01-01';

    /** Última competência com PIS/Cofins monofásico: em 2027 eles saem do DAS e a CBS não tem equivalente. */
    public const MONOPHASIC_UNTIL = '2026-12-31';

    /** @var array<string, list<string>> */
    private array $monophasic = [];

    /**
     * @return array{total:int, st:int, monophasic:int}
     */
    public function monthFromOrders(Company $company, TaxProfile $profile, CarbonInterface $month): array
    {
        $branchIds = $profile->branches()->pluck('branches.id')->all();
        if ($branchIds === []) {
            return ['total' => 0, 'st' => 0, 'monophasic' => 0];
        }

        $from = $month->copy()->startOfMonth()->startOfDay();
        $to = $month->copy()->endOfMonth()->endOfDay();
        $excludeService = (bool) $company->financeSetting('tax.exclude_service_fee', false);

        $orders = DB::table('orders')
            ->where('company_id', $company->id)->whereIn('branch_id', $branchIds)
            ->whereIn('status', Order::CONFIRMED_STATUSES)->whereNull('staff_user_id')
            ->whereBetween('created_at', [$from, $to]);

        $sum = (clone $orders)->selectRaw('COALESCE(SUM(total), 0) as total, COALESCE(SUM(service_fee), 0) as service_fee')->first();
        $total = Money::toCents($sum->total) - ($excludeService ? Money::toCents($sum->service_fee) : 0);

        $items = DB::table('order_items')
            ->whereIn('order_id', (clone $orders)->select('id'))->whereNotNull('product_id')
            ->groupBy('product_id')->selectRaw('product_id, SUM(subtotal) as amount')->get();

        // Segregar o monofásico tira PIS/Cofins do DAS e baixa o imposto: só com opção da empresa (confirmada com o
        // contador) e só até 12/2026. Sem a opção, a receita fica toda na alíquota cheia (estimativa a maior).
        $segregateMono = (bool) $company->financeSetting('tax.segregate_monophasic', false) && $month->copy()->startOfMonth()->lte(self::MONOPHASIC_UNTIL);

        $st = 0;
        $mono = 0;
        if ($items->isNotEmpty()) {
            $products = DB::table('products')->where('company_id', $company->id)->whereIn('id', $items->pluck('product_id'))->pluck('fiscal_data', 'id');
            $prefixes = $this->monophasicPrefixes();

            foreach ($items as $item) {
                $fiscal = json_decode((string) ($products[$item->product_id] ?? ''), true) ?: [];
                $cents = Money::toCents($item->amount);

                if ((string) ($fiscal['icms_situation'] ?? '') === '500') {
                    $st += $cents;
                } elseif ($segregateMono && $this->isMonophasic((string) ($fiscal['ncm'] ?? ''), $prefixes)) {
                    $mono += $cents;
                }
            }
        }

        $st = min($st, $total);

        return ['total' => max(0, $total), 'st' => $st, 'monophasic' => min($mono, max(0, $total - $st))];
    }

    /** CST de ICMS com imposto próprio destacado na nota (regime normal). 51 (diferimento) e ST retida ficam de fora. */
    private const ICMS_TAXED_CST = ['00', '10', '20', '70', '90'];

    /**
     * ICMS destacado nas notas autorizadas de produção do mês (NFC-e e NF-e de venda), para o Lucro Presumido
     * (§10.6). Usa o que foi enviado ao provedor: icms_valor quando veio; senão base (valor do item − desconto +
     * outras despesas + frete, ou icms_base_calculo) com redução e alíquota do item.
     *
     * covered = valor das notas (para saber quanto da receita ficou sem nota); unrated = itens tributados sem
     * alíquota no envio (o chamador aplica a alíquota padrão do perfil).
     *
     * @return array{icms:int, covered:int, unrated:int, notes:int}
     */
    public function icmsFromNotes(Company $company, TaxProfile $profile, CarbonInterface $month): array
    {
        $result = ['icms' => 0, 'covered' => 0, 'unrated' => 0, 'notes' => 0];
        $branchIds = $profile->branches()->pluck('branches.id')->all();

        if ($branchIds === []) {
            return $result;
        }

        $from = $month->copy()->startOfMonth()->startOfDay();
        $to = $month->copy()->endOfMonth()->endOfDay();
        $monthKey = $month->format('Y-m');
        $exports = app(\App\Services\Fiscal\FiscalMonthlyExportService::class);

        // A competência é a da emissão; a nota nasce no envio, então a janela de created_at com folga de um dia basta.
        \App\Models\FiscalNote::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('status', 'authorized')->where('environment', 'producao')
            ->where(fn ($q) => $q->whereIn('branch_id', $branchIds)
                ->orWhere(fn ($q) => $q->whereNull('branch_id')->whereIn('order_id', DB::table('orders')->where('company_id', $company->id)->whereIn('branch_id', $branchIds)->select('id'))))
            ->whereBetween('created_at', [$from->copy()->subDay(), $to->copy()->addDay()])
            ->lazyById(200)
            ->each(function (\App\Models\FiscalNote $note) use (&$result, $exports, $monthKey) {
                if ($exports->issuedAt($note)->format('Y-m') !== $monthKey) {
                    return;
                }

                $items = $note->data['request_payload']['items'] ?? null;
                if (! is_array($items)) {
                    return;
                }

                $result['notes']++;

                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $value = Money::toCents($item['valor_bruto'] ?? 0) - Money::toCents($item['valor_desconto'] ?? 0)
                        + Money::toCents($item['valor_outras_despesas'] ?? 0) + Money::toCents($item['valor_frete'] ?? 0);
                    $result['covered'] += $value;

                    if (isset($item['icms_valor']) && is_numeric($item['icms_valor'])) {
                        $result['icms'] += Money::toCents($item['icms_valor']);

                        continue;
                    }

                    if (! in_array((string) ($item['icms_situacao_tributaria'] ?? ''), self::ICMS_TAXED_CST, true)) {
                        continue;
                    }

                    $base = isset($item['icms_base_calculo']) && is_numeric($item['icms_base_calculo']) ? Money::toCents($item['icms_base_calculo']) : $value;
                    $reduction = $item['icms_reducao_base_calculo'] ?? $item['icms_percentual_reducao'] ?? null;
                    if (is_numeric($reduction) && (float) $reduction > 0) {
                        $base -= Money::percent($base, (float) $reduction);
                    }

                    if (isset($item['icms_aliquota']) && is_numeric($item['icms_aliquota'])) {
                        $result['icms'] += Money::percent(max(0, $base), (float) $item['icms_aliquota']);
                    } else {
                        $result['unrated'] += max(0, $base);
                    }
                }
            });

        return $result;
    }

    /** Receita do mês para o RBT12: o histórico digitado vale; sem ele, as vendas do Veddi. */
    public function monthForRbt(Company $company, TaxProfile $profile, CarbonInterface $month): int
    {
        $history = TaxRevenueHistory::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('cnpj_root', $profile->cnpj_root)
            ->whereDate('month', $month->copy()->startOfMonth()->toDateString())->value('amount');

        return $history !== null ? Money::toCents($history) : $this->monthFromOrders($company, $profile, $month)['total'];
    }

    /**
     * RBT12 dos 12 meses anteriores ao mês. Empresa com menos de 12 meses (opening_month): média dos meses
     * de atividade × 12; no primeiro mês, a receita do próprio mês × 12.
     *
     * Resolução CGSN 190/2026, a partir de 01/2027: no 1º e no 2º mês de atividade vale a alíquota da 1ª faixa
     * (`first_bracket`; o RBT12 devolvido é só informativo); do 3º ao 13º a receita acumulada é anualizada (a mesma
     * média × 12); do 14º em diante, o RBT12 dos 12 meses anteriores.
     *
     * @return array{rbt12:int, months:int, warnings:list<string>, first_bracket:bool}
     */
    public function rbt12(Company $company, TaxProfile $profile, CarbonInterface $month, int $currentRevenue): array
    {
        $first = $month->copy()->startOfMonth();
        $opening = $profile->opening_month?->copy()->startOfMonth();
        $warnings = [];
        $newRule = $first->gte(self::STARTUP_RULE_FROM);

        $active = $opening ? max(0, (int) $opening->diffInMonths($first)) : 12;

        if ($opening && $active < 12) {
            if ($active === 0) {
                return ['rbt12' => $currentRevenue * 12, 'months' => 0, 'first_bracket' => $newRule, 'warnings' => ['Primeiro mês de atividade: RBT12 proporcional à receita do próprio mês.']];
            }

            $sum = 0;
            for ($i = 1; $i <= $active; $i++) {
                $sum += $this->monthForRbt($company, $profile, $first->copy()->subMonths($i));
            }

            return ['rbt12' => intdiv($sum * 12, $active), 'months' => $active, 'first_bracket' => $newRule && $active === 1, 'warnings' => ['Menos de 12 meses de atividade: RBT12 proporcional à média dos meses anteriores.']];
        }

        $sum = 0;
        $missing = 0;
        $knownFrom = $this->firstKnownMonth($company, $profile);

        for ($i = 1; $i <= 12; $i++) {
            $m = $first->copy()->subMonths($i);
            $sum += $this->monthForRbt($company, $profile, $m);
            if ($knownFrom === null || $m->lt($knownFrom)) {
                $missing++;
            }
        }

        if ($missing > 0) {
            $warnings[] = "Faltam {$missing} dos 12 meses anteriores (sem histórico nem vendas no Veddi): o RBT12 pode estar subestimado. Informe o histórico de receita ou a data de abertura.";
        }

        return ['rbt12' => $sum, 'months' => 12, 'first_bracket' => false, 'warnings' => $warnings];
    }

    /** Primeiro mês com algum dado: histórico digitado ou primeira venda do Veddi no perfil. */
    private function firstKnownMonth(Company $company, TaxProfile $profile): ?CarbonInterface
    {
        $history = TaxRevenueHistory::withoutGlobalScopes()->where('company_id', $company->id)->where('cnpj_root', $profile->cnpj_root)->min('month');
        $branchIds = $profile->branches()->pluck('branches.id')->all();
        $firstOrder = $branchIds === [] ? null : DB::table('orders')->where('company_id', $company->id)->whereIn('branch_id', $branchIds)
            ->whereIn('status', Order::CONFIRMED_STATUSES)->min('created_at');

        $dates = array_filter([$history, $firstOrder]);

        return $dates === [] ? null : \Illuminate\Support\Carbon::parse(min($dates))->startOfMonth();
    }

    /** Receita do ano até o fim do mês (MEI). */
    public function yearToDate(Company $company, TaxProfile $profile, CarbonInterface $month): int
    {
        $sum = 0;
        for ($m = 1; $m <= $month->month; $m++) {
            $sum += $this->monthForRbt($company, $profile, $month->copy()->setMonth($m)->startOfMonth());
        }

        return $sum;
    }

    /** @return list<string> */
    private function monophasicPrefixes(): array
    {
        return $this->monophasic['all'] ??= DB::table('tax_monophasic_ncm')->pluck('ncm_prefix')->map(fn ($p) => (string) $p)->all();
    }

    private function isMonophasic(string $ncm, array $prefixes): bool
    {
        $digits = preg_replace('/\D/', '', $ncm);

        if ($digits === '') {
            return false;
        }

        foreach ($prefixes as $prefix) {
            if (str_starts_with($digits, $prefix)) {
                return true;
            }
        }

        return false;
    }
}

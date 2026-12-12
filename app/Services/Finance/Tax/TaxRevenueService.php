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
                } elseif ($this->isMonophasic((string) ($fiscal['ncm'] ?? ''), $prefixes)) {
                    $mono += $cents;
                }
            }
        }

        $st = min($st, $total);

        return ['total' => max(0, $total), 'st' => $st, 'monophasic' => min($mono, max(0, $total - $st))];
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
     * @return array{rbt12:int, months:int, warnings:list<string>}
     */
    public function rbt12(Company $company, TaxProfile $profile, CarbonInterface $month, int $currentRevenue): array
    {
        $first = $month->copy()->startOfMonth();
        $opening = $profile->opening_month?->copy()->startOfMonth();
        $warnings = [];

        $active = $opening ? max(0, (int) $opening->diffInMonths($first)) : 12;

        if ($opening && $active < 12) {
            if ($active === 0) {
                return ['rbt12' => $currentRevenue * 12, 'months' => 0, 'warnings' => ['Primeiro mês de atividade: RBT12 proporcional à receita do próprio mês.']];
            }

            $sum = 0;
            for ($i = 1; $i <= $active; $i++) {
                $sum += $this->monthForRbt($company, $profile, $first->copy()->subMonths($i));
            }

            return ['rbt12' => intdiv($sum * 12, $active), 'months' => $active, 'warnings' => ['Menos de 12 meses de atividade: RBT12 proporcional à média dos meses anteriores.']];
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

        return ['rbt12' => $sum, 'months' => 12, 'warnings' => $warnings];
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

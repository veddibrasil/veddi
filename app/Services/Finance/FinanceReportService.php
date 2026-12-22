<?php

namespace App\Services\Finance;

use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\Order;
use App\Models\StockItemMovement;
use App\Services\Supply\StockCostReport;
use App\Support\Modules\ModuleAccess;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * DRE gerencial, fluxo de caixa e resumo do painel (docs/plano-modulo-financeiro.md §9).
 *
 * - DRE por competência (`competence_date` do título) ou por caixa (`settled_at` da baixa);
 * - taxas de cartão/Pix/marketplace saem do recebível agregado (previsto, ou o real quando já baixado com taxa);
 * - CMV: consumo valorizado do Estoque Geral quando o módulo está ativo, senão as compras lançadas em CMV;
 * - tudo em centavos inteiros; consultas com company_id explícito e filial opcional (null = consolidado).
 */
class FinanceReportService
{
    public const BASIS_ACCRUAL = 'accrual';

    public const BASIS_CASH = 'cash';

    /** Seções do DRE na ordem de exibição; `sign` = como entram no resultado. */
    private const SECTIONS = [
        'gross_revenue' => 'Receita bruta',
        'deductions' => '(−) Deduções',
        'cogs' => '(−) CMV',
        'variable_expenses' => '(−) Despesas variáveis de venda',
        'personnel' => '(−) Pessoal',
        'occupancy' => '(−) Ocupação',
        'administrative' => '(−) Administrativas',
        'marketing' => '(−) Marketing',
        'financial' => '(±) Resultado financeiro',
        'income_tax' => '(−) Impostos sobre o lucro',
    ];

    private const FEE_LABELS = [
        'acquirer' => 'Taxas de cartão (maquininha)',
        'vindi' => 'Taxas de Pix/cartão online',
        'marketplace' => 'Comissões de marketplace',
    ];

    public function __construct(private readonly FinanceLedger $ledger) {}

    // ------------------------------------------------------------------ DRE

    /**
     * @return array{
     *   basis:string, from:string, to:string, branch_id:?int, cmv_mode:string, cmv_incomplete:bool,
     *   sections:list<array{key:string,label:string,lines:list<array{label:string,cents:int,category_id:?int}>,total:int}>,
     *   subtotals:array<string,int>, indicators:array<string,mixed>, uncategorized:array{in:int,out:int}, notes:list<string>
     * }
     */
    public function dre(Company $company, Carbon $from, Carbon $to, string $basis = self::BASIS_ACCRUAL, ?int $branchId = null): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();
        $cash = $basis === self::BASIS_CASH;
        $cmvMode = $this->cmvMode($company, $branchId);
        $consumptionBranchIds = $cmvMode === 'consumption' ? $this->stockBranchIds($company, $branchId) : [];
        $packagingConsumptionBranchIds = $cmvMode === 'consumption'
            ? $this->branchesWithPackagingConsumption($company->id, $consumptionBranchIds, $from, $to)
            : [];
        $notes = [];

        $rows = $cash ? $this->cashRows($company->id, $from, $to, $branchId) : $this->accrualRows($company->id, $from, $to, $branchId);

        $sections = [];
        foreach (self::SECTIONS as $key => $label) {
            $sections[$key] = ['key' => $key, 'label' => $label, 'lines' => [], 'total' => 0];
        }
        $uncategorized = ['in' => 0, 'out' => 0];
        $groupedLines = [];

        foreach ($rows as $row) {
            $group = $row->dre_group;
            $in = Money::toCents($row->total_in);
            $out = Money::toCents($row->total_out);

            if ($group === null) {
                $uncategorized['in'] += $in;
                $uncategorized['out'] += $out;

                continue;
            }
            if (! isset($sections[$group])) {
                continue; // off_statement e grupos fora do DRE
            }
            // Em modo consumo o CMV das filiais com Estoque Geral vem do consumo; compras ficam de fora.
            // Embalagens continuam entrando quando a filial não baixa embalagens no Estoque Geral (evita dupla contagem).
            if ($group === 'cogs' && $cmvMode === 'consumption') {
                $rowBranchId = $row->branch_id !== null ? (int) $row->branch_id : null;
                $branchUsesConsumption = $rowBranchId === null || in_array($rowBranchId, $consumptionBranchIds, true);

                if ($branchUsesConsumption) {
                    if ($row->system_key !== 'cogs.packaging') {
                        continue;
                    }

                    $packagingInStock = $rowBranchId === null
                        ? $packagingConsumptionBranchIds !== []
                        : in_array($rowBranchId, $packagingConsumptionBranchIds, true);

                    if ($packagingInStock) {
                        continue;
                    }
                }
            }

            $cents = in_array($group, ['gross_revenue', 'financial'], true) ? $in - $out : $out - $in;
            $categoryId = (int) $row->category_id;
            if (! isset($groupedLines[$group][$categoryId])) {
                $groupedLines[$group][$categoryId] = ['label' => $row->name, 'cents' => 0, 'category_id' => $categoryId];
            }
            $groupedLines[$group][$categoryId]['cents'] += $cents;
        }

        foreach ($groupedLines as $group => $byCategory) {
            foreach ($byCategory as $line) {
                if ($line['cents'] === 0) {
                    continue;
                }
                $sections[$group]['lines'][] = $line;
            }
        }

        // Taxas previstas/reais do recebível: despesa variável de venda.
        foreach ($this->feeRows($company->id, $from, $to, $branchId, $cash) as $type => $cents) {
            if ($cents !== 0) {
                $sections['variable_expenses']['lines'][] = ['label' => self::FEE_LABELS[$type] ?? self::FEE_LABELS['vindi'], 'cents' => $cents, 'category_id' => null];
            }
        }

        // Juros, multas e descontos das baixas: resultado financeiro (data da baixa nos dois modos).
        if (($extra = $this->settlementExtras($company->id, $from, $to, $branchId)) !== 0) {
            $sections['financial']['lines'][] = ['label' => 'Juros, multas e descontos de baixas', 'cents' => $extra, 'category_id' => null];
        }

        $cmvIncomplete = false;
        if ($cmvMode === 'consumption') {
            [$consumption, $cmvIncomplete] = $this->consumptionCmv($company, $from, $to, $consumptionBranchIds);
            if ($consumption !== 0) {
                $sections['cogs']['lines'][] = ['label' => 'Consumo de estoque (Estoque Geral)', 'cents' => $consumption, 'category_id' => null];
            }
            $notes[] = 'CMV pelo consumo do Estoque Geral. As compras ficam fora do resultado.';
            if ($cmvIncomplete) {
                $notes[] = 'Há insumos sem custo cadastrado: o CMV pode estar subestimado.';
            }
        } else {
            $notes[] = 'CMV aproximado: soma das compras lançadas, sem variação de estoque.';
        }

        if ($branchId !== null) {
            $notes[] = 'Filial isolada: custos da empresa sem filial (contador, por exemplo) não entram.';
        }
        if ($cash) {
            $notes[] = 'Por caixa: vale a data da baixa, não a da venda ou do vencimento.';
        }

        foreach ($sections as $key => &$section) {
            usort($section['lines'], fn ($a, $b) => $b['cents'] <=> $a['cents']);
            $section['total'] = array_sum(array_column($section['lines'], 'cents'));
        }
        unset($section);

        $t = fn (string $key) => $sections[$key]['total'];
        $netRevenue = $t('gross_revenue') - $t('deductions');
        $grossProfit = $netRevenue - $t('cogs');
        $contribution = $grossProfit - $t('variable_expenses');
        $ebitda = $contribution - $t('personnel') - $t('occupancy') - $t('administrative') - $t('marketing');
        $beforeTax = $ebitda + $t('financial');
        $net = $beforeTax - $t('income_tax');

        $subtotals = [
            'net_revenue' => $netRevenue, 'gross_profit' => $grossProfit, 'contribution_margin' => $contribution,
            'ebitda' => $ebitda, 'result_before_tax' => $beforeTax, 'net_result' => $net,
        ];

        return [
            'basis' => $basis, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'branch_id' => $branchId,
            'cmv_mode' => $cmvMode, 'cmv_incomplete' => $cmvIncomplete,
            'sections' => array_values($sections), 'subtotals' => $subtotals,
            'indicators' => $this->indicators($company, $from, $to, $branchId, $sections, $subtotals),
            'uncategorized' => $uncategorized, 'notes' => $notes,
        ];
    }

    public function cmvMode(Company $company, ?int $branchId = null): string
    {
        if (! $company->canUseSupplyStock() || ! $company->stock_module_enabled) {
            return 'purchases';
        }

        if ($company->financeSetting('cmv_mode') === 'purchases') {
            return 'purchases';
        }

        if ($branchId !== null) {
            return app(ModuleAccess::class)->has($branchId, 'stock') ? 'consumption' : 'purchases';
        }

        return $this->stockBranchIds($company) !== [] ? 'consumption' : 'purchases';
    }

    /** @return list<int> */
    private function stockBranchIds(Company $company, ?int $branchId = null): array
    {
        $access = app(ModuleAccess::class);

        if ($branchId !== null) {
            return $access->has($branchId, 'stock') ? [$branchId] : [];
        }

        return Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $access->has($id, 'stock'))
            ->values()
            ->all();
    }

    /**
     * Filiais com consumo/perda de embalagens já lançados no Estoque Geral no período
     * (evita somar compras em cogs.packaging por cima do consumo já contabilizado).
     *
     * @param  list<int>  $branchIds
     * @return list<int>
     */
    private function branchesWithPackagingConsumption(int $companyId, array $branchIds, Carbon $from, Carbon $to): array
    {
        if ($branchIds === []) {
            return [];
        }

        return DB::table('stock_item_movements as m')
            ->join('stock_items as i', 'i.id', '=', 'm.stock_item_id')
            ->where('m.company_id', $companyId)
            ->whereIn('m.branch_id', $branchIds)
            ->where('i.kind', 'packaging')
            ->where('m.created_at', '>=', $from->copy()->startOfDay())
            ->where('m.created_at', '<', $to->copy()->addDay()->startOfDay())
            ->whereIn('m.type', [
                StockItemMovement::TYPE_SALE,
                StockItemMovement::TYPE_SALE_RESTORE,
                StockItemMovement::TYPE_LOSS,
                StockItemMovement::TYPE_LOSS_REVERSAL,
            ])
            ->distinct()
            ->pluck('m.branch_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function accrualRows(int $companyId, Carbon $from, Carbon $to, ?int $branchId)
    {
        return DB::table('finance_entries as e')
            ->leftJoin('finance_categories as c', 'c.id', '=', 'e.category_id')
            ->where('e.company_id', $companyId)->where('e.status', '!=', FinanceEntry::STATUS_CANCELLED)
            ->whereDate('e.competence_date', '>=', $from->toDateString())->whereDate('e.competence_date', '<=', $to->toDateString())
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
            ->groupBy('e.category_id', 'e.branch_id', 'c.name', 'c.dre_group', 'c.system_key')
            ->selectRaw("e.category_id, e.branch_id, c.name, c.dre_group, c.system_key, COALESCE(SUM(CASE WHEN e.direction = 'in' THEN e.amount ELSE 0 END), 0) as total_in, COALESCE(SUM(CASE WHEN e.direction = 'out' THEN e.amount ELSE 0 END), 0) as total_out")
            ->get();
    }

    /** Por caixa: valor das baixas (estornos já entram negativos) pela data da baixa. */
    private function cashRows(int $companyId, Carbon $from, Carbon $to, ?int $branchId)
    {
        return DB::table('finance_settlements as s')
            ->join('finance_entries as e', 'e.id', '=', 's.entry_id')
            ->leftJoin('finance_categories as c', 'c.id', '=', 'e.category_id')
            ->where('s.company_id', $companyId)
            ->whereDate('s.settled_at', '>=', $from->toDateString())->whereDate('s.settled_at', '<=', $to->toDateString())
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
            ->groupBy('e.category_id', 'e.branch_id', 'c.name', 'c.dre_group', 'c.system_key')
            ->selectRaw("e.category_id, e.branch_id, c.name, c.dre_group, c.system_key, COALESCE(SUM(CASE WHEN e.direction = 'in' THEN s.amount ELSE 0 END), 0) as total_in, COALESCE(SUM(CASE WHEN e.direction = 'out' THEN s.amount ELSE 0 END), 0) as total_out")
            ->get();
    }

    /** @return array<string, int> centavos por tipo de conta do recebível (acquirer, vindi, marketplace...) */
    private function feeRows(int $companyId, Carbon $from, Carbon $to, ?int $branchId, bool $cash): array
    {
        if ($cash) {
            $rows = DB::table('finance_settlements as s')
                ->join('finance_entries as e', 'e.id', '=', 's.entry_id')
                ->join('finance_accounts as a', 'a.id', '=', 'e.account_id')
                ->where('s.company_id', $companyId)->where('e.direction', 'in')->where('e.source_type', 'daily_receivable')
                ->whereDate('s.settled_at', '>=', $from->toDateString())->whereDate('s.settled_at', '<=', $to->toDateString())
                ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
                ->groupBy('a.type')->selectRaw('a.type as type, COALESCE(SUM(s.fee), 0) as fee')->get();
        } else {
            $settledFee = '(SELECT COALESCE(SUM(s.fee), 0) FROM finance_settlements s WHERE s.entry_id = e.id)';
            $rows = DB::table('finance_entries as e')
                ->join('finance_accounts as a', 'a.id', '=', 'e.account_id')
                ->where('e.company_id', $companyId)->where('e.direction', 'in')->where('e.source_type', 'daily_receivable')
                ->where('e.status', '!=', FinanceEntry::STATUS_CANCELLED)
                ->whereDate('e.competence_date', '>=', $from->toDateString())->whereDate('e.competence_date', '<=', $to->toDateString())
                ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
                ->groupBy('a.type')
                ->selectRaw("a.type as type, COALESCE(SUM(CASE WHEN e.status = 'settled' AND {$settledFee} > 0 THEN {$settledFee} ELSE e.expected_fee END), 0) as fee")
                ->get();
        }

        $out = [];
        foreach ($rows as $row) {
            $out[$row->type] = ($out[$row->type] ?? 0) + Money::toCents($row->fee);
        }

        return $out;
    }

    /** Juros + multa − desconto das baixas: entrada soma, saída subtrai (positivo = ganho financeiro). */
    private function settlementExtras(int $companyId, Carbon $from, Carbon $to, ?int $branchId): int
    {
        $row = DB::table('finance_settlements as s')
            ->join('finance_entries as e', 'e.id', '=', 's.entry_id')
            ->where('s.company_id', $companyId)
            ->whereDate('s.settled_at', '>=', $from->toDateString())->whereDate('s.settled_at', '<=', $to->toDateString())
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
            ->selectRaw("COALESCE(SUM(CASE WHEN e.direction = 'in' THEN s.interest + s.fine - s.discount ELSE 0 END), 0) as gain, COALESCE(SUM(CASE WHEN e.direction = 'out' THEN s.interest + s.fine - s.discount ELSE 0 END), 0) as cost")
            ->first();

        return Money::toCents($row->gain) - Money::toCents($row->cost);
    }

    /**
     * @param  list<int>  $branchIds
     * @return array{0:int, 1:bool} CMV em centavos e se faltou custo
     */
    private function consumptionCmv(Company $company, Carbon $from, Carbon $to, array $branchIds): array
    {
        $report = app(StockCostReport::class);
        $total = 0.0;
        $incomplete = false;

        foreach ($branchIds as $id) {
            $data = $report->build($company->id, (int) $id, $from->copy()->startOfDay(), $to->copy()->addDay()->startOfDay());

            foreach ([$data['consumption'], $data['losses']] as $rows) {
                foreach ($rows as $row) {
                    $row['cost'] === null ? $incomplete = true : $total += (float) $row['cost'];
                }
            }
            if (($data['resaleCost'] ?? null) !== null) {
                $total += (float) $data['resaleCost'];
            } else {
                $resaleRows = collect($data['margins'] ?? [])
                    ->filter(fn ($row) => is_array($row) && (int) ($row['resale_quantity'] ?? 0) > 0);

                if ($resaleRows->isNotEmpty() || (float) ($data['resaleRevenue'] ?? 0) > 0) {
                    $incomplete = true;
                    foreach ($resaleRows as $row) {
                        if (($row['resale_cost'] ?? null) !== null) {
                            $total += (float) $row['resale_cost'];
                        }
                    }
                }
            }
        }

        return [(int) round($total * 100), $incomplete];
    }

    private function indicators(Company $company, Carbon $from, Carbon $to, ?int $branchId, array $sections, array $subtotals): array
    {
        $orders = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)->whereIn('status', Order::CONFIRMED_STATUSES)->whereNull('staff_user_id')
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        $count = (clone $orders)->count();
        $sold = Money::toCents((clone $orders)->sum('total'));

        $base = $sections['gross_revenue']['total'] - $sections['deductions']['total']; // receita líquida
        $pct = fn (int $value) => $base > 0 ? round($value * 100 / $base, 1) : null;

        $cmv = $sections['cogs']['total'];
        $personnel = $sections['personnel']['total'];
        $fixed = $personnel + $sections['occupancy']['total'] + $sections['administrative']['total'] + $sections['marketing']['total'];
        $marginPct = $base > 0 ? $subtotals['contribution_margin'] / $base : null;

        return [
            'cmv_pct' => $pct($cmv),
            'personnel_pct' => $pct($personnel),
            'prime_cost_pct' => $pct($cmv + $personnel),
            'contribution_margin_pct' => $pct($subtotals['contribution_margin']),
            'orders' => $count,
            'average_ticket' => $count > 0 ? intdiv($sold, $count) : null,
            'break_even' => $marginPct !== null && $marginPct > 0 ? (int) round($fixed / $marginPct) : null,
        ];
    }

    // ----------------------------------------------------------- fluxo de caixa

    /**
     * Realizado (baixas) até hoje e previsto (títulos em aberto por vencimento) depois, com saldo corrente.
     * Atrasados em aberto entram no dia de hoje. Máximo de 366 dias.
     *
     * @return array{rows:list<array>, opening:int, closing:int, min_balance:int, first_negative:?string, overdue_in:int, overdue_out:int}
     */
    public function cashFlow(Company $company, Carbon $from, Carbon $to, string $granularity = 'day', ?int $accountId = null, ?int $branchId = null): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();
        if ($to->lt($from)) {
            $to = $from->copy();
        }
        if ($from->diffInDays($to) > 366) {
            $to = $from->copy()->addDays(366);
        }

        $today = now()->startOfDay();
        $accounts = FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)
            ->when($accountId, fn ($q) => $q->whereKey($accountId))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();
        $accountIds = $accounts->pluck('id')->all();

        $opening = 0;
        foreach ($accounts as $account) {
            $opening += $this->ledger->balance($account, $from->copy()->subDay());
        }

        $buckets = $this->buckets($from, $to, $granularity);
        $rows = array_map(fn ($b) => $b + ['realized_in' => 0, 'realized_out' => 0, 'projected_in' => 0, 'projected_out' => 0], $buckets);
        $at = fn (CarbonInterface $date) => $this->bucketIndex($buckets, $date);

        // Realizado: efeito de cada baixa no banco (valor + juros + multa − desconto − taxa − retido).
        $settlements = DB::table('finance_settlements as s')
            ->join('finance_entries as e', 'e.id', '=', 's.entry_id')
            ->where('s.company_id', $company->id)
            ->whereIn('s.account_id', $accountIds ?: [0])
            ->whereDate('s.settled_at', '>=', $from->toDateString())->whereDate('s.settled_at', '<=', $to->toDateString())
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
            ->selectRaw('s.settled_at, e.direction, SUM(s.amount + s.interest + s.fine - s.discount - s.fee - s.tax_withheld) as effect')
            ->groupBy('s.settled_at', 'e.direction')->get();

        foreach ($settlements as $row) {
            if (($i = $at(Carbon::parse($row->settled_at))) !== null) {
                $cents = Money::toCents($row->effect);
                $row->direction === 'in' ? $rows[$i]['realized_in'] += $cents : $rows[$i]['realized_out'] += $cents;
            }
        }

        // Transferências entre contas só mexem no saldo quando uma conta só está em foco.
        if ($accountId) {
            foreach (DB::table('finance_transfers')->where('company_id', $company->id)->whereDate('transferred_at', '>=', $from->toDateString())->whereDate('transferred_at', '<=', $to->toDateString())
                ->where(fn ($q) => $q->where('from_account_id', $accountId)->orWhere('to_account_id', $accountId))->get() as $t) {
                if (($i = $at(Carbon::parse($t->transferred_at))) !== null) {
                    $cents = Money::toCents($t->amount);
                    (int) $t->to_account_id === $accountId ? $rows[$i]['realized_in'] += $cents : $rows[$i]['realized_out'] += $cents;
                }
            }
        }

        // Previsto: o que ainda está em aberto, por vencimento; atrasado cai em hoje (ou no 1º dia futuro).
        $overdueIn = $overdueOut = 0;
        $open = FinanceEntry::withoutGlobalScopes()
            ->where('company_id', $company->id)->whereIn('status', [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL])
            ->whereDate('due_date', '<=', $to->toDateString())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($accountId, fn ($q) => $q->where(fn ($w) => $w->where('account_id', $accountId)->orWhereNull('account_id')))
            ->get(['id', 'direction', 'amount', 'settled_amount', 'expected_net', 'status', 'due_date']);

        foreach ($open as $entry) {
            $due = $entry->due_date->copy()->startOfDay();
            $net = $entry->direction === 'in' && $entry->status === FinanceEntry::STATUS_OPEN && $entry->expected_net !== null
                ? min(Money::toCents($entry->expected_net), $entry->openCents())
                : $entry->openCents();

            if ($due->lt($today)) {
                $entry->direction === 'in' ? $overdueIn += $net : $overdueOut += $net;
                $due = $today->copy();
            }
            $i = $at($due->lt($from) ? $from : $due);
            if ($i === null) {
                continue;
            }
            $entry->direction === 'in' ? $rows[$i]['projected_in'] += $net : $rows[$i]['projected_out'] += $net;
        }

        $balance = $opening;
        $min = $opening;
        $firstNegative = null;
        foreach ($rows as &$row) {
            $row['is_future'] = Carbon::parse($row['start'])->gt($today);
            $row['net'] = $row['realized_in'] - $row['realized_out'] + $row['projected_in'] - $row['projected_out'];
            $balance += $row['net'];
            $row['balance'] = $balance;
            $row['negative'] = $balance < 0;
            $min = min($min, $balance);
            if ($balance < 0 && $firstNegative === null) {
                $firstNegative = $row['start'];
            }
        }
        unset($row);

        return ['rows' => $rows, 'opening' => $opening, 'closing' => $balance, 'min_balance' => $min, 'first_negative' => $firstNegative, 'overdue_in' => $overdueIn, 'overdue_out' => $overdueOut];
    }

    /** @return list<array{start:string,end:string,label:string}> */
    private function buckets(Carbon $from, Carbon $to, string $granularity): array
    {
        $list = [];
        $cursor = $from->copy();

        while ($cursor->lte($to)) {
            [$start, $end, $label] = match ($granularity) {
                'month' => [$cursor->copy()->startOfMonth(), $cursor->copy()->endOfMonth()->startOfDay(), $cursor->translatedFormat('M/Y')],
                'week' => [$cursor->copy()->startOfWeek(), $cursor->copy()->endOfWeek()->startOfDay(), 'Sem '.$cursor->copy()->startOfWeek()->format('d/m')],
                default => [$cursor->copy(), $cursor->copy(), $cursor->translatedFormat('d/m (D)')],
            };
            $start = $start->lt($from) ? $from->copy() : $start;
            $end = $end->gt($to) ? $to->copy() : $end;

            $list[] = ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'label' => $label];
            $cursor = $end->copy()->addDay();
        }

        return $list;
    }

    private function bucketIndex(array $buckets, CarbonInterface $date): ?int
    {
        $d = $date->toDateString();
        foreach ($buckets as $i => $b) {
            if ($d >= $b['start'] && $d <= $b['end']) {
                return $i;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ painel

    /** @return array{payable_7:int, payable_30:int, payable_overdue:int, receivable_7:int, receivable_30:int, receivable_overdue:int} */
    public function dueSummary(Company $company, ?int $branchId = null): array
    {
        $today = now()->toDateString();
        $sum = function (string $direction, ?string $until, bool $overdue) use ($company, $branchId, $today) {
            $rows = FinanceEntry::withoutGlobalScopes()
                ->where('company_id', $company->id)->where('direction', $direction)
                ->whereIn('status', [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($overdue, fn ($q) => $q->whereDate('due_date', '<', $today), fn ($q) => $q->whereDate('due_date', '>=', $today)->whereDate('due_date', '<=', $until))
                ->get(['amount', 'settled_amount', 'expected_net', 'status', 'direction']);

            return $rows->sum(fn (FinanceEntry $e) => $direction === 'in' && $e->status === FinanceEntry::STATUS_OPEN && $e->expected_net !== null
                ? min(Money::toCents($e->expected_net), $e->openCents())
                : $e->openCents());
        };

        $d7 = now()->addDays(7)->toDateString();
        $d30 = now()->addDays(30)->toDateString();

        return [
            'payable_7' => $sum('out', $d7, false), 'payable_30' => $sum('out', $d30, false), 'payable_overdue' => $sum('out', null, true),
            'receivable_7' => $sum('in', $d7, false), 'receivable_30' => $sum('in', $d30, false), 'receivable_overdue' => $sum('in', null, true),
        ];
    }
}

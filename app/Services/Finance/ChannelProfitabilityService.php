<?php

namespace App\Services\Finance;

use App\Enums\OrderChannel;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\Order;
use App\Models\StockItemMovement;
use App\Models\StockMovement;
use App\Support\Modules\ModuleAccess;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Resultado por canal (M-Fin-1): faturamento, descontos, taxas (maquininha, Vindi, marketplace),
 * CMV por pedido (quando Estoque Geral ativo) e margem de contribuição por canal.
 *
 * Todo cálculo financeiro roda em centavos inteiros (App\Support\Money).
 */
class ChannelProfitabilityService
{
    /** @var array<string, string> */
    public const CHANNELS = [
        'chat' => 'Chat VEDDI',
        'whatsapp' => 'WhatsApp (API)',
        'pdv' => 'PDV Balcão',
        'table' => 'Mesas / Comandas',
        'totem' => 'Totem',
        'ifood' => 'iFood',
        '99food' => '99Food',
        'keeta' => 'Keeta',
    ];

    public static function channelKeyFor(?string $channel, ?string $orderType, ?string $tableLabel = null, ?int $restaurantTableId = null): string
    {
        return match ($channel) {
            OrderChannel::Ifood->value => 'ifood',
            OrderChannel::Food99->value => '99food',
            OrderChannel::Keeta->value => 'keeta',
            OrderChannel::Totem->value => 'totem',
            OrderChannel::WhatsApp->value => 'whatsapp',
            default => $orderType === 'pdv'
                ? (($tableLabel !== null || $restaurantTableId !== null) ? 'table' : 'pdv')
                : 'chat',
        };
    }

    /**
     * @return array{
     *     from: string,
     *     to: string,
     *     cmv_enabled: bool,
     *     cmv_incomplete: bool,
     *     rows: array<int, array<string, mixed>>,
     *     totals: array<string, mixed>
     * }
     */
    public function build(Company $company, CarbonInterface $from, CarbonInterface $to, ?int $branchId = null, string $basis = 'accrual'): array
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        $cash = $basis === FinanceReportService::BASIS_CASH;
        $received = $cash ? $this->cashByOrder($company->id, $start, $end, $branchId) : [];
        $orders = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->excludingStaffConsumption()
            ->when($cash, fn ($q) => $q->whereIn('id', array_keys($received)),
                fn ($q) => $q->whereIn('status', Order::CONFIRMED_STATUSES)->whereBetween('created_at', [$start, $end]))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['id', 'branch_id', 'channel', 'order_type', 'table_label', 'restaurant_table_id', 'total', 'discount', 'manual_discount', 'fee', 'created_at']);

        $orderIds = $orders->pluck('id')->all();

        // Taxas reais/previstas registradas no razão financeiro por pedido (maquininha, Vindi, marketplace).
        $postingFees = $cash || $orderIds === [] ? collect() : DB::table('finance_payment_postings')
            ->where('company_id', $company->id)
            ->whereNull('reversed_at')
            ->whereIn('order_id', $orderIds)
            ->selectRaw('order_id, SUM(fee) as total_fee')
            ->groupBy('order_id')
            ->pluck('total_fee', 'order_id');

        // Ajustes de comissão vindos da conciliação de repasses dos marketplaces (F7).
        // A conciliação já gravou a comissão real no posting, inclusive para recebíveis baixados.
        $marketplaceAdjustments = [];

        // Em competência, ajustes com meta->order_id já refletem em finance_payment_postings.fee.
        // Em caixa, cashByOrder() soma s.fee da baixa original, então todo ajuste liquidado no período entra aqui.
        $extraMktAdjustments = FinanceEntry::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('source_type', 'marketplace_adjustment')
            ->where('status', '!=', FinanceEntry::STATUS_CANCELLED)
            ->select(['amount', 'direction', 'meta'])
            ->when(
                $cash,
                fn ($q) => $q->withSum([
                    'settlements as received_amount' => fn ($s) => $s->where('company_id', $company->id)
                        ->whereDate('settled_at', '>=', $from->toDateString())
                        ->whereDate('settled_at', '<=', $to->toDateString()),
                ], 'amount'),
                fn ($q) => $q->whereNull('meta->order_id')
                    ->whereDate('competence_date', '>=', $from->toDateString())
                    ->whereDate('competence_date', '<=', $to->toDateString())
            )
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        foreach ($extraMktAdjustments as $adj) {
            $ch = (string) ($adj->meta['channel'] ?? '');
            if (isset(self::CHANNELS[$ch])) {
                $marketplaceAdjustments[$ch] = ($marketplaceAdjustments[$ch] ?? 0) + ($adj->direction === 'in' ? -1 : 1) * Money::toCents($cash ? ($adj->received_amount ?? 0) : $adj->amount);
            }
        }

        // CMV por pedido via consumo real de insumos (quando Estoque Geral ativo na filial).
        $access = app(ModuleAccess::class);
        $stockBranchIds = ($company->canUseSupplyStock() && (bool) $company->stock_module_enabled)
            ? ($branchId !== null
                ? ($access->has($branchId, 'stock') ? [$branchId] : [])
                : $access->branchesWith($company, 'stock')->pluck('id')->map(fn ($id) => (int) $id)->all())
            : [];
        $cmvEnabled = $stockBranchIds !== [];
        $cmvIncomplete = false;
        $orderCmvCents = collect();

        if ($cmvEnabled && $orderIds !== []) {
            $cmvRows = DB::table('stock_item_movements')
                ->where('company_id', $company->id)
                ->whereIn('branch_id', $stockBranchIds)
                ->whereIn('order_id', $orderIds)
                ->whereIn('type', [StockItemMovement::TYPE_SALE, StockItemMovement::TYPE_SALE_RESTORE])
                ->selectRaw('order_id, SUM(CASE WHEN unit_cost IS NULL THEN 1 ELSE 0 END) as missing_cost, -SUM(quantity * COALESCE(unit_cost, 0)) as total_cost')
                ->groupBy('order_id')
                ->get();

            foreach ($cmvRows as $row) {
                if ((int) $row->missing_cost > 0) {
                    $cmvIncomplete = true;
                }
                $orderCmvCents[(int) $row->order_id] = max(0, Money::toCents((float) $row->total_cost));
            }

            // CMV de produtos de revenda (alinhado ao StockCostReport / DRE).
            $resaleRows = DB::table('stock_movements')
                ->where('company_id', $company->id)
                ->whereIn('branch_id', $stockBranchIds)
                ->whereIn('order_id', $orderIds)
                ->whereIn('type', [StockMovement::TYPE_ORDER_DEDUCTION, StockMovement::TYPE_ORDER_RESTORE])
                ->selectRaw('order_id, branch_id, product_id, -SUM(quantity) as quantity')
                ->groupBy('order_id', 'branch_id', 'product_id')
                ->havingRaw('SUM(quantity) < 0')
                ->get();

            if ($resaleRows->isNotEmpty()) {
                $orderCreatedAt = $orders->mapWithKeys(fn ($o) => [(int) $o->id => (string) $o->created_at]);
                $resaleProductIds = $resaleRows->pluck('product_id')->unique()->values();
                $resaleEntries = DB::table('stock_entry_lines as lines')
                    ->join('stock_entries as entries', 'entries.id', '=', 'lines.stock_entry_id')
                    ->where('lines.company_id', $company->id)
                    ->where('entries.company_id', $company->id)
                    ->whereIn('entries.branch_id', $stockBranchIds)
                    ->where('entries.status', 'posted')
                    ->whereNull('entries.deleted_at')
                    ->whereIn('lines.product_id', $resaleProductIds)
                    ->selectRaw('entries.branch_id, lines.product_id, entries.entry_date as posted_at')
                    ->selectRaw('CASE WHEN COUNT(*) = COUNT(lines.unit_cost) THEN 1.0 * SUM(lines.quantity * lines.unit_cost) / NULLIF(SUM(lines.quantity * lines.purchase_unit_factor), 0) END as unit_cost')
                    ->groupBy('entries.branch_id', 'lines.product_id', 'entries.entry_date', 'entries.id')
                    ->orderByDesc('entries.entry_date')
                    ->orderByDesc('entries.id')
                    ->get()
                    ->groupBy(fn ($r) => $r->branch_id.'|'.$r->product_id);

                foreach ($resaleRows as $resale) {
                    $createdAt = $orderCreatedAt->get((int) $resale->order_id, '');
                    $entry = $resaleEntries->get($resale->branch_id.'|'.$resale->product_id)
                        ?->first(fn ($cost) => $cost->posted_at <= $createdAt);

                    if ($entry && $entry->unit_cost !== null) {
                        $resaleCents = max(0, Money::toCents((float) $resale->quantity * (float) $entry->unit_cost));
                        $orderCmvCents[(int) $resale->order_id] = (int) ($orderCmvCents[(int) $resale->order_id] ?? 0) + $resaleCents;
                    } else {
                        $cmvIncomplete = true;
                    }
                }
            }
        }

        $buckets = [];
        foreach (self::CHANNELS as $key => $label) {
            $buckets[$key] = [
                'channel' => $key,
                'label' => $label,
                'orders_count' => 0,
                'gross_cents' => 0,
                'discounts_cents' => 0,
                'fees_cents' => (int) ($marketplaceAdjustments[$key] ?? 0),
                'cmv_cents' => 0,
            ];
        }

        foreach ($orders as $order) {
            $key = self::channelKeyFor($order->channel, $order->order_type, $order->table_label, $order->restaurant_table_id);
            $grossCents = Money::toCents((float) $order->total);
            $discountCents = Money::toCents((float) $order->discount) + Money::toCents((float) $order->manual_discount);
            $feeCents = $postingFees->has($order->id)
                ? Money::toCents((float) $postingFees->get($order->id))
                : Money::toCents((float) $order->fee);

            $cmv = (int) ($orderCmvCents[$order->id] ?? 0);
            if ($cash) {
                $cashGross = $received[$order->id]['gross'] ?? 0;
                $cashFee = $received[$order->id]['fee'] ?? 0;
                if ($cashGross === 0 && $cashFee === 0) {
                    continue;
                }
                $share = $cashGross / max(1, $grossCents);
                $grossCents = $cashGross;
                $feeCents = $cashFee;
                $discountCents = (int) round($discountCents * $share);
                $cmv = (int) round($cmv * $share);
            }
            $buckets[$key]['orders_count']++;
            $buckets[$key]['gross_cents'] += $grossCents;
            $buckets[$key]['discounts_cents'] += $discountCents;
            $buckets[$key]['fees_cents'] += $feeCents;
            $buckets[$key]['cmv_cents'] += $cmv;
        }

        $totalGross = array_sum(array_column($buckets, 'gross_cents'));
        $rows = [];

        foreach ($buckets as $bucket) {
            if ($bucket['orders_count'] === 0 && $bucket['fees_cents'] === 0) {
                continue;
            }
            $gross = $bucket['gross_cents'];
            $fees = $bucket['fees_cents'];
            $cmv = $cmvEnabled ? $bucket['cmv_cents'] : 0;
            $margin = $gross - $fees - $cmv;

            $rows[] = [
                ...$bucket,
                'cmv_cents' => $cmv,
                'net_after_fees_cents' => $gross - $fees,
                'contribution_margin_cents' => $margin,
                'average_ticket_cents' => $bucket['orders_count'] > 0 ? (int) round($gross / $bucket['orders_count']) : 0,
                'revenue_share_pct' => $totalGross > 0 ? round(($gross / $totalGross) * 100, 1) : 0.0,
                'fee_pct' => $gross > 0 ? round(($fees / $gross) * 100, 1) : 0.0,
                'cmv_pct' => ($cmvEnabled && $gross > 0) ? round(($cmv / $gross) * 100, 1) : 0.0,
                'margin_pct' => $gross > 0 ? round(($margin / $gross) * 100, 1) : 0.0,
                'net_per_100_cents' => $gross > 0 ? (int) round(($margin / $gross) * 10000) : 0,
            ];
        }

        usort($rows, fn ($a, $b) => $b['gross_cents'] <=> $a['gross_cents']);

        $totOrders = array_sum(array_column($rows, 'orders_count'));
        $totFees = array_sum(array_column($rows, 'fees_cents'));
        $totDiscounts = array_sum(array_column($rows, 'discounts_cents'));
        $totCmv = $cmvEnabled ? array_sum(array_column($rows, 'cmv_cents')) : 0;
        $totMargin = $totalGross - $totFees - $totCmv;

        return [
            'basis' => $basis,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'cmv_enabled' => $cmvEnabled,
            'cmv_incomplete' => $cmvIncomplete,
            'rows' => $rows,
            'totals' => [
                'orders_count' => $totOrders,
                'gross_cents' => $totalGross,
                'discounts_cents' => $totDiscounts,
                'fees_cents' => $totFees,
                'cmv_cents' => $totCmv,
                'net_after_fees_cents' => $totalGross - $totFees,
                'contribution_margin_cents' => $totMargin,
                'average_ticket_cents' => $totOrders > 0 ? (int) round($totalGross / $totOrders) : 0,
                'fee_pct' => $totalGross > 0 ? round(($totFees / $totalGross) * 100, 1) : 0.0,
                'cmv_pct' => ($cmvEnabled && $totalGross > 0) ? round(($totCmv / $totalGross) * 100, 1) : 0.0,
                'margin_pct' => $totalGross > 0 ? round(($totMargin / $totalGross) * 100, 1) : 0.0,
            ],
        ];
    }

    /** Rateia baixas parciais e estornos pelo valor de cada venda no recebível agregado. */
    private function cashByOrder(int $company, CarbonInterface $from, CarbonInterface $to, ?int $branch): array
    {
        $payments = DB::table('finance_settlements as s')
            ->join('finance_entries as e', 'e.id', '=', 's.entry_id')
            ->where('s.company_id', $company)->where('e.company_id', $company)
            ->when($branch, fn ($q) => $q->where('e.branch_id', $branch))
            ->whereDate('s.settled_at', '>=', $from->toDateString())->whereDate('s.settled_at', '<=', $to->toDateString())
            ->selectRaw('e.id, SUM(s.amount) as gross, SUM(s.fee) as fee')->groupBy('e.id')->get()->keyBy('id');
        $postings = DB::table('finance_payment_postings')
            ->where('company_id', $company)
            ->whereNull('reversed_at')
            ->whereIn('entry_id', $payments->keys())
            ->orderBy('id')
            ->get()
            ->groupBy('entry_id');
        $received = [];
        foreach ($postings as $entry => $parts) {
            $weights = $parts->map(fn ($p) => Money::toCents($p->gross))->all();
            if (array_sum($weights) <= 0) {
                continue;
            }
            foreach (['gross', 'fee'] as $field) {
                $amount = Money::toCents($payments[$entry]->$field);
                foreach (Money::allocate(abs($amount), $weights) as $index => $value) {
                    $id = $parts[$index]->order_id;
                    $received[$id][$field] = ($received[$id][$field] ?? 0) + ($amount < 0 ? -$value : $value);
                }
            }
        }

        return $received;
    }
}

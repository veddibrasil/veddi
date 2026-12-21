<?php

namespace App\Services\Crm;

use App\Enums\OrderChannel;
use App\Models\Customer;
use App\Models\Order;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Estatísticas e segmento RFM dos clientes da empresa, a partir dos pedidos próprios confirmados
 * (chat, API/WhatsApp, totem e PDV com cliente identificado). Pedido de marketplace fica de fora:
 * o cliente do iFood/99/Keeta é da plataforma e não pode receber marketing da loja.
 */
class CustomerProfileService
{
    public const SEGMENT_NEW = 'new';

    public const SEGMENT_RETURNING = 'returning';

    public const SEGMENT_CHAMPION = 'champion';

    public const SEGMENT_AT_RISK = 'at_risk';

    public const SEGMENT_LOST = 'lost';

    public const SEGMENTS = [
        self::SEGMENT_CHAMPION => 'Campeões',
        self::SEGMENT_RETURNING => 'Recorrentes',
        self::SEGMENT_NEW => 'Novos',
        self::SEGMENT_AT_RISK => 'Em risco',
        self::SEGMENT_LOST => 'Perdidos',
    ];

    /** Canais cujos clientes são da loja (marketplace nunca). */
    public static function ownChannels(): array
    {
        return [...OrderChannel::directValues(), OrderChannel::Totem->value];
    }

    /**
     * Exclui clientes que só compraram por marketplace (iFood/99Food/Keeta), mantendo clientes
     * com pedido próprio ou ainda sem pedido (cadastro direto na loja).
     */
    public static function excludeMarketplaceOnly(\Illuminate\Database\Eloquent\Builder $query, int $companyId): \Illuminate\Database\Eloquent\Builder
    {
        $marketplace = OrderChannel::marketplaceValues();
        $own = self::ownChannels();

        return $query->where(function ($outer) use ($companyId, $marketplace, $own) {
            $outer->whereExists(function ($sub) use ($companyId, $own) {
                $sub->select(DB::raw(1))
                    ->from('orders as own_o')
                    ->whereColumn('own_o.customer_id', 'customers.id')
                    ->where('own_o.company_id', $companyId)
                    ->whereIn('own_o.channel', $own)
                    ->whereNull('own_o.staff_user_id');
            })->orWhereNotExists(function ($sub) use ($companyId, $marketplace) {
                $sub->select(DB::raw(1))
                    ->from('orders as mkt_o')
                    ->whereColumn('mkt_o.customer_id', 'customers.id')
                    ->where('mkt_o.company_id', $companyId)
                    ->whereIn('mkt_o.channel', $marketplace);
            });
        });
    }

    /** Recalcula todos os clientes da empresa. Devolve quantos têm segmento. */
    public function refreshCompany(int $companyId, ?CarbonInterface $now = null): int
    {
        $now ??= now();
        $stats = $this->ownOrdersQuery($companyId)
            ->whereNotNull('orders.customer_id')
            ->groupBy('orders.customer_id')
            ->selectRaw('orders.customer_id, COUNT(*) as orders_count, SUM(orders.total) as spent, MIN(orders.created_at) as first_at, MAX(orders.created_at) as last_at')
            ->get()
            ->keyBy('customer_id');

        $segmented = 0;

        Customer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('phone', '!=', 'pdv-guest')
            ->select(['id', 'company_id', 'rfm_segment', 'orders_count_cached'])
            ->chunkById(500, function (Collection $customers) use ($stats, $now, &$segmented) {
                DB::transaction(function () use ($customers, $stats, $now, &$segmented) {
                    foreach ($customers as $customer) {
                        $row = $stats->get($customer->id);

                        if (! $row) {
                            if ($customer->rfm_segment !== null || (int) $customer->orders_count_cached !== 0) {
                                Customer::withoutGlobalScopes()->whereKey($customer->id)->update([
                                    'orders_count_cached' => 0,
                                    'total_spent_cents_cached' => 0,
                                    'first_order_at' => null,
                                    'last_order_at' => null,
                                    'rfm_segment' => null,
                                    'rfm_updated_at' => $now,
                                ]);
                            }

                            continue;
                        }

                        $lastAt = Carbon::parse($row->last_at);
                        $count = (int) $row->orders_count;

                        Customer::withoutGlobalScopes()->whereKey($customer->id)->update([
                            'orders_count_cached' => $count,
                            'total_spent_cents_cached' => max(0, Money::toCents($row->spent ?? 0)),
                            'first_order_at' => Carbon::parse($row->first_at),
                            'last_order_at' => $lastAt,
                            'rfm_segment' => self::segmentFor($count, $lastAt, $now),
                            'rfm_updated_at' => $now,
                        ]);
                        $segmented++;
                    }
                });
            });

        return $segmented;
    }

    public static function segmentFor(int $ordersCount, CarbonInterface $lastOrderAt, CarbonInterface $now): string
    {
        $days = (int) floor($lastOrderAt->diffInDays($now, true));

        return match (true) {
            $days > (int) config('crm.rfm.lost_after_days', 90) => self::SEGMENT_LOST,
            $days > (int) config('crm.rfm.at_risk_after_days', 45) => self::SEGMENT_AT_RISK,
            $ordersCount >= (int) config('crm.rfm.champion_min_orders', 5) => self::SEGMENT_CHAMPION,
            $ordersCount >= 2 => self::SEGMENT_RETURNING,
            default => self::SEGMENT_NEW,
        };
    }

    /**
     * Ficha do cliente: números, pedidos recentes e produtos preferidos.
     *
     * @return array{orders: Collection, favorites: Collection, avg_ticket: float}
     */
    public function profile(Customer $customer): array
    {
        $orders = Order::withoutGlobalScopes()
            ->where('company_id', $customer->company_id)
            ->where('customer_id', $customer->id)
            ->whereIn('channel', self::ownChannels())
            ->whereNull('staff_user_id')
            ->latest('id')
            ->limit(20)
            ->get();

        $favorites = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.company_id', $customer->company_id)
            ->where('orders.customer_id', $customer->id)
            ->whereIn('orders.channel', self::ownChannels())
            ->whereNull('orders.staff_user_id')
            ->whereIn('orders.status', Order::CONFIRMED_STATUSES)
            ->groupBy('order_items.product_name')
            ->selectRaw('order_items.product_name as name, SUM(order_items.quantity) as qty')
            ->orderByDesc('qty')
            ->limit(5)
            ->get();

        $count = (int) $customer->orders_count_cached;

        return [
            'orders' => $orders,
            'favorites' => $favorites,
            'avg_ticket' => $count > 0 ? Money::toFloat(intdiv((int) $customer->total_spent_cents_cached, $count)) : 0.0,
        ];
    }

    /** @return array<string, int> segmento => clientes */
    public function segmentCounts(int $companyId): array
    {
        $counts = Customer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNotNull('rfm_segment')
            ->groupBy('rfm_segment')
            ->selectRaw('rfm_segment, COUNT(*) as total')
            ->pluck('total', 'rfm_segment')
            ->all();

        return collect(self::SEGMENTS)->map(fn ($label, $segment) => (int) ($counts[$segment] ?? 0))->all();
    }

    private function ownOrdersQuery(int $companyId)
    {
        return Order::withoutGlobalScopes()
            ->where('orders.company_id', $companyId)
            ->whereIn('orders.status', Order::CONFIRMED_STATUSES)
            ->whereIn('orders.channel', self::ownChannels())
            // Consumo de funcionário não é venda para cliente.
            ->whereNull('orders.staff_user_id');
    }
}

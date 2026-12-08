<?php

namespace App\Services\Pdv;

use App\Models\PdvCashSession;
use Illuminate\Support\Facades\DB;

class CashClosingReportService
{
    public function build(PdvCashSession $session): array
    {
        $session->loadMissing(['branch', 'user']);

        $breakdown = $this->breakdown($session);
        $orderStats = $this->orderStats($session->id);
        $payments = $this->paymentTotals($session->id);

        return [
            'session' => $session,
            'opening' => $breakdown['opening'],
            'closing' => (float) $session->closing_amount,
            'expected' => $breakdown['expected'],
            'difference' => round((float) $session->closing_amount - $breakdown['expected'], 2),
            'cash_sales' => $breakdown['cash_sales'],
            'supplies' => $breakdown['supplies'],
            'withdrawals' => $breakdown['withdrawals'],
            'movements' => $this->movements($session->id),
            'payments' => $payments,
            'cards' => $this->cardTotals($session->id),
            'revenue' => $orderStats['revenue'],
            'orders_count' => $orderStats['orders'],
            'cancelled_count' => $orderStats['cancelled'],
            'discounts' => $orderStats['discounts'],
            'top_products' => $this->topProducts($session->id),
            'staff' => $this->staffConsumption($session->id),
            'pending_terminal_count' => $this->pendingTerminalCount($session->id),
        ];
    }

    public function breakdown(PdvCashSession $session): array
    {
        // Venda cancelada/estornada no PDV devolveu o dinheiro ao cliente: fora do esperado em
        // caixa (mesmo critério de paymentTotals/orderStats deste relatório).
        $cashSales = (float) DB::table('orders')
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.pdv_cash_session_id', $session->id)
            ->whereNotIn('orders.status', ['cancelled', 'refunded'])
            ->where('payments.payment_gateway', 'cash')
            ->where('payments.status', 'paid')
            ->sum('payments.amount');

        $movements = DB::table('pdv_audit_logs')
            ->where('pdv_cash_session_id', $session->id)
            ->whereIn('action', ['cash_supply', 'cash_withdrawal'])
            ->selectRaw("
                COALESCE(SUM(CASE WHEN action = 'cash_supply' THEN amount ELSE 0 END), 0) as supplies,
                COALESCE(SUM(CASE WHEN action = 'cash_withdrawal' THEN amount ELSE 0 END), 0) as withdrawals
            ")
            ->first();

        $supplies = (float) ($movements->supplies ?? 0.0);
        $withdrawals = (float) ($movements->withdrawals ?? 0.0);

        return [
            'opening' => (float) $session->opening_amount,
            'cash_sales' => $cashSales,
            'supplies' => $supplies,
            'withdrawals' => $withdrawals,
            'expected' => round((float) $session->opening_amount + $cashSales + $supplies - $withdrawals, 2),
        ];
    }

    private function movements(int $sessionId): \Illuminate\Support\Collection
    {
        return DB::table('pdv_audit_logs')
            ->where('pdv_cash_session_id', $sessionId)
            ->whereIn('action', ['cash_supply', 'cash_withdrawal'])
            ->orderBy('created_at')
            ->get(['action', 'amount', 'reason', 'created_at']);
    }

    /** Agrega por payments.payment_gateway (não orders.payment_method) — necessário pra pedidos com
     * pagamento dividido (payment_method='split') caírem no bucket certo de cada parte. */
    private function paymentTotals(int $sessionId): array
    {
        $rows = DB::table('orders')
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.pdv_cash_session_id', $sessionId)
            ->where('orders.is_open_tab', false)
            ->whereNotIn('orders.status', ['cancelled', 'refunded'])
            ->where('payments.status', 'paid')
            ->selectRaw('payments.payment_gateway, payments.card_type, COALESCE(SUM(payments.amount), 0) as total')
            ->groupBy('payments.payment_gateway', 'payments.card_type')
            ->get();

        $totals = ['cash' => 0.0, 'pix' => 0.0, 'credit_card' => 0.0];
        $gatewayMap = ['cash' => 'cash', 'card_machine' => 'credit_card', 'connecttef' => 'credit_card', 'pix_manual' => 'pix'];

        foreach ($rows as $row) {
            // Pix feito na maquininha conta como Pix, não como cartão.
            $key = $row->card_type === 'pix' ? 'pix' : ($gatewayMap[$row->payment_gateway] ?? null);
            if ($key) {
                $totals[$key] += (float) $row->total;
            }
        }

        return $totals;
    }

    /**
     * Cartões da sessão (maquininha): totais por tipo e bandeira, quantos têm NSU e a lista com o
     * comprovante. Mesmo filtro de paymentTotals(); não entra no "esperado em dinheiro".
     *
     * @return array{total: float, count: int, by_type: array<string, float>, by_brand: array<string, float>, by_integration: array<string, float>, with_nsu: int, without_nsu: int, items: array<int, array<string, mixed>>}
     */
    private function cardTotals(int $sessionId): array
    {
        $rows = DB::table('orders')
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.pdv_cash_session_id', $sessionId)
            ->where('orders.is_open_tab', false)
            ->whereNotIn('orders.status', ['cancelled', 'refunded'])
            ->where('payments.status', 'paid')
            ->whereIn('payments.payment_gateway', ['card_machine', 'connecttef'])
            ->where(fn ($query) => $query->whereNull('payments.card_type')->orWhere('payments.card_type', '!=', 'pix'))
            ->orderBy('payments.id')
            ->get([
                'orders.order_number',
                'payments.amount',
                'payments.card_type',
                'payments.card_brand',
                'payments.installments',
                'payments.acquirer_transaction_id',
                'payments.integration_type',
                'payments.paid_at',
            ]);

        $brandLabels = \App\DTOs\CardPaymentDetails::BRANDS;
        $byType = ['credit' => 0.0, 'debit' => 0.0, 'untyped' => 0.0];
        $byBrand = [];
        $byIntegration = ['integrated' => 0.0, 'manual' => 0.0];
        $items = [];
        $withNsu = 0;

        foreach ($rows as $row) {
            $amount = round((float) $row->amount, 2);
            $typeKey = $row->card_type ?: 'untyped';
            $byType[$typeKey] = ($byType[$typeKey] ?? 0.0) + $amount;

            $brand = $row->card_brand ? ($brandLabels[$row->card_brand] ?? $row->card_brand) : 'Não informada';
            $byBrand[$brand] = ($byBrand[$brand] ?? 0.0) + $amount;

            $integration = $row->integration_type === 'integrated' ? 'integrated' : 'manual';
            $byIntegration[$integration] += $amount;

            $hasNsu = filled($row->acquirer_transaction_id);
            $withNsu += $hasNsu ? 1 : 0;

            $items[] = [
                'order_number' => $row->order_number,
                'paid_at' => $row->paid_at,
                'type' => $row->card_type,
                'installments' => (int) ($row->installments ?? 1),
                'brand' => $brand,
                'nsu' => $row->acquirer_transaction_id,
                'integrated' => $integration === 'integrated',
                'amount' => $amount,
            ];
        }

        $count = count($items);

        return [
            'total' => round(array_sum(array_column($items, 'amount')), 2),
            'count' => $count,
            'by_type' => array_map(fn ($v) => round($v, 2), $byType),
            'by_brand' => array_map(fn ($v) => round($v, 2), $byBrand),
            'by_integration' => array_map(fn ($v) => round($v, 2), $byIntegration),
            'with_nsu' => $withNsu,
            'without_nsu' => $count - $withNsu,
            'items' => $items,
        ];
    }

    private function orderStats(int $sessionId): array
    {
        $stats = DB::table('orders')
            ->where('pdv_cash_session_id', $sessionId)
            ->where('is_open_tab', false)
            ->whereNull('staff_user_id')
            ->whereNotIn('status', ['pending', 'awaiting_payment', 'cancelled', 'refunded'])
            ->selectRaw('
                COUNT(*) as total_orders,
                COALESCE(SUM(total), 0) as total_revenue,
                COALESCE(SUM(discount + manual_discount), 0) as total_discounts
            ')
            ->first();

        $cancelled = DB::table('orders')
            ->where('pdv_cash_session_id', $sessionId)
            ->where('is_open_tab', false)
            ->whereNull('staff_user_id')
            ->whereIn('status', ['cancelled', 'refunded'])
            ->count();

        return [
            'orders' => (int) ($stats->total_orders ?? 0),
            'revenue' => (float) ($stats->total_revenue ?? 0.0),
            'discounts' => (float) ($stats->total_discounts ?? 0.0),
            'cancelled' => $cancelled,
        ];
    }

    /**
     * Consumo de funcionário da sessão: fora de vendas, caixa e faturamento, mas listado no
     * fechamento pra o gestor ver quanto saiu como débito de funcionário e de quem.
     *
     * @return array{orders: int, total: float, by_user: array<int, array{name: string, orders: int, total: float}>}
     */
    private function staffConsumption(int $sessionId): array
    {
        $rows = DB::table('orders')
            ->leftJoin('users', 'users.id', '=', 'orders.staff_user_id')
            ->where('orders.pdv_cash_session_id', $sessionId)
            ->whereNotNull('orders.staff_user_id')
            ->whereNotIn('orders.status', ['cancelled', 'refunded'])
            ->groupBy('orders.staff_user_id', 'users.name')
            ->selectRaw('users.name as name, COUNT(*) as orders, COALESCE(SUM(orders.total), 0) as total')
            ->orderBy('users.name')
            ->get();

        $byUser = $rows->map(fn ($r) => [
            'name' => $r->name ?? 'Funcionário removido',
            'orders' => (int) $r->orders,
            'total' => round((float) $r->total, 2),
        ])->all();

        return [
            'orders' => array_sum(array_column($byUser, 'orders')),
            'total' => round(array_sum(array_column($byUser, 'total')), 2),
            'by_user' => $byUser,
        ];
    }

    private function topProducts(int $sessionId, int $limit = 5): \Illuminate\Support\Collection
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.pdv_cash_session_id', $sessionId)
            ->where('orders.is_open_tab', false)
            ->whereNull('orders.staff_user_id')
            ->whereNotIn('orders.status', ['pending', 'awaiting_payment', 'cancelled', 'refunded'])
            ->selectRaw('order_items.product_name, SUM(order_items.quantity) as total_qty')
            ->groupBy('order_items.product_name')
            ->orderByDesc('total_qty')
            ->limit($limit)
            ->get();
    }

    /** Cobranças ou estornos na maquininha desta sessão ainda pendentes de retorno ou conciliação. */
    public function pendingTerminalCount(int $sessionId): int
    {
        return \App\Models\Order::withoutGlobalScopes()
            ->where('pdv_cash_session_id', $sessionId)
            ->where('is_open_tab', false)
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->where(function ($query) {
                $query->whereHas('payments', fn ($p) => $p->where('payment_gateway', 'connecttef')->where('status', 'pending'))
                    ->orWhereHas('payments', fn ($p) => $p->where('payment_gateway', 'connecttef')->where('terminal_status', \App\Models\Payment::TERMINAL_AMOUNT_MISMATCH))
                    ->orWhereHas('refunds', fn ($r) => $r->where('gateway', 'connecttef')->whereIn('status', ['requested', 'in_progress']))
                    // Venda dividida com parte já aprovada e o restante por receber.
                    ->orWhere(fn ($q) => $q->where('status', 'awaiting_payment')->where('payment_method', 'split')
                        ->whereHas('payments', fn ($p) => $p->where('payment_gateway', 'connecttef')->where('status', 'paid')));
            })
            ->count();
    }
}

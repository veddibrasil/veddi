<?php

namespace App\Services\Pdv;

use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Collection;

class TabItemPaymentService
{
    /** Reservations follow the payment lifecycle: failed and voided receipts release their items. */
    public function reservedBase(Order $order): array
    {
        $reserved = [];
        foreach ($order->payments()->whereIn('status', ['paid', 'pending', 'review'])
            ->whereNotNull('tab_item_allocations')->get(['tab_item_allocations']) as $payment) {
            foreach ($payment->tab_item_allocations as $allocation) {
                $id = $allocation['item_id'];
                $reserved[$id] = ($reserved[$id] ?? 0) + $allocation['base_cents'];
            }
        }

        $combined = \Illuminate\Support\Facades\DB::table('pdv_table_charge_allocations as allocation')
            ->join('payments as charge', 'charge.id', '=', 'allocation.charge_payment_id')
            ->where('allocation.order_id', $order->id)
            ->whereIn('charge.status', ['pending', 'review'])
            ->whereNotNull('allocation.tab_item_allocations')->pluck('allocation.tab_item_allocations');
        foreach ($combined as $snapshot) {
            foreach (json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR) as $allocation) {
                $id = $allocation['item_id'];
                $reserved[$id] = ($reserved[$id] ?? 0) + $allocation['base_cents'];
            }
        }

        return $reserved;
    }

    /** One selection per tab; identifiers outside the locked table are rejected. */
    public function quoteTable(Collection $orders, array $selections, array $balances = []): array
    {
        $quotes = [];
        foreach ($selections as $orderId => $items) {
            if (! is_array($items)) {
                throw new PdvPaymentException('Confira os produtos selecionados.');
            }
            if (! collect($items)->contains(fn ($item) => is_array($item) && ($item['selected'] ?? false))) {
                continue;
            }
            $order = $orders->firstWhere('id', $orderId);
            if (! $order) {
                throw new PdvPaymentException('Selecione somente produtos das comandas abertas desta mesa.');
            }
            $quotes[$order->id] = $this->quote($order, $items, $balances[$order->id] ?? null);
        }
        if ($quotes === []) {
            throw new PdvPaymentException('Selecione os produtos desta pessoa.');
        }

        return $quotes;
    }

    /** Spread the unpaid balance over unconsumed portions, including fees, discounts and value-only receipts. */
    public function items(Order $order, ?int $balanceCents = null): Collection
    {
        $reserved = $this->reservedBase($order);
        $items = $order->items()->orderBy('id')->get()->map(function (OrderItem $item) use ($reserved) {
            return [
                'id' => $item->id,
                'name' => $item->product_name,
                'quantity' => (int) $item->quantity,
                'subtotal_cents' => (int) round((float) $item->subtotal * 100),
                'remaining_base_cents' => max(0, (int) round((float) $item->subtotal * 100) - ($reserved[$item->id] ?? 0)),
                'remaining_cents' => 0,
            ];
        })->keyBy('id');
        $base = $items->sum('remaining_base_cents');
        $balance = $balanceCents ?? (int) round($order->tabAvailableAmount() * 100);
        $distributed = 0;
        $cumulative = 0;

        // Cumulative rounding conserves every cent and keeps the result deterministic by item id.
        return $items->map(function (array $item) use ($base, $balance, &$distributed, &$cumulative) {
            $cumulative += $item['remaining_base_cents'];
            $target = $base > 0 ? (int) round($balance * $cumulative / $base) : 0;
            $item['remaining_cents'] = $target - $distributed;
            $distributed = $target;

            return $item;
        });
    }

    public function quote(Order $order, array $selections, ?int $balanceCents = null): array
    {
        $items = $this->items($order, $balanceCents);
        $allocations = [];
        foreach ($selections as $id => $selection) {
            if (! is_array($selection) || ! ($selection['selected'] ?? false)) {
                continue;
            }
            $item = $items->get($id);
            $quantity = filter_var($selection['quantity'] ?? null, FILTER_VALIDATE_INT);
            $people = filter_var($selection['people'] ?? null, FILTER_VALIDATE_INT);
            if (! $item || $quantity === false || $quantity < 1 || $quantity > $item['quantity']
                || $people === false || $people < 1 || $people > 99) {
                throw new PdvPaymentException('Confira o produto, a quantidade e o número de pessoas.');
            }
            if ($item['remaining_base_cents'] <= 0 || $item['remaining_cents'] <= 0) {
                throw new PdvPaymentException('Este produto já foi pago ou está reservado. Atualize a seleção.');
            }
            $base = max(1, (int) floor($item['subtotal_cents'] * $quantity / ($item['quantity'] * $people)));
            $base = $base + 1 >= $item['remaining_base_cents'] ? $item['remaining_base_cents'] : $base;
            $base = min($base, $item['remaining_base_cents']);
            $amount = (int) round($item['remaining_cents'] * $base / $item['remaining_base_cents']);
            if ($amount <= 0) {
                throw new PdvPaymentException('A parte selecionada é menor que um centavo. Aumente a quantidade.');
            }
            $allocations[] = [
                'item_id' => $item['id'], 'name' => $item['name'],
                'quantity' => $quantity, 'people' => $people,
                'base_cents' => $base, 'amount_cents' => $amount,
            ];
        }
        if ($allocations === []) {
            throw new PdvPaymentException('Selecione os produtos desta pessoa.');
        }

        return $allocations;
    }

    public function assertItemCanChange(Order $order, OrderItem $item, ?int $newSubtotalCents): void
    {
        $reserved = $this->reservedBase($order)[$item->id] ?? 0;
        if ($reserved > 0 && ($newSubtotalCents === null || $newSubtotalCents < $reserved)) {
            throw new PdvPaymentException('Este produto tem uma parte paga ou em cobrança. Desfaça ou estorne o recebimento antes de reduzir.');
        }
    }
}

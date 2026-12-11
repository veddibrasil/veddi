<?php

namespace App\Services\ExternalApi;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;

/**
 * Pedido no formato da API: o mesmo corpo do GET /orders/{id}, do webhook e das ferramentas MCP.
 * Não leva CPF nem dados internos (taxa da plataforma, líquido, sessão).
 */
class ApiOrderPresenter
{
    public const FINAL_STATUSES = ['delivered', 'cancelled', 'refunded'];

    /** @return array<string, mixed> */
    public function present(Order $order): array
    {
        $order->loadMissing(['items', 'payments', 'coupon']);
        $buyer = (array) ($order->buyer_data ?? []);
        $payment = $order->payments->sortByDesc('id')->first();
        $metadata = (array) ($order->external_metadata ?? []);

        return [
            'id' => $order->id,
            'number' => (string) $order->order_number,
            'external_id' => $order->external_order_id,
            'branch_id' => $order->branch_id,
            'channel' => $order->channel,
            'status' => $order->status,
            'status_label' => Order::statusLabel($order->status),
            'awaiting_acceptance' => $order->awaitingAcceptance(),
            'accepted' => $order->chat_accepted_at !== null,
            'accepted_at' => $order->chat_accepted_at?->toIso8601String(),
            'final' => in_array($order->status, self::FINAL_STATUSES, true),
            'order_type' => $order->order_type,
            'scheduled_at' => $order->scheduled_at?->toIso8601String(),
            'customer' => [
                'name' => $buyer['name'] ?? $order->customer?->name,
                'phone' => $buyer['phone'] ?? $order->customer?->phone,
            ],
            'address' => $order->order_type === 'delivery' ? [
                'street' => $order->delivery_address,
                'number' => $order->delivery_number,
                'complement' => $order->delivery_complement,
                'neighborhood' => $order->delivery_neighborhood,
                'city' => $order->delivery_city,
                'cep' => $order->delivery_cep,
            ] : null,
            'items' => $order->items->map(fn (OrderItem $item) => $this->item($item))->values()->all(),
            'totals' => [
                'subtotal' => round((float) $order->subtotal, 2),
                'delivery_fee' => round((float) $order->delivery_fee, 2),
                'discount' => round((float) $order->discount + (float) $order->manual_discount, 2),
                'total' => round((float) $order->total, 2),
            ],
            'payment' => [
                'method' => self::methodCode($order),
                'on_delivery' => (bool) $order->payment_on_delivery,
                'paid' => $order->payments->contains(fn (Payment $p) => $p->status === 'paid'),
                'status' => $payment?->status,
                'change_for' => isset($metadata['change_for']) ? (float) $metadata['change_for'] : null,
                'pix' => $this->pix($order, $payment),
            ],
            'coupon_code' => $order->coupon?->code,
            'notes' => $order->notes,
            'cancellation' => $order->isClosed() ? [
                'reason' => $order->cancellation_reason,
                'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            ] : null,
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }

    /** Forma do pedido no vocabulário da API (cash, card_on_receipt, pix_on_receipt, pix_online). */
    public static function methodCode(Order $order): ?string
    {
        $method = strtolower((string) $order->payment_method);

        return match (true) {
            $method === 'cash' => 'cash',
            $method === 'pix' => $order->payment_on_delivery ? 'pix_on_receipt' : 'pix_online',
            $method === 'card' => $order->payment_on_delivery ? 'card_on_receipt' : 'card_online',
            default => $method !== '' ? $method : null,
        };
    }

    /** @return array<string, mixed>|null */
    private function pix(Order $order, ?Payment $payment): ?array
    {
        if ($order->payment_on_delivery || strtolower((string) $order->payment_method) !== 'pix' || ! $payment || ! $payment->pix_copy_paste) {
            return null;
        }

        return [
            'copy_paste' => $payment->pix_copy_paste,
            'qr_code' => $payment->pix_qr_code,
            'expires_at' => $payment->expires_at?->toIso8601String(),
            'expired' => $payment->status === 'expired' || ($payment->status === 'pending' && $payment->expires_at?->isPast()),
        ];
    }

    /** @return array<string, mixed> */
    private function item(OrderItem $item): array
    {
        $options = [];
        foreach ((array) ($item->options ?? []) as $groupId => $group) {
            foreach ((array) ($group['selections'] ?? []) as $optionId => $selection) {
                $options[] = [
                    'group_id' => (int) ($group['id'] ?? $groupId),
                    'group_name' => $group['group_name'] ?? null,
                    'option_id' => (int) ($selection['id'] ?? $optionId),
                    'name' => $selection['name'] ?? null,
                    'quantity' => (int) ($selection['qty'] ?? 0),
                    'unit_price' => round((float) ($selection['additional_price'] ?? 0), 2),
                ];
            }
        }

        return [
            'product_id' => $item->product_id,
            'name' => $item->product_name,
            'quantity' => (int) $item->quantity,
            'unit_price' => round((float) $item->unit_price, 2),
            'subtotal' => round((float) $item->subtotal, 2),
            'notes' => $item->notes,
            'options' => $options,
        ];
    }
}

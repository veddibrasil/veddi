<?php

namespace App\Support\Chat;

use App\Models\Order;

/**
 * O que a tela de acompanhamento mostra. O link é um segredo que o cliente pode compartilhar:
 * aqui não entra nome, telefone, endereço de entrega nem observação do pedido.
 */
final class OrderTracking
{
    /**
     * @return array{number: string, tone: string, icon: string, headline: string, message: string, eta: ?string, final: bool,
     *     steps: array<int, array{label: string, state: string}>, placed_at: ?string, scheduled_for: ?string,
     *     pickup: bool, items: array<int, array<string, mixed>>, subtotal: float, delivery_fee: float,
     *     discount: float, total: float, payment: string, store: array{name: string, address: string, phone: ?string}}
     */
    public static function for(Order $order): array
    {
        $order->loadMissing(['items.product', 'branch']);

        $pickup = $order->order_type === 'pickup';
        $timezone = config('app.timezone');
        $scheduledFor = $order->scheduled_at?->copy()->setTimezone($timezone)->format('d/m \à\s H:i');

        [$tone, $icon, $headline, $message, $current] = self::stage($order, $pickup, $scheduledFor);

        $labels = ['Recebido', 'Confirmado', 'Em preparo', $pickup ? 'Pronto para retirar' : 'Saiu para entrega', $pickup ? 'Retirado' : 'Entregue'];

        return [
            'number' => (string) $order->order_number,
            'tone' => $tone,
            'icon' => $icon,
            'headline' => $headline,
            'message' => $message,
            'eta' => $tone === 'progress' ? \App\Services\Order\PrepTimeEstimator::etaWindowLabel($order) : null,
            'final' => in_array($order->status, ['delivered', 'cancelled', 'refunded'], true),
            'steps' => $current === null ? [] : array_map(fn (string $label, int $index) => [
                'label' => $label,
                'state' => $index < $current ? 'done' : ($index === $current ? 'current' : 'todo'),
            ], $labels, array_keys($labels)),
            'placed_at' => $order->created_at?->copy()->setTimezone($timezone)->format('d/m \à\s H:i'),
            'scheduled_for' => $scheduledFor,
            'pickup' => $pickup,
            'items' => $order->items->map(fn ($item) => [
                'name' => (string) $item->product_name,
                'quantity' => (int) $item->quantity,
                'subtotal' => (float) $item->subtotal,
                'image' => $item->product?->image_path ? $item->product->image_url : null,
                'options' => collect($item->options ?? [])
                    ->flatMap(fn ($group) => collect($group['selections'] ?? []))
                    ->map(fn ($selection) => ($selection['qty'] ?? 1).'× '.($selection['name'] ?? ''))
                    ->values()->all(),
            ])->all(),
            'subtotal' => (float) $order->subtotal,
            'delivery_fee' => (float) $order->delivery_fee,
            'discount' => (float) $order->discount,
            'total' => (float) $order->total,
            'payment' => self::payment($order),
            'store' => [
                'name' => (string) $order->branch?->name,
                'address' => (string) $order->branch?->displayAddress(),
                'phone' => $order->branch?->phone,
            ],
        ];
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: ?int} tom, ícone, título, frase e etapa atual */
    private static function stage(Order $order, bool $pickup, ?string $scheduledFor): array
    {
        $status = $order->status;

        if (in_array($status, ['cancelled', 'refunded'], true)) {
            return ['cancelled', '✕', 'Pedido cancelado', 'Se precisar de ajuda, fale com a loja.', null];
        }

        if (! $order->payment_on_delivery && in_array($status, ['pending', 'awaiting_payment'], true)) {
            return ['waiting', '⏳', 'Aguardando pagamento', 'A loja recebe o pedido assim que o pagamento for confirmado.', 0];
        }

        if ($order->awaitingAcceptance()) {
            $deadline = $order->acceptanceDeadline()?->copy()->setTimezone(config('app.timezone'))->format('H:i');

            return ['waiting', '⏳', 'Aguardando a loja aceitar', $deadline ? "A loja tem até {$deadline} para aceitar." : 'Avisamos aqui assim que a loja aceitar.', 0];
        }

        return match ($status) {
            'scheduled' => ['progress', '🗓️', 'Pedido agendado', "Programado para {$scheduledFor}.", 1],
            'preparing' => ['progress', '👨‍🍳', 'Em preparo', 'Seu pedido está sendo preparado.', 2],
            'ready' => $pickup
                ? ['progress', '🛍️', 'Pronto para retirada', 'Pode vir buscar.', 3]
                : ['progress', '✅', 'Pedido pronto', 'Logo sai para entrega.', 2],
            'out_for_delivery' => ['progress', '🛵', 'Saiu para entrega', 'Seu pedido está a caminho.', 3],
            'delivered' => ['done', '🎉', $pickup ? 'Pedido retirado' : 'Pedido entregue', 'Bom apetite e obrigado pela preferência!', 5],
            default => ['progress', '✅', 'Pedido confirmado', 'A loja vai começar o preparo.', 1],
        };
    }

    private static function payment(Order $order): string
    {
        return $order->paymentOnDeliveryLabel() ?? match (strtolower((string) $order->payment_method)) {
            'pix' => 'PIX online',
            'card', 'credit_card' => 'Cartão online',
            'cash' => 'Dinheiro',
            default => 'Pagamento online',
        };
    }
}

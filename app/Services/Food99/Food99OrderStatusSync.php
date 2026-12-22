<?php

namespace App\Services\Food99;

use App\Events\Food99OrderUpdated;
use App\Events\OrderStatusUpdated;
use App\Jobs\SyncOrderSuppliesJob;
use App\Models\Order;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Supply\SupplyStockService;
use App\Support\Food99\Food99OrderDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Aplica no pedido local uma etapa da 99Food, venha ela de uma ação da loja no VEDDI
 * (Food99OrderActionService) ou de um callback (confirmação pelo app 99 Loja, entregador que
 * coletou, conclusão...). Só avança: callback atrasado ou repetido nunca faz o pedido voltar.
 */
class Food99OrderStatusSync
{
    /** Posição de cada status local no fluxo; cancelado/reembolsado ficam fora (terminais). */
    private const LOCAL_RANK = [
        'pending' => 0,
        'awaiting_payment' => 0,
        'paid' => 0,
        'scheduled' => 0,
        'preparing' => 2,
        'ready' => 3,
        'out_for_delivery' => 4,
        'delivered' => 5,
    ];

    private const STAGE_LABELS = [
        'CONFIRMED' => 'Pedido confirmado na 99Food',
        'READY' => 'Pedido pronto na 99Food',
        'DISPATCHED' => 'Pedido saiu para entrega (99Food)',
        'ARRIVED' => 'Entregador chegou ao cliente (99Food)',
        'FINISHED' => 'Pedido concluído na 99Food',
    ];

    /**
     * @param  string  $source  'veddi' (ação da loja nesta tela) ou 'food99_event'
     * @return bool se algo mudou (status local ou etapa na 99)
     */
    public function advance(Order $order, string $stage, ?int $userId = null, string $source = 'food99_event', ?int $eventId = null): bool
    {
        $newRank = Food99OrderDetails::STAGE_RANK[$stage] ?? null;
        if ($newRank === null) {
            return false;
        }

        $result = DB::transaction(function () use ($order, $stage, $newRank, $userId, $source, $eventId) {
            $locked = Order::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
            $details = Food99OrderDetails::for($locked);

            if ($details->stage() === 'CANCELLED' || in_array($locked->status, ['cancelled', 'refunded'], true)) {
                return null;
            }

            $metadataChanged = $newRank > $details->stageRank();
            $previousStatus = $locked->status;
            $targetStatus = $this->localStatusFor($locked, $stage);
            $statusChanged = $targetStatus !== null
                && (self::LOCAL_RANK[$targetStatus] ?? 0) > (self::LOCAL_RANK[$previousStatus] ?? 0);

            if (! $metadataChanged && ! $statusChanged) {
                return null;
            }

            $attributes = [];
            if ($metadataChanged) {
                $metadata = $locked->external_metadata ?? [];
                $metadata['food99_stage'] = $stage;
                $metadata['food99_history'][] = ['stage' => $stage, 'at' => now()->toIso8601String(), 'source' => $source];
                $attributes['external_metadata'] = $metadata;
            }
            if ($statusChanged) {
                $attributes['status'] = $targetStatus;
            }
            $locked->update($attributes);

            if ($statusChanged) {
                app(OrderService::class)->recordStatusHistory(
                    $locked, $userId, $previousStatus, $targetStatus, self::STAGE_LABELS[$stage] ?? null,
                    array_filter(['source' => $source, 'food99_webhook_event_id' => $eventId, 'food99_stage' => $stage]),
                );
            }

            if ($stage === 'FINISHED') {
                $this->settlePendingPayments($locked);
            }

            return [$locked, $statusChanged];
        });

        if ($result === null) {
            return false;
        }

        [$updated, $statusChanged] = $result;
        $order->setRawAttributes($updated->getAttributes(), true);
        $statusChanged ? OrderStatusUpdated::dispatch($order) : Food99OrderUpdated::dispatch($order);

        Log::channel('food99')->info('99Food: etapa do pedido sincronizada', [
            'order_id' => $order->id,
            'food99_stage' => $stage,
            'status' => $order->status,
            'source' => $source,
        ]);

        return true;
    }

    /**
     * Cancelamento confirmado na 99 (9xx), de qualquer origem. Único ponto que devolve o
     * estoque (e o cupom, pelo caminho padrão do StockService) de pedido 99Food.
     *
     * @param  array{origin: ?string, code: ?int, reason: ?string}  $cancellation
     */
    public function cancel(Order $order, array $cancellation, ?int $eventId = null): bool
    {
        $changed = DB::transaction(function () use ($order, $cancellation, $eventId) {
            $locked = Order::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);

            if ($locked->status === 'cancelled') {
                return null;
            }

            $metadata = $locked->external_metadata ?? [];
            $metadata['food99_stage'] = 'CANCELLED';
            $metadata['cancellation'] = $cancellation;
            if (($metadata['cancellation_request']['status'] ?? null) === 'requested') {
                $metadata['cancellation_request']['status'] = 'accepted';
            }

            $previousStatus = $locked->status;
            $reason = $this->cancellationText($cancellation);
            $locked->update([
                'status' => 'cancelled',
                'external_metadata' => $metadata,
                'cancellation_reason' => mb_substr($reason, 0, 500),
                'cancelled_at' => now(),
                'supply_kept_on_cancel' => $locked->supply_kept_on_cancel ?? SupplyStockService::shouldKeepOnCancel($previousStatus, $locked),
            ]);

            app(OrderService::class)->recordStatusHistory(
                $locked, null, $previousStatus, 'cancelled', $reason,
                array_filter(['source' => 'food99_event', 'food99_webhook_event_id' => $eventId, 'food99_stage' => 'CANCELLED', 'code' => $cancellation['code'] ?? null]),
            );

            // Dentro da transação: falhou aqui, o pedido não fica cancelado e o job tenta de novo.
            // Fora dela, a nova tentativa pararia em "já cancelado" com o estoque ainda baixado.
            app(StockService::class)->restoreForOrder($locked);

            return $locked;
        });

        if ($changed === null) {
            return false;
        }

        $order->setRawAttributes($changed->getAttributes(), true);
        OrderStatusUpdated::dispatch($order);

        Log::channel('food99')->info('99Food: pedido cancelado', [
            'order_id' => $order->id,
            'code' => $cancellation['code'] ?? null,
        ]);

        return true;
    }

    /**
     * Aplica estorno proporcional de estoque (revenda + insumos) em cancelamento parcial da 99Food.
     * Idempotente via `external_metadata.partial_stock_restored[mdu_id]`.
     *
     * @param  array<string, int>  $cancelledByMdu  mdu_id => quantidade cancelada (delta ou acumulada)
     * @param  bool  $cumulative  true quando o valor vem de `submit_refund_amount` (total acumulado na 99)
     */
    public function applyPartialCancellationStock(Order $order, array $cancelledByMdu, bool $cumulative = false): void
    {
        if ($cancelledByMdu === []) {
            return;
        }

        $updated = DB::transaction(function () use ($order, $cancelledByMdu, $cumulative) {
            $locked = Order::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);

            if (in_array($locked->status, ['cancelled', 'refunded'], true)) {
                return null;
            }

            $metadata = $locked->external_metadata ?? [];
            $metaItems = array_values(is_array($metadata['order_items'] ?? null) ? $metadata['order_items'] : []);
            $alreadyRestored = is_array($metadata['partial_stock_restored'] ?? null) ? $metadata['partial_stock_restored'] : [];
            $orderItems = $locked->items()->orderBy('id')->get()->values();

            $metaIndexByMdu = [];
            foreach ($metaItems as $idx => $metaItem) {
                $mdu = (string) ($metaItem['mdu_id'] ?? '');
                if ($mdu !== '') {
                    $metaIndexByMdu[$mdu] = [$idx, $metaItem];
                }
            }

            $stockService = app(StockService::class);
            $changed = false;
            $needsSupplySync = false;

            foreach ($cancelledByMdu as $mduId => $amount) {
                $mduKey = (string) $mduId;
                $amount = max(0, (int) $amount);
                if ($mduKey === '' || $amount <= 0) {
                    continue;
                }

                $previouslyRestored = (int) ($alreadyRestored[$mduKey] ?? 0);
                $delta = $cumulative ? max(0, $amount - $previouslyRestored) : $amount;
                if ($delta <= 0) {
                    continue;
                }

                $entry = $metaIndexByMdu[$mduKey] ?? null;
                $metaIdx = $entry[0] ?? null;
                $metaItem = $entry[1] ?? null;

                $orderItem = ($metaIdx !== null && isset($orderItems[$metaIdx])) ? $orderItems[$metaIdx] : null;
                if (! $orderItem && is_array($metaItem)) {
                    $appItemId = (string) ($metaItem['app_item_id'] ?? '');
                    if (preg_match('/^veddi-p(\d+)$/', $appItemId, $m) === 1) {
                        $orderItem = $orderItems->firstWhere('product_id', (int) $m[1]);
                    }
                    if (! $orderItem && ! empty($metaItem['name'])) {
                        $targetName = mb_strtolower(trim((string) $metaItem['name']));
                        $orderItem = $orderItems->first(fn ($i) => mb_strtolower(trim((string) $i->product_name)) === $targetName);
                    }
                }

                if (! $orderItem) {
                    continue;
                }

                $currentQty = (int) $orderItem->quantity;
                $restoreQty = min($delta, $currentQty);
                if ($restoreQty <= 0) {
                    continue;
                }

                $newQty = max(0, $currentQty - $restoreQty);
                $orderItem->update([
                    'quantity' => $newQty,
                    'subtotal' => round((float) $orderItem->unit_price * $newQty, 2),
                ]);

                if ($orderItem->product_id !== null) {
                    $stockService->restoreQuantity($locked, (int) $orderItem->product_id, $restoreQty);
                } else {
                    $needsSupplySync = true;
                }

                $alreadyRestored[$mduKey] = $previouslyRestored + $restoreQty;
                $changed = true;
            }

            if (! $changed) {
                return null;
            }

            $metadata['partial_stock_restored'] = $alreadyRestored;
            $locked->update(['external_metadata' => $metadata]);

            if ($needsSupplySync) {
                SyncOrderSuppliesJob::dispatch($locked->id)->afterCommit();
            }

            return $locked;
        });

        if ($updated !== null) {
            $order->setRawAttributes($updated->getAttributes(), true);
        }
    }

    /** Grava chaves no snapshot 99Food do pedido sem mexer no status. */
    public function mergeMetadata(Order $order, array $data, bool $broadcast = true): void
    {
        $updated = DB::transaction(function () use ($order, $data) {
            $locked = Order::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
            $locked->update(['external_metadata' => array_merge($locked->external_metadata ?? [], $data)]);

            return $locked;
        });

        $order->setRawAttributes($updated->getAttributes(), true);

        if ($broadcast) {
            Food99OrderUpdated::dispatch($order);
        }
    }

    /** Pagamento na entrega conta como recebido quando a 99 conclui (ou a loja confirma o dinheiro). */
    public function settlePendingPayments(Order $order): void
    {
        $order->payments()
            ->where('payment_gateway', '99food')
            ->where('status', 'pending')
            ->update(['status' => 'paid', 'paid_at' => now()]);
    }

    private function localStatusFor(Order $order, string $stage): ?string
    {
        return match ($stage) {
            'CONFIRMED' => 'preparing',
            'READY' => 'ready',
            'DISPATCHED' => $order->isDeliveryOrder() ? 'out_for_delivery' : 'ready',
            'FINISHED' => 'delivered',
            default => null,
        };
    }

    private function cancellationText(array $cancellation): string
    {
        $code = isset($cancellation['code']) ? (int) $cancellation['code'] : null;
        $reason = $cancellation['reason'] ?? ($code ? (Food99OrderDetails::CANCEL_REASONS[$code] ?? null) : null);

        return trim('Cancelado na 99Food'.($reason ? ": {$reason}" : '').($code ? " (código {$code})" : ''));
    }
}

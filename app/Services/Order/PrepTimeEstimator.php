<?php

namespace App\Services\Order;

use App\Models\Branch;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Tempo real de preparo/entrega, alerta de atraso (SLA) e previsão de chegada (ETA) para o cliente (M-Ped-2).
 */
class PrepTimeEstimator
{
    public const DEFAULT_PREP_MINUTES = 20;

    public const DEFAULT_DELIVERY_MINUTES = 25;

    public const SLA_WARN_PERCENT = 75;

    /**
     * Tempo estimado de preparo (minutos) para o pedido: maior prep_time_minutes dos produtos
     * (ou padrão da filial), ajustado pela mediana recente da fila quando há amostra.
     */
    public static function estimatePrepMinutes(Order $order): int
    {
        $branch = $order->relationLoaded('branch')
            ? $order->branch
            : ($order->branch_id ? Branch::withoutGlobalScopes()->where('company_id', $order->company_id)->find($order->branch_id) : null);

        $branchDefault = max(5, (int) ($branch?->default_prep_time_minutes ?: self::DEFAULT_PREP_MINUTES));

        if ($order->exists) {
            $order->loadMissing('items.product');
        }

        $itemMax = 0;
        if ($order->relationLoaded('items')) {
            foreach ($order->items as $item) {
                $prep = (int) ($item->product?->prep_time_minutes ?? 0);
                if ($prep > $itemMax) {
                    $itemMax = $prep;
                }
            }
        }

        $base = $itemMax > 0 ? $itemMax : $branchDefault;

        if (! $order->branch_id) {
            return $base;
        }

        $recentMedian = self::recentBranchMedianPrepMinutes((int) $order->branch_id, (int) $order->company_id);
        if ($recentMedian === null) {
            return $base;
        }

        // Mistura 70% base do item + 30% ritmo real recente, travado em [0.8x, 2.0x] do base.
        $blended = (int) round($base * 0.7 + $recentMedian * 0.3);

        return max((int) round($base * 0.8), min((int) round($base * 2.0), $blended));
    }

    public static function estimateDeliveryMinutes(Order $order): int
    {
        $branch = $order->relationLoaded('branch')
            ? $order->branch
            : ($order->branch_id ? Branch::withoutGlobalScopes()->where('company_id', $order->company_id)->find($order->branch_id) : null);

        $area = trim((string) $order->deliveryAddressRecord?->neighborhood);
        if ($area !== '' && $branch) {
            $mean = Cache::remember('eta:'.$order->company_id.':'.$branch->id.':'.sha1($area), 300, function () use ($order, $area) {
                $samples = Order::withoutGlobalScopes()->where('company_id', $order->company_id)->where('branch_id', $order->branch_id)
                    ->where('status', 'delivered')->whereNotNull('dispatched_at')->where('delivered_at', '>=', now()->subDays(30))
                    ->whereHas('deliveryAddressRecord', fn ($q) => $q->where('neighborhood', $area))
                    ->latest('delivered_at')->limit(30)->get(['delivered_at', 'dispatched_at'])
                    ->map(fn ($o) => $o->dispatched_at->diffInMinutes($o->delivered_at))->filter(fn ($m) => $m > 0 && $m <= 240);

                return $samples->count() >= 3 ? (int) round($samples->avg()) : 0;
            });
            if ($mean) {
                return max(5, $mean);
            }
        }

        return max(5, (int) ($branch?->default_delivery_time_minutes ?: self::DEFAULT_DELIVERY_MINUTES));
    }

    /**
     * Aplica timestamps operacionais e previsões de pronto/entrega ao salvar mudança de status.
     */
    public static function applyStatusTimestamps(Order $order): void
    {
        if (! $order->isDirty('status')) {
            return;
        }

        $now = now();
        $status = (string) $order->status;

        if ($status === 'preparing') {
            $order->preparing_started_at ??= $now;
            $order->ready_at = null;
            if (! $order->estimated_ready_at) {
                $prepMinutes = self::estimatePrepMinutes($order);
                $order->estimated_ready_at = $now->copy()->addMinutes($prepMinutes);
                if ($order->order_type === 'delivery') {
                    $order->estimated_delivery_at = $order->estimated_ready_at->copy()->addMinutes(self::estimateDeliveryMinutes($order));
                }
            }
        } elseif ($status === 'ready') {
            $order->ready_at ??= $now;
            if ($order->order_type === 'delivery') {
                $order->estimated_delivery_at = $now->copy()->addMinutes(self::estimateDeliveryMinutes($order));
            }
        } elseif ($status === 'out_for_delivery') {
            $order->dispatched_at ??= $now;
            $order->estimated_delivery_at = $now->copy()->addMinutes(self::estimateDeliveryMinutes($order));
        } elseif ($status === 'delivered') {
            $order->delivered_at ??= $now;
        }
    }

    /**
     * Progresso de tempo no cartão do Kanban: percentual, minutos decorridos, meta e tom (ok/warn/danger).
     *
     * @return array{elapsed_minutes: int, target_minutes: int, pct: int, tone: string, delayed: bool}
     */
    public static function progress(Order $order): array
    {
        $now = now();
        $status = (string) $order->status;

        if ($status === 'out_for_delivery') {
            $startedAt = $order->dispatched_at ?? $order->updated_at ?? $order->created_at ?? $now;
            $target = $order->estimated_delivery_at
                ? max(5, (int) $startedAt->diffInMinutes($order->estimated_delivery_at))
                : self::estimateDeliveryMinutes($order);
        } else {
            $startedAt = $order->preparing_started_at ?? $order->chat_accepted_at ?? $order->created_at ?? $now;
            $target = $order->estimated_ready_at
                ? max(1, (int) $startedAt->diffInMinutes($order->estimated_ready_at))
                : self::estimatePrepMinutes($order);
        }

        if ($status === 'ready') {
            $now = $order->ready_at ?? $order->updated_at ?? $now;
        }

        $elapsed = max(0, (int) $startedAt->diffInMinutes($now));
        $pct = $target > 0 ? (int) round(($elapsed / $target) * 100) : 0;
        $delayed = $elapsed > $target;

        $tone = match (true) {
            $delayed => 'danger',
            $pct >= ($order->branch?->sla_warning_pct ?? self::SLA_WARN_PERCENT) => 'warn',
            default => 'ok',
        };

        return [
            'elapsed_minutes' => $elapsed,
            'target_minutes' => $target,
            'pct' => min(100, $pct),
            'tone' => $tone,
            'delayed' => $delayed,
        ];
    }

    /**
     * Faixa legível de previsão exibida ao cliente no acompanhamento ("entre 20:10 e 20:25").
     */
    public static function etaWindowLabel(Order $order): ?string
    {
        if (! in_array($order->status, ['paid', 'preparing', 'ready', 'out_for_delivery'], true)
            || ($order->status === 'ready' && $order->order_type !== 'delivery')) {
            return null;
        }

        $tz = (string) config('app.timezone', 'America/Sao_Paulo');
        $target = $order->order_type === 'delivery'
            ? ($order->estimated_delivery_at ?? ($order->estimated_ready_at?->copy()->addMinutes(self::estimateDeliveryMinutes($order))))
            : $order->estimated_ready_at;

        if (! $target) {
            $base = ($order->preparing_started_at ?? $order->created_at ?? now())->copy();
            $minutes = self::estimatePrepMinutes($order) + ($order->order_type === 'delivery' ? self::estimateDeliveryMinutes($order) : 0);
            $target = $base->addMinutes($minutes);
        }

        $center = Carbon::instance($target)->setTimezone($tz);
        $from = $center->copy()->subMinutes(5);
        $to = $center->copy()->addMinutes(10);

        if ($to->isPast()) {
            return null;
        }

        return 'entre '.$from->format('H:i').' e '.$to->format('H:i');
    }

    /**
     * Mediana real (em minutos) entre início de preparo e pronto na filial nas últimas 2 horas.
     */
    public static function recentBranchMedianPrepMinutes(int $branchId, int $companyId): ?int
    {
        $median = Cache::remember("prep_median:company:{$companyId}:branch:{$branchId}", 120, function () use ($branchId, $companyId) {
            $samples = Order::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNotNull('preparing_started_at')
                ->whereNotNull('ready_at')
                ->whereBetween('ready_at', [now()->subHours(2), now()])
                ->whereColumn('ready_at', '>=', 'preparing_started_at')
                ->latest('ready_at')
                ->limit(20)
                ->get(['preparing_started_at', 'ready_at'])
                ->map(fn (Order $o) => max(1, (int) $o->preparing_started_at->diffInMinutes($o->ready_at)));

            return $samples->count() >= 3 ? (int) round($samples->median()) : 0;
        });

        return $median ?: null;
    }
}

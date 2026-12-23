<?php

namespace App\Services\Delivery;

use App\Enums\OrderChannel;
use App\Events\DeliveryAssigned;
use App\Events\OrderStatusUpdated;
use App\Exceptions\Food99ApiException;
use App\Exceptions\IfoodApiException;
use App\Exceptions\KeetaApiException;
use App\Models\Address;
use App\Models\Branch;
use App\Models\DeliveryDriver;
use App\Models\DeliveryRun;
use App\Models\DeliveryRunStop;
use App\Models\ExternalDelivery;
use App\Models\Order;
use App\Services\Food99\Food99OrderActionService;
use App\Services\Ifood\IfoodOrderActionService;
use App\Services\Keeta\KeetaOrderActionService;
use App\Services\Order\OrderService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Despacho de entregas próprias (N3 fase 1): monta o romaneio, avança as paradas pelo app do
 * entregador e devolve à fila o que deu problema. Marketplace passa pela API dele antes do status
 * local, como na tela do pedido; entrega feita pela plataforma nunca entra aqui.
 */
class DispatchService
{
    public const MAX_STOPS = 4;

    /** Pedidos de entrega prontos da filial, na ordem em que ficaram prontos. */
    public function readyQuery(Branch $branch): Builder
    {
        return Order::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->deliveryOnly()
            ->where('status', 'ready')
            ->whereNotIn('id', DeliveryRunStop::withoutGlobalScopes()
                ->where('company_id', $branch->company_id)
                ->whereIn('status', DeliveryRunStop::OPEN_STATUSES)
                ->select('order_id'))
            ->whereNotIn('id', ExternalDelivery::withoutGlobalScopes()
                ->where('company_id', $branch->company_id)
                ->whereIn('status', ExternalDelivery::ACTIVE_STATUSES)
                ->select('order_id'))
            ->with(['deliveryAddressRecord', 'customer.addressRecord'])
            ->oldest('ready_at')
            ->oldest('id');
    }

    /** @return Collection<int, Order> só o que a loja leva: entrega da plataforma fica de fora. */
    public function readyOrders(Branch $branch): Collection
    {
        return $this->readyQuery($branch)->get()->reject(fn (Order $order) => $this->deliveredByPlatform($order))->values();
    }

    /**
     * Sugestão de agrupamento: pedidos prontos com até 10 min de diferença e até `delivery.radius_km`
     * do primeiro. Marketplace sai sozinho (cada despacho confirma na API dele).
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, int>
     */
    public function suggest(Collection $orders): array
    {
        $candidates = $orders->reject(fn (Order $order) => $order->isMarketplaceOrder())->values();
        $radius = (float) config('delivery.radius_km', 2) * 1000;

        foreach ($candidates as $first) {
            $firstAddr = $this->orderAddress($first);
            $group = $candidates->filter(fn (Order $other) => $other->id !== $first->id
                && $first->ready_at && $other->ready_at
                && abs($first->ready_at->diffInSeconds($other->ready_at)) < 600
                && ($this->distance($firstAddr, $this->orderAddress($other)) ?? PHP_INT_MAX) <= $radius);

            if ($group->isNotEmpty()) {
                return $group->take(self::MAX_STOPS - 1)->prepend($first)->pluck('id')->values()->all();
            }
        }

        return [];
    }

    /** @param  array<int, int>  $orderIds */
    public function dispatch(Branch $branch, int $driverId, array $orderIds, ?int $userId = null): DeliveryRun
    {
        $orderIds = array_values(array_unique(array_map('intval', $orderIds)));

        abort_unless($branch->hasModule('delivery'), 403);

        if ($orderIds === [] || count($orderIds) > self::MAX_STOPS) {
            throw ValidationException::withMessages(['ids' => 'Escolha de 1 a '.self::MAX_STOPS.' pedidos.']);
        }

        $run = DB::transaction(function () use ($branch, $driverId, $orderIds, $userId) {
            $companyId = $branch->company_id;

            $driver = DeliveryDriver::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('branch_id', $branch->id)
                ->where('active', true)
                ->lockForUpdate()
                ->find($driverId);

            if (! $driver || $driver->status !== 'available') {
                throw ValidationException::withMessages(['driverId' => 'Este entregador não está disponível.']);
            }

            $orders = $this->readyQuery($branch)->whereKey($orderIds)->lockForUpdate()->get();

            if ($orders->count() !== count($orderIds)) {
                throw ValidationException::withMessages(['ids' => 'A fila mudou: algum pedido já saiu ou deixou de estar pronto. Confira a lista.']);
            }

            if ($orders->contains(fn (Order $order) => $this->deliveredByPlatform($order))) {
                throw ValidationException::withMessages(['ids' => 'A entrega deste pedido é feita pelo marketplace.']);
            }

            if ($orders->count() > 1 && $orders->contains(fn (Order $order) => $order->isMarketplaceOrder())) {
                throw ValidationException::withMessages(['ids' => 'Despache cada pedido de marketplace sozinho: o marketplace confirma um despacho por vez.']);
            }

            if ($orders->contains(fn (Order $order) => $order->heldByTerminalAmount() || $order->hasPartialSplitPayment() || $order->requiresChatAcceptance())) {
                throw ValidationException::withMessages(['ids' => 'Há pedido com pagamento pendente ou sem aceite. Resolva na tela do pedido antes de despachar.']);
            }

            $run = DeliveryRun::create([
                'company_id' => $companyId,
                'branch_id' => $branch->id,
                'driver_id' => $driver->id,
                // Avulso não tem app: a rota já sai em andamento e o despacho conclui.
                'status' => $driver->user_id ? 'assigned' : 'in_progress',
                'dispatched_at' => now(),
            ]);

            $point = $branch->addressRecord;
            $meters = 0;
            $sequence = 0;

            foreach ($this->nearestNeighbourRoute($point, $orders) as $order) {
                $orderAddr = $this->orderAddress($order);
                $distance = $this->distance($point, $orderAddr);
                $point = $orderAddr;
                $meters += $distance ?? 0;

                DeliveryRunStop::create([
                    'company_id' => $companyId,
                    'delivery_run_id' => $run->id,
                    'order_id' => $order->id,
                    'sequence' => ++$sequence,
                    'status' => 'pending',
                    'driver_fee_cents' => $this->stopFee($driver, $distance),
                    'confirmation_code' => sprintf('%04d', random_int(0, 9999)),
                ]);

                $this->markOutForDelivery($order, $driver, $userId);
            }

            $run->update(['total_distance_km' => round($meters / 1000, 3)]);
            $driver->update(['status' => 'on_route']);

            return $run;
        });

        if ($run->driver?->user_id) {
            rescue(fn () => event(new DeliveryAssigned($run->driver->user_id)), report: false);
        }

        return $run;
    }

    /**
     * Ação do entregador (ou do despacho, no avulso) na parada atual: só a primeira parada aberta
     * do romaneio aceita ação, na ordem.
     */
    public function advanceStop(DeliveryDriver $driver, int $stopId, string $action, ?string $reason = null, ?string $code = null, ?int $userId = null): void
    {
        if (! in_array($action, ['arrive', 'delivered', 'failed'], true)) {
            abort(422);
        }

        DB::transaction(function () use ($driver, $stopId, $action, $reason, $code, $userId) {
            $companyId = $driver->company_id;

            $run = DeliveryRun::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('branch_id', $driver->branch_id)
                ->where('driver_id', $driver->id)
                ->whereIn('status', DeliveryRun::OPEN_STATUSES)
                ->lockForUpdate()
                ->first();

            $stop = $run ? DeliveryRunStop::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('delivery_run_id', $run->id)
                ->whereIn('status', DeliveryRunStop::OPEN_STATUSES)
                ->orderBy('sequence')
                ->lockForUpdate()
                ->first() : null;

            if (! $stop || $stop->id !== $stopId) {
                throw ValidationException::withMessages(['stop' => 'Esta entrega já foi registrada ou não é a próxima da rota.']);
            }

            if ($run->status === 'assigned') {
                $run->update(['status' => 'in_progress']);
            }

            $order = Order::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('branch_id', $driver->branch_id)
                ->lockForUpdate()
                ->findOrFail($stop->order_id);

            // Cancelado pela loja ou pelo marketplace no caminho: sai da rota como ocorrência.
            if ($order->isClosed()) {
                $stop->update(['status' => 'failed', 'failure_reason' => 'Pedido cancelado durante a rota.']);
                $this->closeRunIfDone($run, $driver);

                return;
            }

            if ($action === 'arrive') {
                $stop->update(['status' => 'en_route', 'arrived_at' => $stop->arrived_at ?? now()]);

                return;
            }

            if ($action === 'failed') {
                $reason = trim((string) $reason);

                if ($reason === '') {
                    throw ValidationException::withMessages(['reason' => 'Descreva o problema para a loja.']);
                }

                $stop->update(['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 500)]);
                $this->closeRunIfDone($run, $driver);

                return;
            }

            if (! in_array($order->status, ['out_for_delivery', 'delivered'], true)) {
                throw ValidationException::withMessages(['stop' => 'O pedido mudou de etapa na loja. Fale com o despacho.']);
            }

            // Código da loja é opcional; quando digitado, precisa bater. Em marketplace o código pertence à plataforma.
            if (! $order->isMarketplaceOrder() && filled($code)) {
                $key = "delivery-code:{$companyId}:{$stop->id}";
                if (RateLimiter::tooManyAttempts($key, 5)) {
                    throw ValidationException::withMessages(['code' => 'Muitas tentativas. Aguarde um minuto e tente novamente.']);
                }

                if (! hash_equals((string) $stop->confirmation_code, (string) $code)) {
                    RateLimiter::hit($key, 60);

                    throw ValidationException::withMessages(['code' => 'Código de confirmação não confere.']);
                }

                RateLimiter::clear($key);
            }

            if ($order->status !== 'delivered') {
                $this->markDelivered($order, $code, $userId);
            }

            $stop->update(['status' => 'delivered', 'delivered_at' => now()]);
            $this->closeRunIfDone($run, $driver);
        });
    }

    /**
     * Ocorrência tratada pela loja. `$requeue` devolve o pedido próprio a "Pronto" para sair em outra
     * rota; marketplace é tratado na tela do pedido (a API dele não volta etapa).
     */
    public function resolveFailure(Branch $branch, int $stopId, bool $requeue, ?int $userId = null): bool
    {
        return DB::transaction(function () use ($branch, $stopId, $requeue, $userId) {
            $stop = DeliveryRunStop::withoutGlobalScopes()
                ->where('company_id', $branch->company_id)
                ->where('status', 'failed')
                ->whereNull('resolved_at')
                ->whereIn('delivery_run_id', DeliveryRun::withoutGlobalScopes()
                    ->where('company_id', $branch->company_id)
                    ->where('branch_id', $branch->id)
                    ->select('id'))
                ->lockForUpdate()
                ->find($stopId);

            if (! $stop) {
                throw ValidationException::withMessages(['stop' => 'Esta ocorrência já foi tratada.']);
            }

            $requeued = false;

            if ($requeue) {
                $order = Order::withoutGlobalScopes()
                    ->where('company_id', $branch->company_id)
                    ->where('branch_id', $branch->id)
                    ->lockForUpdate()
                    ->findOrFail($stop->order_id);

                if ($order->isMarketplaceOrder()) {
                    throw ValidationException::withMessages(['stop' => 'Pedido de marketplace não volta para a fila: trate na tela do pedido.']);
                }

                if ($order->status === 'out_for_delivery') {
                    $this->transition($order, 'ready', $userId);
                    $requeued = true;
                }
            }

            $stop->update(['resolved_at' => now()]);

            return $requeued;
        });
    }

    /** Ordem de visita pelo vizinho mais próximo, a partir da filial. Sem coordenadas, mantém a fila. */
    private function nearestNeighbourRoute(?Address $start, Collection $orders): Collection
    {
        $route = collect();
        $point = $start;
        $remaining = $orders->values();

        while ($remaining->isNotEmpty()) {
            $next = $remaining->sortBy(fn (Order $order) => $this->distance($point, $this->orderAddress($order)) ?? PHP_INT_MAX)->first();
            $route->push($next);
            $point = $this->orderAddress($next);
            $remaining = $remaining->reject(fn (Order $order) => $order->is($next))->values();
        }

        return $route;
    }

    private function orderAddress(Order $order): ?Address
    {
        return $order->deliveryAddressRecord ?? $order->customer?->addressRecord;
    }

    private function stopFee(DeliveryDriver $driver, ?int $meters): int
    {
        $fee = in_array($driver->payout_model, ['per_delivery', 'hybrid'], true) ? $driver->payout_per_delivery_cents : 0;

        if (in_array($driver->payout_model, ['per_km', 'hybrid'], true) && $driver->payout_per_km_cents > 0) {
            if ($meters === null) {
                throw ValidationException::withMessages(['ids' => 'Repasse por km precisa da localização da filial e dos endereços. Confira o endereço da filial ou mude o repasse do entregador.']);
            }

            // Centavos por km sobre metros, arredondado: 1.250 m a R$ 1,00/km = 125 centavos.
            $fee += intdiv($meters * $driver->payout_per_km_cents + 500, 1000);
        }

        return $fee;
    }

    private function markOutForDelivery(Order $order, DeliveryDriver $driver, ?int $userId): void
    {
        $this->callMarketplace(fn () => match ($order->channel) {
            OrderChannel::Ifood->value => app(IfoodOrderActionService::class)->dispatch($order, $userId),
            OrderChannel::Food99->value => app(Food99OrderActionService::class)->dispatch($order, $userId, $driver->name, $driver->phone),
            OrderChannel::Keeta->value => app(KeetaOrderActionService::class)->dispatch($order, $userId),
            default => $this->transition($order, 'out_for_delivery', $userId),
        });
    }

    private function markDelivered(Order $order, ?string $code, ?int $userId): void
    {
        $this->callMarketplace(fn () => match ($order->channel) {
            // O iFood conclui sozinho a entrega própria: o status local vem pelo evento dele.
            OrderChannel::Ifood->value => null,
            OrderChannel::Food99->value => app(Food99OrderActionService::class)->markDelivered($order, $userId, $code),
            OrderChannel::Keeta->value => app(KeetaOrderActionService::class)->markDelivered($order, $userId),
            default => $this->transition($order, 'delivered', $userId),
        }, 'stop');
    }

    /** Falha da API do marketplace vira mensagem na tela e desfaz o romaneio (transação). */
    private function callMarketplace(Closure $action, string $errorKey = 'ids'): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages([$errorKey => match (true) {
                $e instanceof IfoodApiException => IfoodApiException::messageFor($e),
                $e instanceof Food99ApiException => Food99ApiException::messageFor($e),
                $e instanceof KeetaApiException => KeetaApiException::messageFor($e),
                $e instanceof RuntimeException => $e->getMessage(),
                default => 'O marketplace não respondeu. Tente de novo em instantes.',
            }]);
        }
    }

    private function transition(Order $order, string $status, ?int $userId): void
    {
        $previous = $order->status;
        $order->update(['status' => $status]);
        app(OrderService::class)->recordStatusHistory($order, $userId, $previous, $status);

        DB::afterCommit(fn () => rescue(fn () => OrderStatusUpdated::dispatch($order->fresh()), report: false));
    }

    private function closeRunIfDone(DeliveryRun $run, DeliveryDriver $driver): void
    {
        $stops = DeliveryRunStop::withoutGlobalScopes()->where('company_id', $run->company_id)->where('delivery_run_id', $run->id);

        if ((clone $stops)->whereIn('status', DeliveryRunStop::OPEN_STATUSES)->exists()) {
            return;
        }

        $run->update([
            'status' => 'completed',
            'completed_at' => now(),
            'driver_fee_cents' => (int) (clone $stops)->where('status', 'delivered')->sum('driver_fee_cents'),
        ]);

        $driver->update(['status' => 'available', 'last_lat' => null, 'last_lng' => null, 'last_location_at' => null]);
    }

    private function deliveredByPlatform(Order $order): bool
    {
        return $order->isMarketplaceOrder() && (bool) $order->marketplaceDetails()?->isDeliveredByPlatform();
    }

    /** Distância em linha reta (Haversine), em metros. */
    private function distance(?Address $from, ?Address $to): ?int
    {
        if ($from?->latitude === null || $from->longitude === null || $to?->latitude === null || $to->longitude === null) {
            return null;
        }

        $h = sin(deg2rad($to->latitude - $from->latitude) / 2) ** 2
            + cos(deg2rad($from->latitude)) * cos(deg2rad($to->latitude)) * sin(deg2rad($to->longitude - $from->longitude) / 2) ** 2;

        return (int) round(12_742_000 * asin(sqrt(min(1, $h))));
    }
}

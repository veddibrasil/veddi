<?php

namespace App\Services\Delivery;

use App\Contracts\DeliveryProviderInterface;
use App\Models\Company;
use App\Models\ExternalDelivery;
use App\Models\ExternalDeliveryWebhookEvent;
use App\Models\Order;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Orquestração de entrega terceirizada / sob demanda (N3 fase 2, onda 4).
 */
class ExternalDeliveryService
{
    public function __construct(private readonly DeliveryProviderInterface $provider) {}

    public static function enabledFor(int $companyId): bool
    {
        $ids = config('delivery.external_company_ids', []);

        return $companyId > 0
            && (bool) config('delivery.external_enabled', true)
            && ($ids === [] || in_array($companyId, $ids, true));
    }

    /** @return array{quote_id: string, fee_cents: int, eta_pickup_minutes: int, eta_delivery_minutes: int, expires_at: string} */
    public function quote(Order $order): array
    {
        if (! self::enabledFor((int) $order->company_id)) {
            abort(403);
        }

        if ($order->order_type !== 'delivery') {
            throw ValidationException::withMessages(['order' => 'Apenas pedidos de entrega podem acionar entregador parceiro.']);
        }

        return $this->provider->quote($order);
    }

    public function request(Order $order, string $quoteId, int $quotedFeeCents): ExternalDelivery
    {
        if (! self::enabledFor((int) $order->company_id)) {
            abort(403);
        }

        $active = ExternalDelivery::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('order_id', $order->id)
            ->whereIn('status', ExternalDelivery::ACTIVE_STATUSES)
            ->exists();

        if ($active) {
            throw ValidationException::withMessages(['order' => 'Já existe uma solicitação de entregador parceiro ativa para este pedido.']);
        }

        $result = $this->provider->requestDelivery($order, $quoteId);

        $delivery = DB::transaction(function () use ($order, $quoteId, $quotedFeeCents, $result) {
            $delivery = ExternalDelivery::withoutGlobalScopes()->create([
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'order_id' => $order->id,
                'provider' => $this->provider->name(),
                'external_id' => $result['external_id'],
                'quote_id' => $quoteId,
                'quoted_fee_cents' => max(0, $quotedFeeCents),
                'final_fee_cents' => $result['fee_cents'] ?? $quotedFeeCents,
                'status' => $result['status'],
                'tracking_url' => $result['tracking_url'],
                'raw_meta' => $result['raw'],
            ]);

            if ($order->status === 'ready') {
                $order->update([
                    'status' => 'out_for_delivery',
                    'dispatched_at' => $order->dispatched_at ?? now(),
                ]);
            }

            return $delivery;
        });

        return $delivery;
    }

    public function cancel(ExternalDelivery $delivery, string $reason = 'Cancelado pela loja'): ExternalDelivery
    {
        if (in_array($delivery->status, [ExternalDelivery::STATUS_DELIVERED, ExternalDelivery::STATUS_CANCELLED], true)) {
            return $delivery;
        }

        $this->provider->cancelDelivery($delivery, $reason);
        $delivery->update(['status' => ExternalDelivery::STATUS_CANCELLED]);

        return $delivery->refresh();
    }

    public function processWebhook(string $providerName, Request $request): array
    {
        $parsed = $this->provider->parseWebhook($request);
        $eventKey = $parsed['event_key'];

        $inserted = DB::transaction(function () use ($providerName, $parsed, $eventKey) {
            $exists = ExternalDeliveryWebhookEvent::query()
                ->where('provider', $providerName)
                ->where('event_key', $eventKey)
                ->exists();

            if ($exists) {
                return null;
            }

            return ExternalDeliveryWebhookEvent::create([
                'provider' => $providerName,
                'event_key' => $eventKey,
                'external_id' => $parsed['external_id'] ?: null,
                'payload' => $parsed['raw'],
            ]);
        });

        if (! $inserted) {
            return ['status' => 'duplicate'];
        }

        $delivery = ExternalDelivery::withoutGlobalScopes()
            ->where('provider', $providerName)
            ->where('external_id', $parsed['external_id'])
            ->first();

        if (! $delivery) {
            $inserted->update(['processed_at' => now()]);

            return ['status' => 'ignored'];
        }

        DB::transaction(function () use ($delivery, $parsed, $eventKey, $inserted) {
            $updates = [
                'status' => $parsed['status'],
                'last_event_key' => $eventKey,
            ];
            if ($parsed['driver_name']) {
                $updates['driver_name'] = $parsed['driver_name'];
            }
            if ($parsed['driver_phone_masked']) {
                $updates['driver_phone_masked'] = $parsed['driver_phone_masked'];
            }
            if ($parsed['tracking_url']) {
                $updates['tracking_url'] = $parsed['tracking_url'];
            }
            if ($parsed['final_fee_cents'] !== null) {
                $updates['final_fee_cents'] = $parsed['final_fee_cents'];
            }

            $delivery->update($updates);

            $order = Order::withoutGlobalScopes()->find($delivery->order_id);
            if ($order && $parsed['status'] === ExternalDelivery::STATUS_DELIVERED && $order->status !== 'delivered') {
                $order->update([
                    'status' => 'delivered',
                    'delivered_at' => $order->delivered_at ?? now(),
                ]);
            }

            $inserted->update(['processed_at' => now()]);
        });

        if ($parsed['status'] === ExternalDelivery::STATUS_DELIVERED) {
            $this->postCostToFinanceSafely($delivery->fresh());
        }

        return ['status' => 'processed', 'delivery_id' => $delivery->id];
    }

    private function postCostToFinanceSafely(ExternalDelivery $delivery): void
    {
        try {
            if ($delivery->finance_entry_id !== null) {
                return;
            }

            $company = Company::withoutGlobalScopes()->find($delivery->company_id);
            if (! $company || ! $company->hasFinanceModule()) {
                return;
            }

            $amountCents = (int) ($delivery->final_fee_cents ?? $delivery->quoted_fee_cents);
            if ($amountCents <= 0) {
                return;
            }

            $setup = app(FinanceSetupService::class);
            $setup->ensure($company);
            $category = \App\Models\FinanceCategory::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereIn('system_key', ['fees.external_delivery', 'fees.delivery'])
                ->orderByRaw("CASE WHEN system_key = 'fees.external_delivery' THEN 0 ELSE 1 END")
                ->first();

            $date = now()->toDateString();
            $entry = app(FinanceLedger::class)->createEntry($company, [
                'branch_id' => $delivery->branch_id,
                'direction' => 'out',
                'category_id' => $category?->id,
                'description' => "Entrega parceira ({$delivery->provider}) — Pedido #{$delivery->order_id}",
                'amount' => $amountCents,
                'due_date' => $date,
                'competence_date' => $date,
                'source_type' => 'external_delivery',
                'source_key' => "ext_delivery:{$delivery->id}",
            ]);

            $delivery->update(['finance_entry_id' => $entry->id]);
        } catch (Throwable $e) {
            Log::warning('Entrega terceirizada: falha ao lançar custo no Financeiro', [
                'external_delivery_id' => $delivery->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}

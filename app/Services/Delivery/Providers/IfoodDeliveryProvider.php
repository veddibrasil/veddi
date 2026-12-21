<?php

namespace App\Services\Delivery\Providers;

use App\Contracts\DeliveryProviderInterface;
use App\Models\ExternalDelivery;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Conector iFood Envios / Entrega Sob Demanda (N3 fase 2, onda 4).
 */
class IfoodDeliveryProvider implements DeliveryProviderInterface
{
    public function name(): string
    {
        return 'ifood_envios';
    }

    public function quote(Order $order): array
    {
        $baseUrl = rtrim((string) config('delivery.ifood_envios.base_url', ''), '/');
        $apiKey = (string) config('delivery.ifood_envios.api_key', '');

        if ($baseUrl !== '' && $apiKey !== '') {
            $response = Http::withToken($apiKey)->timeout(10)->post("{$baseUrl}/quotes", [
                'order_reference' => (string) $order->id,
                'destination' => [
                    'address' => $order->delivery_address,
                    'zip' => $order->deliveryAddressRecord?->zip_code,
                ],
            ]);

            if (! $response->successful()) {
                throw new RuntimeException('Falha ao obter cotação da entrega sob demanda.');
            }

            $json = $response->json();

            return [
                'quote_id' => (string) ($json['quote_id'] ?? Str::uuid()),
                'fee_cents' => max(0, (int) ($json['fee_cents'] ?? 0)),
                'eta_pickup_minutes' => (int) ($json['eta_pickup_minutes'] ?? 10),
                'eta_delivery_minutes' => (int) ($json['eta_delivery_minutes'] ?? 30),
                'expires_at' => (string) ($json['expires_at'] ?? now()->addMinutes(5)->toIso8601String()),
            ];
        }

        // Simulação só fora de produção: sem credencial real, produção nunca finge que chamou um entregador.
        if (app()->isProduction()) {
            throw new RuntimeException('Entrega parceira ainda não configurada.');
        }

        // Fallback local/homologação quando credencial externa ainda não foi preenchida.
        $baseFee = max(100, (int) config('delivery.ifood_envios.base_fee_cents', 990));

        return [
            'quote_id' => 'qt_'.Str::lower(Str::random(16)),
            'fee_cents' => $baseFee,
            'eta_pickup_minutes' => 10,
            'eta_delivery_minutes' => 28,
            'expires_at' => now()->addMinutes(5)->toIso8601String(),
        ];
    }

    public function requestDelivery(Order $order, string $quoteId): array
    {
        $baseUrl = rtrim((string) config('delivery.ifood_envios.base_url', ''), '/');
        $apiKey = (string) config('delivery.ifood_envios.api_key', '');

        if ($baseUrl !== '' && $apiKey !== '') {
            $response = Http::withToken($apiKey)->timeout(10)->post("{$baseUrl}/deliveries", [
                'quote_id' => $quoteId,
                'order_reference' => (string) $order->id,
            ]);

            if (! $response->successful()) {
                throw new RuntimeException('Não foi possível solicitar o entregador parceiro.');
            }

            $json = $response->json();

            return [
                'external_id' => (string) ($json['external_id'] ?? $json['id'] ?? Str::uuid()),
                'status' => ExternalDelivery::STATUS_REQUESTED,
                'fee_cents' => max(0, (int) ($json['fee_cents'] ?? config('delivery.ifood_envios.base_fee_cents', 990))),
                'tracking_url' => isset($json['tracking_url']) ? (string) $json['tracking_url'] : null,
                'raw' => is_array($json) ? $json : [],
            ];
        }

        if (app()->isProduction()) {
            throw new RuntimeException('Entrega parceira ainda não configurada.');
        }

        return [
            'external_id' => 'ext_'.Str::lower(Str::random(16)),
            'status' => ExternalDelivery::STATUS_REQUESTED,
            'fee_cents' => max(100, (int) config('delivery.ifood_envios.base_fee_cents', 990)),
            'tracking_url' => null,
            'raw' => ['simulated' => true, 'quote_id' => $quoteId],
        ];
    }

    public function cancelDelivery(ExternalDelivery $delivery, string $reason): void
    {
        $baseUrl = rtrim((string) config('delivery.ifood_envios.base_url', ''), '/');
        $apiKey = (string) config('delivery.ifood_envios.api_key', '');

        if ($baseUrl !== '' && $apiKey !== '' && $delivery->external_id) {
            Http::withToken($apiKey)->timeout(10)->post("{$baseUrl}/deliveries/{$delivery->external_id}/cancel", [
                'reason' => $reason,
            ]);
        }
    }

    public function parseWebhook(Request $request): array
    {
        $secret = (string) config('delivery.external_webhook_secret', '');
        if ($secret !== '') {
            $signature = (string) $request->header('X-Delivery-Signature', '');
            $expected = hash_hmac('sha256', $request->getContent(), $secret);
            if (! hash_equals($expected, $signature)) {
                abort(401, 'Assinatura de webhook inválida.');
            }
        }

        $data = $request->all();
        $externalId = (string) ($data['external_id'] ?? $data['delivery_id'] ?? '');
        $status = (string) ($data['status'] ?? '');
        $eventKey = (string) ($data['event_id'] ?? $data['event_key'] ?? hash('sha256', $externalId.'|'.$status.'|'.($data['timestamp'] ?? '')));

        $mappedStatus = match (strtolower($status)) {
            'driver_assigned', 'assigned' => ExternalDelivery::STATUS_DRIVER_ASSIGNED,
            'picked_up', 'in_transit', 'dispatched' => ExternalDelivery::STATUS_PICKED_UP,
            'delivered', 'completed' => ExternalDelivery::STATUS_DELIVERED,
            'cancelled', 'canceled' => ExternalDelivery::STATUS_CANCELLED,
            'failed' => ExternalDelivery::STATUS_FAILED,
            default => ExternalDelivery::STATUS_REQUESTED,
        };

        return [
            'event_key' => $eventKey,
            'external_id' => $externalId,
            'status' => $mappedStatus,
            'driver_name' => isset($data['driver_name']) ? mb_substr((string) $data['driver_name'], 0, 120) : null,
            'driver_phone_masked' => isset($data['driver_phone_masked']) ? mb_substr((string) $data['driver_phone_masked'], 0, 40) : null,
            'tracking_url' => isset($data['tracking_url']) ? mb_substr((string) $data['tracking_url'], 0, 500) : null,
            'final_fee_cents' => isset($data['final_fee_cents']) ? max(0, (int) $data['final_fee_cents']) : null,
            'raw' => $data,
        ];
    }
}

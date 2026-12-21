<?php

namespace App\Contracts;

use App\Models\ExternalDelivery;
use App\Models\Order;
use Illuminate\Http\Request;

interface DeliveryProviderInterface
{
    public function name(): string;

    /**
     * @return array{quote_id: string, fee_cents: int, eta_pickup_minutes: int, eta_delivery_minutes: int, expires_at: string}
     */
    public function quote(Order $order): array;

    /**
     * @return array{external_id: string, status: string, fee_cents: int, tracking_url: ?string, raw: array<string, mixed>}
     */
    public function requestDelivery(Order $order, string $quoteId): array;

    public function cancelDelivery(ExternalDelivery $delivery, string $reason): void;

    /**
     * @return array{event_key: string, external_id: string, status: string, driver_name: ?string, driver_phone_masked: ?string, tracking_url: ?string, final_fee_cents: ?int, raw: array<string, mixed>}
     */
    public function parseWebhook(Request $request): array;
}

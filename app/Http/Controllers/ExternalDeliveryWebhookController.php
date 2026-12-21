<?php

namespace App\Http\Controllers;

use App\Services\Delivery\ExternalDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExternalDeliveryWebhookController extends Controller
{
    public function __invoke(string $provider, Request $request, ExternalDeliveryService $service): JsonResponse
    {
        if (! config('delivery.external_enabled', true)) {
            return response()->json(['status' => 'disabled'], 200);
        }

        $result = $service->processWebhook($provider, $request);

        return response()->json($result, 200);
    }
}

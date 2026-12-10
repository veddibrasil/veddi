<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\ExternalApi\ApiContext;
use App\Services\ExternalApi\ApiStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Empresa e filiais: situação, horários, pausas, entrega e formas de pagamento. */
class StoreController extends ApiController
{
    public function __construct(private ApiContext $context, private ApiStore $store) {}

    public function company(): JsonResponse
    {
        return $this->data($this->store->company());
    }

    public function branches(): JsonResponse
    {
        return $this->data($this->store->branches());
    }

    public function branch(string $branch): JsonResponse
    {
        return $this->data($this->store->branch($this->context->branch($branch)));
    }

    public function status(string $branch): JsonResponse
    {
        return $this->data($this->store->status($this->context->branch($branch)));
    }

    public function hours(string $branch): JsonResponse
    {
        return $this->data($this->store->hours($this->context->branch($branch)));
    }

    public function pauses(string $branch): JsonResponse
    {
        return $this->data($this->store->pauses($this->context->branch($branch)));
    }

    public function scheduleSlots(Request $request, string $branch): JsonResponse
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        return $this->data($this->store->scheduleSlots($this->context->branch($branch), $request->query('date')));
    }

    public function delivery(string $branch): JsonResponse
    {
        return $this->data($this->store->delivery($this->context->branch($branch)));
    }

    public function deliveryFee(Request $request, string $branch): JsonResponse
    {
        $input = $request->validate(ApiStore::deliveryFeeRules());

        return $this->data($this->store->deliveryFeeQuote($this->context->branch($branch), $input['address'], (float) ($input['subtotal'] ?? 0)));
    }

    public function paymentMethods(Request $request, string $branch): JsonResponse
    {
        $request->validate(['order_type' => ['nullable', 'in:delivery,pickup']]);

        return $this->data($this->store->paymentMethods($this->context->branch($branch), $request->query('order_type')));
    }
}

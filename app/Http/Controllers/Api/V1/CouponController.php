<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\ExternalApi\ApiCheckoutService;
use App\Services\ExternalApi\ApiCouponQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CouponController extends ApiController
{
    public function __construct(private ApiCouponQuery $coupons, private ApiCheckoutService $checkout) {}

    public function index(): JsonResponse
    {
        return $this->data($this->coupons->list());
    }

    public function show(string $code): JsonResponse
    {
        return $this->data($this->coupons->find($code));
    }

    /** Valida o cupom contra um carrinho real: mesma conta da cotação e do pedido. */
    public function validateCoupon(Request $request): JsonResponse
    {
        return $this->data($this->checkout->couponCheck($request->all()));
    }
}

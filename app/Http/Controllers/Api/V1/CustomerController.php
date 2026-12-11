<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\ExternalApi\ApiCustomerQuery;
use App\Services\ExternalApi\ApiOrderInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends ApiController
{
    public function __construct(private ApiCustomerQuery $customers) {}

    public function show(Request $request): JsonResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:20']]);

        return $this->data($this->customers->find(ApiOrderInput::phone((string) $request->query('phone'))));
    }

    public function orders(Request $request, string $phone): JsonResponse
    {
        $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:20']]);

        return $this->data($this->customers->orders(ApiOrderInput::phone($phone), $request->integer('limit', 5)));
    }
}

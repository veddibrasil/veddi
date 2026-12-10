<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\ExternalApi\ApiCheckoutService;
use App\Services\ExternalApi\ApiContext;
use App\Services\ExternalApi\ApiOrderInput;
use App\Services\ExternalApi\ApiOrderPresenter;
use App\Services\ExternalApi\ApiOrderQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Cotação, criação, consulta, cancelamento e Pix dos pedidos da API. */
class OrderController extends ApiController
{
    public function __construct(
        private ApiContext $context,
        private ApiCheckoutService $checkout,
        private ApiOrderQuery $orders,
        private ApiOrderPresenter $presenter,
    ) {}

    public function quote(Request $request, string $branch): JsonResponse
    {
        $input = ApiOrderInput::validate($request->all(), forOrder: false);

        return $this->data($this->checkout->quote($this->context->branch($branch), $input));
    }

    public function store(Request $request): JsonResponse
    {
        $key = ApiOrderInput::idempotencyKey($request->header('Idempotency-Key'));
        $input = ApiOrderInput::validate($request->all(), forOrder: true);
        $result = $this->checkout->place($this->context->branch($input['branch_id']), $input, $key);

        return $this->data(
            $this->presenter->present($result['order']),
            $result['created'] ? 201 : 200,
            $result['created'] ? [] : ['Idempotent-Replayed' => 'true'],
        );
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:200'],
            'branch_id' => ['nullable', 'integer'],
            'external_id' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'updated_since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->paginated($this->orders->list($filters, $request->integer('per_page', 20), $request->integer('page', 1)));
    }

    public function show(string $order): JsonResponse
    {
        return $this->data($this->presenter->present($this->orders->find($order)));
    }

    public function cancel(Request $request, string $order): JsonResponse
    {
        $input = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return $this->data($this->presenter->present($this->checkout->cancel($this->orders->find($order), $input['reason'] ?? null)));
    }

    public function pix(string $order): JsonResponse
    {
        return $this->data($this->presenter->present($this->checkout->regeneratePix($this->orders->find($order))));
    }
}

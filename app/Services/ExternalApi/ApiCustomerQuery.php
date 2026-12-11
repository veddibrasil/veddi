<?php

namespace App\Services\ExternalApi;

use App\Enums\OrderChannel;
use App\Exceptions\ExternalApiException;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dados para pré-preencher o atendimento pelo telefone da conversa. Não devolve CPF (só se há um)
 * e não existe escrita: o cliente é gravado com o pedido, pelo buyer_data.
 */
class ApiCustomerQuery
{
    public function __construct(private ApiContext $context, private ApiOrderPresenter $presenter) {}

    /** @return array<string, mixed> */
    public function find(string $phone): array
    {
        $phone = $this->phone($phone);
        $companyId = $this->context->company()->id;

        $customer = Customer::withoutGlobalScopes()->where('company_id', $companyId)->where('phone', $phone)->first();
        if ($customer) {
            return [
                'phone' => $phone,
                'name' => $customer->name,
                'email' => $customer->email,
                'has_tax_id' => filled($customer->tax_id),
                'address' => filled($customer->address) ? [
                    'street' => $customer->address,
                    'number' => $customer->number,
                    'complement' => $customer->complement,
                    'neighborhood' => $customer->neighborhood,
                    'city' => $customer->city,
                    'state' => $customer->state,
                    'cep' => $customer->cep,
                ] : null,
                'source' => 'customer',
                'orders_count' => $this->ordersQuery($phone)->count(),
            ];
        }

        $last = $this->ordersQuery($phone)->latest('id')->first();
        if (! $last) {
            throw new ExternalApiException('customer_not_found', 'Nenhum cliente com este telefone.', 404);
        }

        $buyer = (array) $last->buyer_data;

        return [
            'phone' => $phone,
            'name' => $buyer['name'] ?? null,
            'email' => $buyer['email'] ?? null,
            'has_tax_id' => filled($buyer['tax_id'] ?? null),
            'address' => filled($buyer['address'] ?? null) ? [
                'street' => $buyer['address'],
                'number' => $buyer['number'] ?? null,
                'complement' => $buyer['complement'] ?? null,
                'neighborhood' => $buyer['neighborhood'] ?? null,
                'city' => $buyer['city'] ?? null,
                'state' => $buyer['state'] ?? null,
                'cep' => $buyer['cep'] ?? null,
            ] : null,
            'source' => 'last_order',
            'orders_count' => $this->ordersQuery($phone)->count(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function orders(string $phone, int $limit = 5): array
    {
        return $this->ordersQuery($this->phone($phone))
            ->with(['items', 'payments', 'coupon'])
            ->latest('id')
            ->limit(max(1, min(20, $limit)))
            ->get()
            ->map(fn (Order $order) => $this->presenter->present($order))
            ->all();
    }

    private function ordersQuery(string $phone): Builder
    {
        return Order::withoutGlobalScopes()
            ->where('company_id', $this->context->company()->id)
            ->where('channel', OrderChannel::WhatsApp->value)
            ->where('buyer_data->phone', $phone);
    }

    private function phone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (! preg_match('/^\d{10,11}$/', $digits)) {
            throw new ExternalApiException('validation_failed', 'Telefone inválido: use DDD + número (10 ou 11 dígitos).', 422, ['fields' => ['phone' => ['Telefone inválido.']]]);
        }

        return $digits;
    }
}

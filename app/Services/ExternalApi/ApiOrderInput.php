<?php

namespace App\Services\ExternalApi;

use App\Exceptions\ExternalApiException;
use App\Helpers\Validation as Rules;
use Illuminate\Support\Facades\Validator;

/**
 * Validação do corpo de cotação e de pedido, a mesma para a API e para as ferramentas MCP.
 * Telefone com DDI 55 (formato do WhatsApp) é aceito e normalizado para DDD + número.
 */
class ApiOrderInput
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(array $input, bool $forOrder): array
    {
        if (isset($input['customer']['phone'])) {
            $input['customer']['phone'] = self::phone((string) $input['customer']['phone']);
        }
        if (isset($input['customer']['tax_id'])) {
            $input['customer']['tax_id'] = preg_replace('/\D/', '', (string) $input['customer']['tax_id']);
        }

        $required = $forOrder ? 'required' : 'sometimes';

        return Validator::make($input, [
            'branch_id' => [$forOrder ? 'required' : 'sometimes', 'integer'],
            'external_id' => ['nullable', 'string', 'max:100'],
            'order_type' => ['required', 'in:delivery,pickup'],
            'scheduled_at' => ['nullable', 'date'],
            'customer' => [$required, 'array'],
            'customer.name' => ['required_with:customer', 'string', 'min:2', 'max:100'],
            'customer.phone' => ['required_with:customer', 'regex:/^\d{10,11}$/'],
            'customer.email' => ['nullable', 'email', 'max:200'],
            'customer.tax_id' => ['nullable', 'digits:11', function ($attribute, $value, $fail) {
                if (filled($value) && ! Rules::isValidCpf((string) $value)) {
                    $fail('CPF inválido.');
                }
            }],
            'address' => [$forOrder ? 'required_if:order_type,delivery' : 'nullable', 'array'],
            'address.street' => ['required_with:address', 'string', 'min:3', 'max:255'],
            'address.number' => ['required_with:address', 'string', 'max:20'],
            'address.complement' => ['nullable', 'string', 'max:100'],
            'address.neighborhood' => ['required_with:address', 'string', 'max:100'],
            'address.city' => ['required_with:address', 'string', 'max:100'],
            'address.state' => ['nullable', 'string', 'size:2'],
            'address.cep' => ['required_with:address', 'regex:/^\d{5}-?\d{3}$/'],
            'address.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'address.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'items.*.options' => ['nullable', 'array', 'max:50'],
            'items.*.options.*.group_id' => ['required', 'integer'],
            'items.*.options.*.option_id' => ['required', 'integer'],
            'items.*.options.*.quantity' => ['nullable', 'integer', 'min:1', 'max:99'],
            'payment' => [$required, 'array'],
            'payment.method' => ['required_with:payment', 'in:'.implode(',', ApiStore::PAYMENT_METHODS)],
            'payment.change_for' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:500'],
            'expected_total' => ['nullable', 'numeric', 'min:0'],
        ], [
            'customer.phone.regex' => 'Telefone inválido: use DDD + número (com ou sem 55).',
            'address.required_if' => 'Informe o endereço para pedido de entrega.',
        ])->validate();
    }

    /** Chave de idempotência do header/argumento: obrigatória para criar pedido. */
    public static function idempotencyKey(?string $key): string
    {
        $key = trim((string) $key);

        if (! preg_match('/^[A-Za-z0-9_\-:.]{8,100}$/', $key)) {
            throw new ExternalApiException('idempotency_key_required', 'Envie a chave de idempotência (header Idempotency-Key na API, idempotency_key no MCP): 8 a 100 caracteres (letras, números, _ - : .), única por pedido.', 400);
        }

        return $key;
    }

    public static function phone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return (strlen($digits) === 12 || strlen($digits) === 13) && str_starts_with($digits, '55')
            ? substr($digits, 2)
            : $digits;
    }
}

<?php

namespace App\Mcp\Tools\Concerns;

use App\Services\ExternalApi\ApiStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** Schema do carrinho (mesmo corpo de POST /quote e POST /orders), compartilhado pelas ferramentas. */
trait DescribesCart
{
    /** @return array<string, Type> */
    protected function cartSchema(JsonSchema $schema, bool $forOrder): array
    {
        return [
            'branch_id' => $schema->integer()->description('ID da filial (get_store_info).')->required(),
            'order_type' => $schema->string()->enum(ApiStore::ORDER_TYPES)->description('delivery (entrega) ou pickup (retirada).')->required(),
            'scheduled_at' => $schema->string()->description('Horário agendado (ISO 8601) de get_branch_hours com date; vazio = para agora.'),
            'customer' => $schema->object([
                'name' => $schema->string()->description('Nome do cliente.')->required(),
                'phone' => $schema->string()->description('Telefone do WhatsApp: DDD + número, com ou sem 55.')->required(),
                'tax_id' => $schema->string()->description('CPF (só números). Obrigatório para pix_online.'),
                'email' => $schema->string(),
            ])->description($forOrder ? 'Cliente (obrigatório).' : 'Cliente (opcional na cotação; necessário para limite de cupom por cliente).'),
            'address' => $schema->object([
                'cep' => $schema->string()->required(),
                'street' => $schema->string()->required(),
                'number' => $schema->string()->required(),
                'complement' => $schema->string(),
                'neighborhood' => $schema->string()->required(),
                'city' => $schema->string()->required(),
                'state' => $schema->string()->description('UF, 2 letras.'),
                'latitude' => $schema->number()->description('Quando o cliente compartilhar a localização.'),
                'longitude' => $schema->number(),
            ])->description('Endereço; obrigatório para delivery.'),
            'items' => $schema->array()->items($schema->object([
                'product_id' => $schema->integer()->required(),
                'quantity' => $schema->integer()->min(1)->max(99)->required(),
                'notes' => $schema->string()->description('Observação do item (ex.: sem cebola).'),
                'options' => $schema->array()->items($schema->object([
                    'group_id' => $schema->integer()->required(),
                    'option_id' => $schema->integer()->required(),
                    'quantity' => $schema->integer()->min(1),
                ]))->description('Opções escolhidas, respeitando min/max de cada grupo. Grupos fixed não são enviados.'),
            ]))->min(1)->description('Itens do carrinho. Nunca envie preço: o servidor calcula.')->required(),
            'payment' => $schema->object([
                'method' => $schema->string()->enum(ApiStore::PAYMENT_METHODS)->required(),
                'change_for' => $schema->number()->description('Só para cash: valor que o cliente vai entregar (troco).'),
            ])->description($forOrder ? 'Forma de pagamento (obrigatória).' : 'Forma de pagamento (valida restrição de cupom e troco).'),
            'coupon_code' => $schema->string()->description('Cupom que o cliente informou.'),
            'notes' => $schema->string()->description('Observação geral do pedido.'),
        ];
    }

    /**
     * Argumentos do carrinho, só com as chaves conhecidas (o resto é ignorado).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function cartInput(array $arguments): array
    {
        return array_intersect_key($arguments, array_flip([
            'branch_id', 'external_id', 'order_type', 'scheduled_at', 'customer', 'address', 'items', 'payment', 'coupon_code', 'notes',
        ]));
    }
}

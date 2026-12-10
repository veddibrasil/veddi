<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiContext;
use App\Services\ExternalApi\ApiStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('calculate_delivery_fee')]
#[Description('Taxa de entrega para o endereço do cliente: se atende, valor, se é grátis e o motivo quando não atende.')]
#[IsReadOnly]
#[IsIdempotent]
class CalculateDeliveryFee extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->description('ID da filial.')->required(),
            'address' => $schema->object([
                'cep' => $schema->string(),
                'street' => $schema->string(),
                'number' => $schema->string(),
                'neighborhood' => $schema->string()->required(),
                'city' => $schema->string(),
                'state' => $schema->string(),
                'latitude' => $schema->number(),
                'longitude' => $schema->number(),
            ])->required(),
            'subtotal' => $schema->number()->description('Subtotal dos itens, para frete grátis e pedido mínimo.'),
        ];
    }

    protected function run(Request $request): mixed
    {
        $input = $request->validate(ApiStore::deliveryFeeRules());

        return app(ApiStore::class)->deliveryFeeQuote(
            app(ApiContext::class)->branch($request->get('branch_id')),
            $input['address'],
            (float) ($input['subtotal'] ?? 0),
        );
    }
}

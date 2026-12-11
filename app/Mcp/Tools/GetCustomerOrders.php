<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiCustomerQuery;
use App\Services\ExternalApi\ApiOrderInput;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_customer_orders')]
#[Description('Últimos pedidos deste telefone feitos pela API (itens, total, status), para repetir um pedido ou responder sobre um pedido em andamento.')]
#[IsReadOnly]
#[IsIdempotent]
class GetCustomerOrders extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'phone' => $schema->string()->description('Telefone do WhatsApp do cliente.')->required(),
            'limit' => $schema->integer()->min(1)->max(20)->default(5),
        ];
    }

    protected function run(Request $request): mixed
    {
        $request->validate(['phone' => ['required', 'string', 'max:20'], 'limit' => ['nullable', 'integer', 'min:1', 'max:20']]);

        return app(ApiCustomerQuery::class)->orders(ApiOrderInput::phone((string) $request->get('phone')), (int) ($request->get('limit') ?? 5));
    }
}

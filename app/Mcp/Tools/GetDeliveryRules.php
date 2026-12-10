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

#[Name('get_delivery_rules')]
#[Description('Regras de entrega da filial: tipo de taxa, bairros atendidos com taxa, faixas de distância, raio, pedido mínimo e frete grátis.')]
#[IsReadOnly]
#[IsIdempotent]
class GetDeliveryRules extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['branch_id' => $schema->integer()->description('ID da filial.')->required()];
    }

    protected function run(Request $request): mixed
    {
        return app(ApiStore::class)->delivery(app(ApiContext::class)->branch($request->get('branch_id')));
    }
}

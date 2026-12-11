<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiOrderPresenter;
use App\Services\ExternalApi\ApiOrderQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_order')]
#[Description('Pedido completo: status, se a loja aceitou, itens, totais, pagamento e Pix pendente (copia e cola).')]
#[IsReadOnly]
#[IsIdempotent]
class GetOrder extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['order_id' => $schema->integer()->required()];
    }

    protected function run(Request $request): mixed
    {
        $request->validate(['order_id' => ['required', 'integer']]);

        return app(ApiOrderPresenter::class)->present(app(ApiOrderQuery::class)->find((int) $request->get('order_id')));
    }
}

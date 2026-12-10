<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiCatalog;
use App\Services\ExternalApi\ApiContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_product')]
#[Description('Detalhe de um produto: descrição, preço, promoção, disponibilidade na filial e grupos de opção (min, max, fixed, preço de cada opção).')]
#[IsReadOnly]
#[IsIdempotent]
class GetProduct extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->required(),
            'branch_id' => $schema->integer()->description('ID da filial, para a disponibilidade.')->required(),
        ];
    }

    protected function run(Request $request): mixed
    {
        $request->validate(['product_id' => ['required', 'integer']]);

        return app(ApiCatalog::class)->product((int) $request->get('product_id'), app(ApiContext::class)->branch($request->get('branch_id')));
    }
}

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

#[Name('search_products')]
#[Description('Busca produtos vendáveis agora na filial pelo nome (e opcionalmente pela categoria), com preço efetivo e grupos de opção.')]
#[IsReadOnly]
#[IsIdempotent]
class SearchProducts extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->description('ID da filial.')->required(),
            'query' => $schema->string()->description('Parte do nome do produto, como o cliente falou.')->required(),
            'category_id' => $schema->integer()->description('Restringe a uma categoria.'),
        ];
    }

    protected function run(Request $request): mixed
    {
        $request->validate(['query' => ['required', 'string', 'min:2', 'max:100'], 'category_id' => ['nullable', 'integer']]);

        return app(ApiCatalog::class)->search(
            app(ApiContext::class)->branch($request->get('branch_id')),
            (string) $request->get('query'),
            $request->get('category_id') ? (int) $request->get('category_id') : null,
            20,
        );
    }
}

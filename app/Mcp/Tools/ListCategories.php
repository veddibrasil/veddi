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

#[Name('list_categories')]
#[Description('Categorias do cardápio da filial, em ordem, com quantos produtos vendáveis cada uma tem agora.')]
#[IsReadOnly]
#[IsIdempotent]
class ListCategories extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['branch_id' => $schema->integer()->description('ID da filial.')->required()];
    }

    protected function run(Request $request): mixed
    {
        return app(ApiCatalog::class)->categories(app(ApiContext::class)->branch($request->get('branch_id')));
    }
}

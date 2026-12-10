<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiOrderQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_orders')]
#[Description('Lista pedidos da API com filtros (status, filial, external_id, telefone, atualizados desde), para conciliação.')]
#[IsReadOnly]
#[IsIdempotent]
class ListOrders extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('Um ou mais status separados por vírgula.'),
            'branch_id' => $schema->integer(),
            'external_id' => $schema->string(),
            'phone' => $schema->string(),
            'updated_since' => $schema->string()->description('ISO 8601.'),
            'page' => $schema->integer()->min(1)->default(1),
        ];
    }

    protected function run(Request $request): mixed
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:200'],
            'branch_id' => ['nullable', 'integer'],
            'external_id' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'updated_since' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = app(ApiOrderQuery::class)->list($filters, 20, (int) ($filters['page'] ?? 1));

        return [
            'items' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ];
    }
}

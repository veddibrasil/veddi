<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_store_info')]
#[Description('Empresa e filiais aptas a receber pedido: endereço, aberta agora, modalidades, formas de pagamento, pedido mínimo e agendamento. Comece por aqui para descobrir o branch_id.')]
#[IsReadOnly]
#[IsIdempotent]
class GetStoreInfo extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request): mixed
    {
        $store = app(ApiStore::class);

        return ['company' => $store->company(), 'branches' => $store->branches()];
    }
}

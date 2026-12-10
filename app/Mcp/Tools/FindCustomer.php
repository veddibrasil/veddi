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

#[Name('find_customer')]
#[Description('Dados do cliente pelo telefone para confirmar (nome e último endereço). O CPF nunca é devolvido, só has_tax_id.')]
#[IsReadOnly]
#[IsIdempotent]
class FindCustomer extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['phone' => $schema->string()->description('Telefone do WhatsApp do cliente.')->required()];
    }

    protected function run(Request $request): mixed
    {
        $request->validate(['phone' => ['required', 'string', 'max:20']]);

        return app(ApiCustomerQuery::class)->find(ApiOrderInput::phone((string) $request->get('phone')));
    }
}

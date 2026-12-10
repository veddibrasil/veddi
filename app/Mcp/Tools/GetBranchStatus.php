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

#[Name('get_branch_status')]
#[Description('Situação da filial agora: can_order_now, pausa ativa (motivo e fim), próxima abertura e se aceita agendamento. Consulte antes de começar a vender.')]
#[IsReadOnly]
#[IsIdempotent]
class GetBranchStatus extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['branch_id' => $schema->integer()->description('ID da filial.')->required()];
    }

    protected function run(Request $request): mixed
    {
        return app(ApiStore::class)->status(app(ApiContext::class)->branch($request->get('branch_id')));
    }
}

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

#[Name('get_branch_hours')]
#[Description('Horário de funcionamento por dia, pausas e, com date (AAAA-MM-DD), os horários agendáveis daquele dia para scheduled_at.')]
#[IsReadOnly]
#[IsIdempotent]
class GetBranchHours extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->description('ID da filial.')->required(),
            'date' => $schema->string()->description('Dia (AAAA-MM-DD) para listar horários de agendamento.'),
        ];
    }

    protected function run(Request $request): mixed
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $store = app(ApiStore::class);
        $branch = app(ApiContext::class)->branch($request->get('branch_id'));

        return [
            'hours' => $store->hours($branch),
            'pauses' => $store->pauses($branch),
            'schedule_slots' => filled($request->get('date')) ? $store->scheduleSlots($branch, (string) $request->get('date')) : null,
        ];
    }
}

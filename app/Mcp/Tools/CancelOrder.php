<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiCheckoutService;
use App\Services\ExternalApi\ApiOrderPresenter;
use App\Services\ExternalApi\ApiOrderQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('cancel_order')]
#[Description('Cancela o pedido a pedido do cliente. Só funciona antes de a loja aceitar; depois disso, oriente o cliente a falar com a loja. Pix já pago é estornado.')]
#[IsDestructive]
class CancelOrder extends ApiTool
{
    protected bool $countsAsOrderWrite = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->required(),
            'reason' => $schema->string()->description('Motivo informado pelo cliente.'),
        ];
    }

    protected function run(Request $request): mixed
    {
        $input = $request->validate(['order_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:255']]);
        $order = app(ApiOrderQuery::class)->find((int) $input['order_id']);

        return app(ApiOrderPresenter::class)->present(app(ApiCheckoutService::class)->cancel($order, $input['reason'] ?? null));
    }
}

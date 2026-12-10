<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiCheckoutService;
use App\Services\ExternalApi\ApiOrderPresenter;
use App\Services\ExternalApi\ApiOrderQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('regenerate_pix')]
#[Description('Gera um Pix novo para pedido pix_online cujo Pix venceu (evento order.payment_expired). Devolve o copia e cola novo.')]
class RegeneratePix extends ApiTool
{
    protected bool $countsAsOrderWrite = true;

    public function schema(JsonSchema $schema): array
    {
        return ['order_id' => $schema->integer()->required()];
    }

    protected function run(Request $request): mixed
    {
        $request->validate(['order_id' => ['required', 'integer']]);
        $order = app(ApiOrderQuery::class)->find((int) $request->get('order_id'));

        return app(ApiOrderPresenter::class)->present(app(ApiCheckoutService::class)->regeneratePix($order));
    }
}

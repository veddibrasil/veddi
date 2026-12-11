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

#[Name('get_payment_methods')]
#[Description('Formas de pagamento aceitas pela filial por modalidade: na entrega (dinheiro com troco, maquininha, Pix) ou pix_online (exige CPF).')]
#[IsReadOnly]
#[IsIdempotent]
class GetPaymentMethods extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->description('ID da filial.')->required(),
            'order_type' => $schema->string()->enum(ApiStore::ORDER_TYPES),
        ];
    }

    protected function run(Request $request): mixed
    {
        $request->validate(['order_type' => ['nullable', 'in:delivery,pickup']]);

        return app(ApiStore::class)->paymentMethods(app(ApiContext::class)->branch($request->get('branch_id')), $request->get('order_type'));
    }
}

<?php

namespace App\Mcp\Tools;

use App\Services\ExternalApi\ApiCouponQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_coupons')]
#[Description('Cupons vigentes da loja (tipo, valor, mínimo, forma de pagamento exigida). Inclui cupons restritos: não ofereça cupom que o cliente não citou.')]
#[IsReadOnly]
#[IsIdempotent]
class ListCoupons extends ApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request): mixed
    {
        return app(ApiCouponQuery::class)->list();
    }
}

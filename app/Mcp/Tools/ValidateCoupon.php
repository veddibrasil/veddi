<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\DescribesCart;
use App\Services\ExternalApi\ApiCheckoutService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('validate_coupon')]
#[Description('Confere se o cupom vale para este carrinho e calcula o desconto, com o motivo quando não vale (mínimo, forma de pagamento, limite por cliente, escopo).')]
#[IsReadOnly]
#[IsIdempotent]
class ValidateCoupon extends ApiTool
{
    use DescribesCart;

    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('Código do cupom.')->required(),
            ...$this->cartSchema($schema, forOrder: false),
        ];
    }

    protected function run(Request $request): mixed
    {
        return app(ApiCheckoutService::class)->couponCheck([...$this->cartInput($request->all()), 'code' => $request->get('code')]);
    }
}

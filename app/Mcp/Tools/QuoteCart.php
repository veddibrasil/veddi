<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\DescribesCart;
use App\Services\ExternalApi\ApiCheckoutService;
use App\Services\ExternalApi\ApiContext;
use App\Services\ExternalApi\ApiOrderInput;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('quote_cart')]
#[Description('Cotação do carrinho com preço do servidor: itens, subtotal, entrega, desconto e total. Se valid=false, explique errors[].message ao cliente. Mostre o total antes de criar o pedido.')]
#[IsReadOnly]
#[IsIdempotent]
class QuoteCart extends ApiTool
{
    use DescribesCart;

    public function schema(JsonSchema $schema): array
    {
        return $this->cartSchema($schema, forOrder: false);
    }

    protected function run(Request $request): mixed
    {
        $input = ApiOrderInput::validate($this->cartInput($request->all()), forOrder: false);

        return app(ApiCheckoutService::class)->quote(app(ApiContext::class)->branch($request->get('branch_id')), $input);
    }
}

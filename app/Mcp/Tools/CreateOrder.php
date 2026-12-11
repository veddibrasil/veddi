<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\DescribesCart;
use App\Services\ExternalApi\ApiCheckoutService;
use App\Services\ExternalApi\ApiContext;
use App\Services\ExternalApi\ApiOrderInput;
use App\Services\ExternalApi\ApiOrderPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create_order')]
#[Description('Cria o pedido na loja. Use só depois de mostrar a cotação ao cliente e ele confirmar. confirmed_total = total da cotação confirmada (se o preço mudou, volta price_changed com a cotação nova). idempotency_key único por pedido: repetir a mesma chave devolve o mesmo pedido, sem duplicar.')]
#[IsDestructive]
class CreateOrder extends ApiTool
{
    use DescribesCart;

    protected bool $countsAsOrderWrite = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'idempotency_key' => $schema->string()->description('Único por pedido, 8 a 100 caracteres (ex.: conversa-8812-1).')->required(),
            'confirmed_total' => $schema->number()->description('Total da cotação que o cliente confirmou.')->required(),
            'external_id' => $schema->string()->description('Seu id da conversa/ticket.'),
            ...$this->cartSchema($schema, forOrder: true),
        ];
    }

    protected function run(Request $request): mixed
    {
        $key = ApiOrderInput::idempotencyKey($request->get('idempotency_key'));
        $request->validate(['confirmed_total' => ['required', 'numeric', 'min:0']], ['confirmed_total.required' => 'Cote o carrinho (quote_cart), confirme o total com o cliente e envie confirmed_total.']);
        $input = ApiOrderInput::validate([...$this->cartInput($request->all()), 'expected_total' => $request->get('confirmed_total')], forOrder: true);
        $result = app(ApiCheckoutService::class)->place(app(ApiContext::class)->branch($input['branch_id']), $input, $key);

        return ['created' => $result['created'], 'order' => app(ApiOrderPresenter::class)->present($result['order'])];
    }
}

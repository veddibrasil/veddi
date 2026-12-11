<?php

use App\Mcp\Prompts\OrderAttendant;
use App\Mcp\Resources\ApiMetaResource;
use App\Mcp\Resources\IntegrationGuide;
use App\Mcp\Servers\VeddiOrdersServer;
use App\Mcp\Tools\CancelOrder;
use App\Mcp\Tools\CreateOrder;
use App\Mcp\Tools\GetMenu;
use App\Mcp\Tools\GetOrder;
use App\Mcp\Tools\QuoteCart;
use App\Mcp\Tools\ValidateCoupon;
use App\Models\Coupon;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

/** Tenant fixado como o middleware faz na rota /mcp/v1. */
function mcpAs(array $ctx): void
{
    app()->instance('current.company', $ctx['company']);
    app()->instance('current.api_credential', $ctx['credential']);
}

function mcpCart(array $ctx, array $overrides = []): array
{
    $body = apiOrderBody($ctx, $overrides);
    unset($body['expected_total']);

    return $body;
}

function mcpPost($test, array $headers, string $method, array $params = [])
{
    return $test->postJson('/mcp/v1', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], array_merge([
        'Accept' => 'application/json, text/event-stream',
    ], $headers));
}

test('rota /mcp/v1 exige a chave da API e lista as ferramentas com escrita marcada como destrutiva', function () {
    $ctx = apiFixture('m1');

    mcpPost($this, [], 'tools/list')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
    mcpPost($this, ['Authorization' => 'Bearer vdk_invalida'], 'tools/list')->assertStatus(401);

    $response = mcpPost($this, ['Authorization' => 'Bearer '.$ctx['token']], 'tools/list')->assertOk();
    $tools = collect($response->json('result.tools'))->keyBy('name');

    expect($tools)->toHaveCount(20)
        ->and($tools->keys()->all())->toContain('get_menu', 'quote_cart', 'create_order', 'cancel_order', 'regenerate_pix')
        ->and($tools['create_order']['annotations']['destructiveHint'] ?? null)->toBeTrue()
        ->and($tools['cancel_order']['annotations']['destructiveHint'] ?? null)->toBeTrue()
        ->and($tools['get_menu']['annotations']['readOnlyHint'] ?? null)->toBeTrue()
        ->and($tools['create_order']['inputSchema']['required'])->toContain('idempotency_key', 'confirmed_total', 'branch_id', 'items');
});

test('ferramenta pela rota HTTP usa o tenant da chave', function () {
    $ctx = apiFixture('m2');
    $other = apiFixture('m3');

    $own = mcpPost($this, ['Authorization' => 'Bearer '.$ctx['token']], 'tools/call', [
        'name' => 'get_menu', 'arguments' => ['branch_id' => $ctx['branch']->id],
    ])->assertOk();
    expect($own->json('result.isError'))->toBeFalse()
        ->and($own->json('result.structuredContent.data.categories.0.products.0.name'))->toBe('Burger m2');

    $foreign = mcpPost($this, ['Authorization' => 'Bearer '.$ctx['token']], 'tools/call', [
        'name' => 'get_menu', 'arguments' => ['branch_id' => $other['branch']->id],
    ])->assertOk();
    expect($foreign->json('result.isError'))->toBeTrue()
        ->and(json_decode($foreign->json('result.content.0.text'), true)['error']['code'])->toBe('branch_not_found');
});

test('quote_cart devolve a mesma cotação da API REST', function () {
    $ctx = apiFixture('m4');
    $cart = mcpCart($ctx, ['order_type' => 'delivery', 'address' => [
        'cep' => '87000-000', 'street' => 'Rua das Flores', 'number' => '10', 'neighborhood' => 'Centro', 'city' => 'Maringá', 'state' => 'PR',
    ]]);

    $rest = $this->postJson("/api/v1/branches/{$ctx['branch']->id}/quote", $cart, apiHeaders($ctx))->assertOk()->json('data');

    mcpAs($ctx);
    VeddiOrdersServer::tool(QuoteCart::class, $cart)
        ->assertHasNoErrors()
        ->assertStructuredContent(['data' => $rest]);

    expect($rest['total'])->toEqual(64.0);
});

test('create_order exige idempotency_key e confirmed_total, recusa total divergente e não duplica', function () {
    $ctx = apiFixture('m5');
    mcpAs($ctx);
    $cart = mcpCart($ctx);

    VeddiOrdersServer::tool(CreateOrder::class, [...$cart, 'confirmed_total' => 59])
        ->assertHasErrors(['idempotency_key_required']);

    VeddiOrdersServer::tool(CreateOrder::class, [...$cart, 'idempotency_key' => 'conversa-mcp-1'])
        ->assertHasErrors(['confirmed_total']);

    VeddiOrdersServer::tool(CreateOrder::class, [...$cart, 'idempotency_key' => 'conversa-mcp-1', 'confirmed_total' => 40])
        ->assertHasErrors(['price_changed']);
    expect(Order::withoutGlobalScopes()->count())->toBe(0);

    $first = VeddiOrdersServer::tool(CreateOrder::class, [...$cart, 'idempotency_key' => 'conversa-mcp-1', 'confirmed_total' => 59])
        ->assertHasNoErrors()
        ->assertStructuredContent(fn ($json) => $json->where('data.created', true)
            ->where('data.order.totals.total', 59)
            ->where('data.order.awaiting_acceptance', true)
            ->etc());

    VeddiOrdersServer::tool(CreateOrder::class, [...$cart, 'idempotency_key' => 'conversa-mcp-1', 'confirmed_total' => 59])
        ->assertHasNoErrors()
        ->assertStructuredContent(fn ($json) => $json->where('data.created', false)->etc());

    expect(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and(Order::withoutGlobalScopes()->first()->channel)->toBe('whatsapp');
});

test('get_order e cancel_order só alcançam pedidos da própria empresa', function () {
    $ctx = apiFixture('m6');
    $other = apiFixture('m7');
    $foreign = $this->postJson('/api/v1/orders', apiOrderBody($other), apiHeaders($other, ['Idempotency-Key' => 'pedido-outra-1']))
        ->assertCreated()->json('data');

    mcpAs($ctx);
    VeddiOrdersServer::tool(GetOrder::class, ['order_id' => $foreign['id']])->assertHasErrors(['order_not_found']);
    VeddiOrdersServer::tool(CancelOrder::class, ['order_id' => $foreign['id']])->assertHasErrors(['order_not_found']);

    expect(Order::withoutGlobalScopes()->find($foreign['id'])->status)->not->toBe('cancelled');
});

test('validate_coupon calcula o desconto do carrinho', function () {
    $ctx = apiFixture('m8');
    Coupon::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'code' => 'DEZ', 'name' => 'Dez por cento',
        'type' => 'percentage', 'discount_value' => 10, 'active' => true,
    ]);
    mcpAs($ctx);

    VeddiOrdersServer::tool(ValidateCoupon::class, [...mcpCart($ctx), 'code' => 'dez'])
        ->assertHasNoErrors()
        ->assertStructuredContent(fn ($json) => $json->where('data.valid', true)->where('data.discount', 5.9)->etc());
});

test('erro de validação volta no formato da API', function () {
    $ctx = apiFixture('m9');
    mcpAs($ctx);

    VeddiOrdersServer::tool(GetMenu::class, [])->assertHasErrors(['branch_not_found']);
    VeddiOrdersServer::tool(QuoteCart::class, ['branch_id' => $ctx['branch']->id, 'order_type' => 'pickup'])
        ->assertHasErrors(['validation_failed']);
});

test('recursos e prompt de atendimento', function () {
    $ctx = apiFixture('m10');
    mcpAs($ctx);

    VeddiOrdersServer::resource(IntegrationGuide::class)->assertSee(['Fluxo do atendimento', 'confirmed_total']);
    VeddiOrdersServer::resource(ApiMetaResource::class)->assertSee(['price_changed', 'order.accepted']);
    VeddiOrdersServer::prompt(OrderAttendant::class, ['branch_id' => $ctx['branch']->id])
        ->assertSee(["filial {$ctx['branch']->id}", 'create_order', 'Nunca invente preço']);
});

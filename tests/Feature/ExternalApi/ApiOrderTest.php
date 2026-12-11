<?php

use App\Events\NewOrderPlaced;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Order\ChatOrderAcceptance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

function apiPlace($test, array $ctx, array $body, string $key = 'pedido-0001')
{
    return $test->postJson('/api/v1/orders', $body, apiHeaders($ctx, ['Idempotency-Key' => $key]));
}

// ─── Cotação ──────────────────────────────────────────────────────────────────

test('cotação calcula no servidor e é igual ao pedido criado', function () {
    $ctx = apiFixture();
    $body = apiOrderBody($ctx, [
        'order_type' => 'delivery',
        'address' => ['cep' => '87000000', 'street' => 'Rua B', 'number' => '2', 'neighborhood' => 'Centro', 'city' => 'Maringá', 'state' => 'PR'],
    ]);

    $quote = $this->postJson('/api/v1/branches/'.$ctx['branch']->id.'/quote', $body, apiHeaders($ctx))->assertOk()->json('data');

    expect($quote['valid'])->toBeTrue()
        ->and($quote['subtotal'])->toEqual(59)
        ->and($quote['delivery_fee'])->toEqual(5)
        ->and($quote['total'])->toEqual(64);

    $order = apiPlace($this, $ctx, $body + ['expected_total' => $quote['total']])->assertStatus(201)->json('data');

    expect($order['totals']['total'])->toEqual($quote['total'])
        ->and($order['channel'])->toBe('whatsapp')
        ->and($order['address']['neighborhood'])->toBe('Centro')
        ->and(collect($order['items'])->firstWhere('product_id', $ctx['combo']->id)['options'][0]['name'])->toBe('Coca');
});

test('preço vindo do cliente é ignorado; total esperado diferente responde 409 com a cotação nova', function () {
    $ctx = apiFixture();
    $body = apiOrderBody($ctx, ['items' => [0 => ['price' => 0.01, 'unit_price' => 0.01]], 'total' => 1]);

    $this->postJson('/api/v1/branches/'.$ctx['branch']->id.'/quote', $body, apiHeaders($ctx))->assertJsonPath('data.total', 59);

    apiPlace($this, $ctx, $body + ['expected_total' => 50])
        ->assertStatus(409)->assertJsonPath('error.code', 'price_changed')->assertJsonPath('error.details.quote.total', 59);
    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

test('opção obrigatória faltando, opção de outro grupo e produto indisponível aparecem na cotação', function () {
    $ctx = apiFixture();
    $url = '/api/v1/branches/'.$ctx['branch']->id.'/quote';

    $this->postJson($url, apiOrderBody($ctx, ['items' => [1 => ['options' => [0 => ['option_id' => 999999]]]]]), apiHeaders($ctx))
        ->assertJsonPath('data.valid', false)->assertJsonPath('data.errors.0.code', 'invalid_options');

    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['available' => 0]);
    $this->postJson($url, apiOrderBody($ctx), apiHeaders($ctx))
        ->assertJsonPath('data.valid', false)->assertJsonPath('data.errors.0.code', 'product_unavailable');

    apiPlace($this, $ctx, apiOrderBody($ctx))->assertStatus(422)->assertJsonPath('error.code', 'product_unavailable');
});

test('estoque insuficiente soma as linhas do mesmo produto', function () {
    $ctx = apiFixture();
    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['track_stock' => 1, 'quantity' => 2]);

    $body = apiOrderBody($ctx);
    $body['items'] = [
        ['product_id' => $ctx['product']->id, 'quantity' => 2],
        ['product_id' => $ctx['product']->id, 'quantity' => 1],
    ];

    $this->postJson('/api/v1/branches/'.$ctx['branch']->id.'/quote', $body, apiHeaders($ctx))
        ->assertJsonPath('data.valid', false)->assertJsonPath('data.errors.0.code', 'insufficient_stock');

    apiPlace($this, $ctx, $body)->assertStatus(422)->assertJsonPath('error.code', 'insufficient_stock');
});

test('forma de pagamento desligada na filial e Pix online sem CPF são recusados', function () {
    $ctx = apiFixture();
    $ctx['branch']->update(['payment_methods' => ['chat' => ['pickup' => ['cash'], 'delivery' => ['cash']]]]);

    apiPlace($this, $ctx, apiOrderBody($ctx, ['payment' => ['method' => 'card_on_receipt']]))
        ->assertStatus(422)->assertJsonPath('error.code', 'payment_method_unavailable');

    $ctx['branch']->update(['payment_methods' => ['chat' => ['pickup' => ['pix_online'], 'delivery' => ['pix_online']]]]);
    apiPlace($this, $ctx, apiOrderBody($ctx, ['payment' => ['method' => 'pix_online']]), 'pedido-0002')
        ->assertStatus(422)->assertJsonPath('error.code', 'tax_id_required');
});

test('troco menor que o total é recusado; troco válido fica no pedido', function () {
    $ctx = apiFixture();

    apiPlace($this, $ctx, apiOrderBody($ctx, ['payment' => ['change_for' => 50]]))
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_change');

    $order = apiPlace($this, $ctx, apiOrderBody($ctx, ['payment' => ['change_for' => 100]]), 'pedido-0002')->assertStatus(201)->json('data');

    expect($order['payment']['method'])->toBe('cash')
        ->and($order['payment']['on_delivery'])->toBeTrue()
        ->and($order['payment']['change_for'])->toEqual(100)
        ->and($order['notes'])->toContain('Troco para R$ 100,00');
});

test('loja fechada recusa o pedido', function () {
    $ctx = apiFixture();
    $ctx['branch']->update(['opens_at' => now()->addHours(2)->format('H:i:s'), 'closes_at' => now()->addHours(3)->format('H:i:s')]);

    apiPlace($this, $ctx, apiOrderBody($ctx))->assertStatus(422)->assertJsonPath('error.code', 'branch_closed');
})->skip(fn () => now()->hour >= 20, 'janela de 2-3 h à frente cruza a meia-noite');

// ─── Idempotência ─────────────────────────────────────────────────────────────

test('mesma Idempotency-Key devolve o mesmo pedido; sem chave responde 400', function () {
    Event::fake([NewOrderPlaced::class]);
    $ctx = apiFixture();

    $first = apiPlace($this, $ctx, apiOrderBody($ctx))->assertStatus(201);
    $again = apiPlace($this, $ctx, apiOrderBody($ctx))->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and(Order::withoutGlobalScopes()->count())->toBe(1);
    Event::assertDispatchedTimes(NewOrderPlaced::class, 1);

    $this->postJson('/api/v1/orders', apiOrderBody($ctx), apiHeaders($ctx))
        ->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
});

test('a mesma chave em outra empresa cria outro pedido', function () {
    $a = apiFixture('a');
    $b = apiFixture('b');

    apiPlace($this, $a, apiOrderBody($a), 'mesma-chave-01')->assertStatus(201);
    apiPlace($this, $b, apiOrderBody($b), 'mesma-chave-01')->assertStatus(201);

    expect(Order::withoutGlobalScopes()->count())->toBe(2);
});

// ─── Painel: aceite como no chat ──────────────────────────────────────────────

test('pedido entra aguardando aceite, dispara NewOrderPlaced e o aceite segue o do chat', function () {
    Event::fake([NewOrderPlaced::class]);
    $ctx = apiFixture();

    $data = apiPlace($this, $ctx, apiOrderBody($ctx))->assertStatus(201)->json('data');
    $order = Order::withoutGlobalScopes()->findOrFail($data['id']);

    expect($data['awaiting_acceptance'])->toBeTrue()
        ->and($order->awaitingAcceptance())->toBeTrue()
        ->and($order->channel)->toBe('whatsapp')
        ->and($order->external_order_id)->toBe('conv-1')
        ->and(Order::withoutGlobalScopes()->whereAwaitingAcceptance()->pluck('id')->all())->toBe([$order->id]);
    Event::assertDispatched(NewOrderPlaced::class);

    app(ChatOrderAcceptance::class)->accept($order, User::factory()->create(['is_super_admin' => true]));

    $this->getJson('/api/v1/orders/'.$order->id, apiHeaders($ctx))
        ->assertJsonPath('data.accepted', true)->assertJsonPath('data.status', 'preparing')
        ->assertJsonPath('data.awaiting_acceptance', false);
});

// ─── Cancelamento ─────────────────────────────────────────────────────────────

test('cancelamento antes do aceite cancela; depois do aceite responde 409', function () {
    $ctx = apiFixture();
    $first = apiPlace($this, $ctx, apiOrderBody($ctx))->json('data');

    $this->postJson('/api/v1/orders/'.$first['id'].'/cancel', ['reason' => 'Cliente desistiu'], apiHeaders($ctx))
        ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.final', true);

    $second = apiPlace($this, $ctx, apiOrderBody($ctx), 'pedido-0002')->json('data');
    app(ChatOrderAcceptance::class)->accept(Order::withoutGlobalScopes()->findOrFail($second['id']), User::factory()->create(['is_super_admin' => true]));

    $this->postJson('/api/v1/orders/'.$second['id'].'/cancel', [], apiHeaders($ctx))
        ->assertStatus(409)->assertJsonPath('error.code', 'order_not_cancellable');
});

test('cancelamento devolve o estoque', function () {
    $ctx = apiFixture();
    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['track_stock' => 1, 'quantity' => 5]);

    $order = apiPlace($this, $ctx, apiOrderBody($ctx))->json('data');
    expect(DB::table('branch_product')->where('product_id', $ctx['product']->id)->value('quantity'))->toBe(4);

    $this->postJson('/api/v1/orders/'.$order['id'].'/cancel', [], apiHeaders($ctx))->assertOk();
    expect(DB::table('branch_product')->where('product_id', $ctx['product']->id)->value('quantity'))->toBe(5);
});

// ─── Pix online ───────────────────────────────────────────────────────────────

test('Pix online devolve QR e copia-e-cola no pedido criado', function () {
    $ctx = apiFixture();

    $order = apiPlace($this, $ctx, apiOrderBody($ctx, [
        'customer' => ['tax_id' => '529.982.247-25'],
        'payment' => ['method' => 'pix_online'],
    ]))->assertStatus(201)->json('data');

    expect($order['status'])->toBe('pending')
        ->and($order['payment']['method'])->toBe('pix_online')
        ->and($order['payment']['on_delivery'])->toBeFalse()
        ->and($order['payment']['pix']['copy_paste'])->not->toBeEmpty()
        ->and($order['payment']['pix']['expired'])->toBeFalse()
        ->and(Payment::where('order_id', $order['id'])->value('payment_gateway'))->toBe('vindi');
});

test('Pix: gerar outro só vale para Pix online aguardando pagamento', function () {
    $ctx = apiFixture();
    $cash = apiPlace($this, $ctx, apiOrderBody($ctx))->json('data');

    $this->postJson('/api/v1/orders/'.$cash['id'].'/pix', [], apiHeaders($ctx))
        ->assertStatus(409)->assertJsonPath('error.code', 'pix_not_applicable');
});

// ─── Consulta ─────────────────────────────────────────────────────────────────

test('lista filtra por status, external_id e telefone; cliente pré-preenche pelo último pedido', function () {
    $ctx = apiFixture();
    apiPlace($this, $ctx, apiOrderBody($ctx))->assertStatus(201);
    apiPlace($this, $ctx, apiOrderBody($ctx, ['external_id' => 'conv-2', 'customer' => ['phone' => '5544988887777']]), 'pedido-0002')->assertStatus(201);

    $this->getJson('/api/v1/orders?external_id=conv-2', apiHeaders($ctx))->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.customer.phone', '44988887777');
    $this->getJson('/api/v1/orders?status=cancelled', apiHeaders($ctx))->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/orders?phone=44999990000', apiHeaders($ctx))->assertJsonCount(1, 'data');

    $this->getJson('/api/v1/customers?phone=44999990000', apiHeaders($ctx))->assertOk()
        ->assertJsonPath('data.name', 'Ana Teste');
    $this->getJson('/api/v1/customers/44999990000/orders', apiHeaders($ctx))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/customers?phone=44911112222', apiHeaders($ctx))->assertStatus(404)->assertJsonPath('error.code', 'customer_not_found');
});

<?php

use App\Exceptions\CouponException;
use App\Livewire\Admin\Kiosks\Index;
use App\Livewire\Admin\Orders\Show;
use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Kiosk\KioskCoupon;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Kiosk\KioskTicketText;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(\App\Contracts\CardTerminalGatewayInterface::class, $this->gateway);
});

/** Totem com cartão, Pix e caixa, com a opção de cupom ligada. Produto de R$ 25,00. */
function couponKiosk(string $suffix = 'c', array $kiosk = []): array
{
    $ctx = kioskWithCard($suffix);
    $ctx['kiosk']->update($kiosk + ['show_coupon' => true]);
    $ctx['kiosk'] = $ctx['kiosk']->fresh();

    return $ctx;
}

function coupon(array $ctx, array $attributes = []): Coupon
{
    return Coupon::withoutGlobalScopes()->create($attributes + [
        'company_id' => $ctx['company']->id,
        'code' => 'TOTEM10',
        'name' => 'Dez por cento',
        'type' => 'percentage',
        'discount_value' => 10,
        'scope' => 'order',
        'max_uses_per_customer' => null,
        'active' => true,
    ]);
}

/** Tela já na revisão com o produto no carrinho. */
function couponScreen(array $ctx, int $qty = 1): Testable
{
    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here');

    foreach (range(1, $qty) as $i) {
        $screen->call('openProduct', $ctx['product']->id);
    }

    return $screen->call('viewOrder');
}

function couponToPayment(Testable $screen): Testable
{
    return $screen->call('toIdentify')->call('skipIdentity');
}

// ─── Quando o campo aparece ───────────────────────────────────────────────────

test('"Tem cupom?" só aparece com a opção ligada e um cupom utilizável da própria empresa', function () {
    $other = couponKiosk('o');
    coupon($other);
    $ctx = couponKiosk('a');
    $service = app(KioskCoupon::class);

    // Só o cupom de outra empresa existe.
    expect($service->offeredBy($ctx['kiosk']))->toBeFalse();
    coupon($ctx, ['code' => 'VENCIDO', 'expires_at' => now()->subDay()]);
    coupon($ctx, ['code' => 'AMANHA', 'starts_at' => now()->addDay()]);
    coupon($ctx, ['code' => 'FRETE', 'type' => 'free_delivery', 'discount_value' => null]);
    coupon($ctx, ['code' => 'OFF', 'active' => false]);
    expect($service->offeredBy($ctx['kiosk']))->toBeFalse();
    couponScreen($ctx)->assertDontSee('Tem cupom?');

    coupon($ctx);
    expect($service->offeredBy($ctx['kiosk']))->toBeTrue();
    couponScreen($ctx)->assertSee('Tem cupom?');

    $ctx['kiosk']->update(['show_coupon' => false]);
    expect($service->offeredBy($ctx['kiosk']->fresh()))->toBeFalse();
});

test('opção desligada: nem a tela nem o serviço aceitam cupom', function () {
    $ctx = couponKiosk('d', ['show_coupon' => false]);
    $coupon = coupon($ctx);

    couponScreen($ctx)->call('applyCoupon', 'TOTEM10')
        ->assertSet('coupon', null)
        ->assertSet('couponError', 'Cupom não disponível neste totem.');

    expect(fn () => app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter', couponId: $coupon->id))
        ->toThrow(CouponException::class);
    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

// ─── Aplicar e pagar ──────────────────────────────────────────────────────────

test('cupom percentual: total da tela, pedido, uso, taxa e cupom impresso batem', function () {
    $ctx = couponKiosk();
    $coupon = coupon($ctx);

    $screen = couponScreen($ctx, 2)
        ->call('applyCoupon', '  totem10 ')
        ->assertSet('couponError', null)
        ->assertDispatched('kiosk-coupon-applied')
        ->assertSee('Cupom TOTEM10')
        ->assertSee('−R$ 5,00')
        ->assertSee('R$ 45,00');

    couponToPayment($screen)
        ->assertSee('você economiza R$ 5,00')
        ->call('pay', 'counter')
        ->assertSet('step', 'counter_done');

    $order = Order::withoutGlobalScopes()->sole();

    expect((float) $order->subtotal)->toBe(50.0)
        ->and((float) $order->discount)->toBe(5.0)
        ->and((float) $order->total)->toBe(45.0)
        ->and($order->coupon_id)->toBe($coupon->id)
        ->and((float) CouponUsage::where('order_id', $order->id)->sole()->discount_applied)->toBe(5.0)
        ->and(app(KioskTicketText::class)->build($order))->toContain('CUPOM')->toContain('-R$ 5,00')->toContain('R$ 45,00');

    // Próximo cliente não herda o cupom.
    $screen->call('restart')->assertSet('coupon', null)->assertSet('phone', '');
});

test('cartão: a maquininha cobra o valor com desconto', function () {
    $ctx = couponKiosk();
    coupon($ctx, ['type' => 'fixed', 'discount_value' => 7.5]);

    couponToPayment(couponScreen($ctx)->call('applyCoupon', 'TOTEM10'))
        ->call('pay', 'card', 'debit')
        ->assertSet('step', 'card_wait')
        ->assertSee('R$ 17,50');

    expect($this->gateway->payments)->toHaveCount(1)
        ->and(json_encode($this->gateway->payments[0]))->toContain('1750');
});

test('Pix: cobrança com desconto; novo QR mantém cupom e senha sem gastar dois usos', function () {
    $ctx = kioskWithoutTerminal(couponKiosk());
    $coupon = coupon($ctx, ['max_uses' => 1]);

    $screen = couponScreen($ctx)->call('applyCoupon', 'TOTEM10')->call('toIdentify')
        ->set('cpf', '529.982.247-25')->call('saveIdentity')
        ->call('pay', 'pix')
        ->assertSet('step', 'pix_wait');

    $first = Order::withoutGlobalScopes()->sole();
    expect((float) $first->total)->toBe(22.5)
        ->and((float) $first->payments()->sole()->amount)->toBe(22.5);

    $screen->call('pixTimeout')->call('newQr')->assertSet('step', 'pix_wait');

    $orders = Order::withoutGlobalScopes()->orderBy('id')->get();
    expect($orders)->toHaveCount(2)
        ->and($orders[0]->status)->toBe('cancelled')
        ->and((float) $orders[1]->total)->toBe(22.5)
        ->and($orders[1]->pickup_code)->toBe($orders[0]->pickup_code)
        ->and($coupon->countedUsages()->count())->toBe(1);
});

test('cupom de produto grátis lança o brinde a R$ 0,00 sem abater o resto', function () {
    $ctx = couponKiosk();
    $gift = Product::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'product_category_id' => $ctx['product']->product_category_id,
        'name' => 'Brownie', 'price' => 12, 'active' => true,
    ]);
    DB::table('branch_product')->insert(['branch_id' => $ctx['branch']->id, 'product_id' => $gift->id, 'available' => 1]);
    coupon($ctx, ['type' => 'free_product', 'discount_value' => null, 'free_product_id' => $gift->id]);

    couponToPayment(couponScreen($ctx)->call('applyCoupon', 'TOTEM10')->assertSee('Você ganha: Brownie'))
        ->call('pay', 'counter')
        ->assertSet('step', 'counter_done');

    $order = Order::withoutGlobalScopes()->sole();
    expect((float) $order->total)->toBe(25.0)
        ->and($order->items()->where('product_id', $gift->id)->sole()->product_name)->toBe('Brownie (Brinde)')
        ->and((float) $order->items()->where('product_id', $gift->id)->value('subtotal'))->toBe(0.0);
});

// ─── Recusas ──────────────────────────────────────────────────────────────────

test('códigos que o totem recusa, cada um com o motivo', function (array $attributes, string $message) {
    $ctx = couponKiosk();
    coupon($ctx, $attributes);
    // Outro cupom válido mantém o campo na tela.
    coupon($ctx, ['code' => 'OUTRO']);

    couponScreen($ctx)->call('applyCoupon', 'TOTEM10')
        ->assertSet('coupon', null)
        ->assertSee($message);
})->with([
    'vencido' => [['expires_at' => '2020-01-01 00:00:00'], 'Cupom expirado'],
    'inativo' => [['active' => false], 'inválido ou inativo'],
    'frete grátis' => [['type' => 'free_delivery', 'discount_value' => null], 'vale só para entrega'],
    'mínimo' => [['minimum_order_value' => 30], 'Pedido mínimo de R$ 30,00'],
    'zera o pedido' => [['type' => 'fixed', 'discount_value' => 25], 'zera o pedido'],
    '100%' => [['discount_value' => 100], 'zera o pedido'],
    'não vale para os itens' => [['scope' => 'product', 'scope_ids' => [999999]], 'não vale para os itens'],
]);

test('código de outra empresa não vale e o id dele não entra no pedido', function () {
    $other = couponKiosk('o');
    $foreign = coupon($other, ['code' => 'DEOUTRA']);
    $ctx = couponKiosk('a');
    coupon($ctx);

    couponScreen($ctx)->call('applyCoupon', 'DEOUTRA')->assertSet('coupon', null)->assertSee('inválido ou inativo');

    expect(fn () => app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter', couponId: $foreign->id))
        ->toThrow(CouponException::class);
    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

test('o cupom e o desconto não podem ser forjados pelo aparelho', function () {
    $ctx = couponKiosk();
    $coupon = coupon($ctx);

    couponScreen($ctx)->set('coupon', ['id' => $coupon->id, 'discount' => 24]);
})->throws(\Exception::class, 'Cannot update locked property');

test('dez códigos errados bloqueiam novas tentativas no totem por alguns minutos', function () {
    $ctx = couponKiosk();
    coupon($ctx);
    $screen = couponScreen($ctx);

    foreach (range(1, 10) as $i) {
        $screen->call('applyCoupon', "CHUTE{$i}");
    }

    $screen->call('applyCoupon', 'TOTEM10')->assertSet('coupon', null)->assertSee('Muitas tentativas');
    $this->travel(11)->minutes();
    $screen->call('applyCoupon', 'TOTEM10')->assertSet('couponError', null);
});

// ─── O que muda depois de aplicado ────────────────────────────────────────────

test('mexer no carrinho recalcula o desconto; abaixo do mínimo o cupom sai com aviso', function () {
    $ctx = couponKiosk();
    coupon($ctx, ['minimum_order_value' => 40]);

    $screen = couponScreen($ctx, 2)->call('applyCoupon', 'TOTEM10')->assertSet('coupon.discount', 5.0);
    $key = array_key_first($screen->get('cart'));

    $screen->call('changeQty', $key, 1)->assertSet('coupon.discount', 7.5);

    $screen->call('changeQty', $key, -2)
        ->assertSet('coupon', null)
        ->assertSee('Cupom TOTEM10 removido')
        ->assertSee('R$ 25,00');
});

test('cupom desativado entre aplicar e pagar: não cria pedido, tira o cupom e volta à revisão', function () {
    $ctx = couponKiosk();
    $coupon = coupon($ctx);
    $screen = couponToPayment(couponScreen($ctx)->call('applyCoupon', 'TOTEM10'));

    $coupon->update(['active' => false]);

    $screen->call('pay', 'counter')
        ->assertSet('step', 'review')
        ->assertSet('coupon', null)
        ->assertSee('Cupom TOTEM10 removido');

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

test('valor do desconto alterado entre aplicar e pagar: mostra o novo total antes de cobrar', function () {
    $ctx = couponKiosk();
    $coupon = coupon($ctx);
    $screen = couponToPayment(couponScreen($ctx)->call('applyCoupon', 'TOTEM10'));

    $coupon->update(['discount_value' => 20]);

    $screen->call('pay', 'counter')
        ->assertSet('step', 'review')
        ->assertSet('coupon.discount', 5.0)
        ->assertSee('O valor mudou')
        ->assertSee('R$ 20,00');
    expect(Order::withoutGlobalScopes()->count())->toBe(0);

    couponToPayment($screen)->call('pay', 'counter')->assertSet('step', 'counter_done');
    expect((float) Order::withoutGlobalScopes()->sole()->total)->toBe(20.0);
});

test('pedido cancelado devolve o uso do cupom', function () {
    $ctx = couponKiosk();
    $coupon = coupon($ctx, ['max_uses' => 1]);
    $order = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter', couponId: $coupon->id)['order'];

    expect($coupon->hasReachedMaxUses())->toBeTrue();
    app(OrderService::class)->cancelBySystem($order, 'teste', 'kiosk_expired');
    expect($coupon->hasReachedMaxUses())->toBeFalse();
});

// ─── Limite por cliente (telefone) ────────────────────────────────────────────

test('cupom com limite por cliente pede o telefone mesmo com nome e CPF desligados', function () {
    $ctx = couponKiosk('t', ['ask_name' => false, 'ask_cpf' => false]);
    $coupon = coupon($ctx, ['max_uses_per_customer' => 1]);

    $screen = couponScreen($ctx)->call('applyCoupon', 'TOTEM10')
        ->assertSet('coupon.needs_phone', true)
        ->assertSee('Vamos pedir seu telefone')
        ->call('toIdentify')
        ->assertSet('step', 'identify')
        ->assertSee('Telefone *')
        ->assertDontSee('Pular');

    $screen->set('phone', '(11) 9')->call('saveIdentity')
        ->assertSet('step', 'identify')
        ->assertSee('Informe seu telefone com DDD');

    $screen->set('phone', '(11) 98888-7777')->call('saveIdentity')
        ->assertSet('step', 'payment')
        ->call('pay', 'counter')
        ->assertSet('step', 'counter_done');

    $order = Order::withoutGlobalScopes()->sole();
    expect($order->buyer_data['phone'])->toBe('11988887777')->and($order->coupon_id)->toBe($coupon->id);

    // Segundo uso com o mesmo telefone é recusado na identificação.
    $again = couponScreen($ctx)->call('applyCoupon', 'TOTEM10')->call('toIdentify')
        ->set('phone', '11988887777')->call('saveIdentity')
        ->assertSet('step', 'identify')
        ->assertSee('Você já utilizou este cupom');

    // "Sem cupom": como o totem não pede mais nada, vai direto ao pagamento pelo preço cheio.
    $again->call('removeCoupon')->assertSet('step', 'payment')->assertSee('R$ 25,00');
});

test('com telefone pedido, pular a identificação é recusado', function () {
    $ctx = couponKiosk();
    coupon($ctx, ['max_uses_per_customer' => 1]);

    couponScreen($ctx)->call('applyCoupon', 'TOTEM10')->call('toIdentify')->call('skipIdentity')->assertForbidden();
});

test('sem limite por cliente, o telefone não é pedido nem gravado', function () {
    $ctx = couponKiosk();
    coupon($ctx);

    $screen = couponScreen($ctx)->call('applyCoupon', 'TOTEM10')->call('toIdentify')
        ->assertDontSee('Telefone *');
    $screen->set('phone', '11988887777')->call('saveIdentity')->call('pay', 'counter');

    expect(Order::withoutGlobalScopes()->sole()->buyer_data['phone'])->toBeNull();
});

// ─── Cupom preso a uma forma de pagamento ─────────────────────────────────────

test('cupom só Pix: o totem só oferece Pix e recusa as outras formas', function () {
    $ctx = couponKiosk();
    coupon($ctx, ['payment_method' => 'PIX']);

    $screen = couponToPayment(couponScreen($ctx)->call('applyCoupon', 'TOTEM10')->assertSee('Vale só no Pix'));

    expect($screen->instance()->payMethods())->toBe(['pix']);
    $screen->assertDontSee('Pagar no caixa')
        ->call('pay', 'counter')
        ->assertSet('step', 'payment')
        ->assertSee('não vale para esta forma de pagamento');

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

test('cupom preso a forma que o totem não tem é recusado ao aplicar', function () {
    $ctx = couponKiosk('n', ['payment_methods' => ['counter']]);
    coupon($ctx, ['payment_method' => 'PIX']);

    couponScreen($ctx)->call('applyCoupon', 'TOTEM10')
        ->assertSet('coupon', null)
        ->assertSee('não vale para as formas de pagamento deste totem');
});

test('cupom só cartão: cartão recusado não vira "pagar no caixa" nem Pix', function () {
    $ctx = couponKiosk();
    coupon($ctx, ['payment_method' => 'CARD']);
    $order = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', 'credit', couponId: Coupon::withoutGlobalScopes()->value('id'))['order'];
    $order->payments()->update(['status' => 'failed', 'terminal_status' => 'declined']);

    expect(fn () => app(KioskOrderService::class)->switchToCounter($order->fresh()))
        ->toThrow(\App\Exceptions\KioskOrderException::class, 'vale só no cartão');
    expect($order->fresh()->payment_on_delivery)->toBeFalse();
});

test('cupom só dinheiro: o caixa não recebe em outra forma (PDV e página do pedido)', function () {
    $ctx = pdvContext();
    $ctx['company']->forceFill(['kiosk_module_enabled' => true])->save();
    $ctx['product']->forceFill(['available_in_totem' => true])->save();
    $kiosk = Kiosk::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'name' => 'Totem balcão', 'show_coupon' => true,
    ])->fresh();
    $coupon = coupon($ctx, ['payment_method' => 'CASH']);
    $order = app(KioskOrderService::class)->place($kiosk, ['k' => ['product_id' => $ctx['product']->id, 'qty' => 2]], 'counter', couponId: $coupon->id)['order'];
    $this->actingAs($ctx['admin']);

    Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $order->id)
        ->assertSee('Cupom TOTEM10')
        ->assertSee('Vale só no dinheiro')
        ->set('paymentMethod', 'pix')
        ->call('confirmCloseTab')
        ->assertHasErrors('order');

    Livewire::test(Show::class, ['order' => $order])
        ->set('receivedAs', 'credit_card')
        ->call('confirmPayment')
        ->assertHasErrors('status');

    expect($order->fresh()->status)->toBe('awaiting_payment')->and($order->payments()->count())->toBe(0);

    Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $order->id)
        ->set('paymentMethod', 'cash')
        ->set('cashReceivedInput', '20.00')
        ->call('confirmCloseTab')
        ->assertHasNoErrors();

    expect($order->fresh()->status)->toBe('paid')
        ->and((float) $order->fresh()->total)->toBe(14.4)
        ->and((float) $order->payments()->sole()->amount)->toBe(14.4);
});

// ─── Identificação (regressão) ────────────────────────────────────────────────

test('totem sem campo de CPF: o Pix mostra o CPF e não prende o cliente na identificação', function () {
    $ctx = kioskWithoutTerminal(couponKiosk('p', ['ask_name' => false, 'ask_cpf' => false]));

    couponScreen($ctx)->call('toIdentify')->assertSet('step', 'payment')
        ->call('pay', 'pix')
        ->assertSet('step', 'identify')
        ->assertSeeHtml('id="k-cpf"')
        ->set('cpf', '529.982.247-25')->call('saveIdentity')
        ->assertSet('step', 'payment')
        ->call('pay', 'pix')
        ->assertSet('step', 'pix_wait');
});

test('carrinho não muda com o pagamento em andamento', function () {
    $ctx = couponKiosk();
    $screen = couponToPayment(couponScreen($ctx))->call('pay', 'card', 'debit');

    $screen->call('changeQty', array_key_first($screen->get('cart')), 1)->assertForbidden();
});

// ─── Painel ───────────────────────────────────────────────────────────────────

test('painel: o lojista liga e desliga o cupom por totem', function () {
    $ctx = couponKiosk('w', ['show_coupon' => false]);
    $user = User::factory()->create();
    DB::table('company_user')->insert(['company_id' => $ctx['company']->id, 'user_id' => $user->id, 'role' => 'company_admin', 'created_at' => now(), 'updated_at' => now()]);
    app()->instance('current.company', $ctx['company']);
    $ctx['kiosk']->update(['lock_screen' => false, 'payment_methods' => ['counter'], 'payment_terminal_id' => null]);

    Livewire::actingAs($user)->test(Index::class)
        ->call('edit', $ctx['kiosk']->id)
        ->assertSet('showCoupon', false)
        ->assertSee('Aceitar cupom de desconto')
        ->set('showCoupon', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($ctx['kiosk']->fresh()->show_coupon)->toBeTrue();
});

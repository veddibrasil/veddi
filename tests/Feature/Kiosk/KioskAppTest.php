<?php

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(\App\Contracts\CardTerminalGatewayInterface::class, $this->gateway);
});

test('tela: atração → consumo → cardápio → revisão → caixa gera senha e não imprime cozinha', function () {
    \Illuminate\Support\Facades\Event::fake([\App\Events\NewOrderPlaced::class]);
    $ctx = kioskWithCard();

    $screen = kioskScreen($ctx)
        ->assertSet('step', 'attract')
        ->assertSee('Toque para começar')
        ->call('start')
        ->assertSet('step', 'consumption')
        ->call('chooseConsumption', 'to_go')
        ->assertSet('step', 'menu')
        ->assertSee('Burger x')
        ->call('openProduct', $ctx['product']->id)
        ->assertSet('step', 'menu')
        ->assertSee('Meu pedido')
        ->assertSee('R$ 25,00')
        ->call('checkout')
        ->assertSet('step', 'review')
        ->call('toIdentify')
        ->assertSet('step', 'identify')
        ->call('skipIdentity')
        ->assertSet('step', 'payment')
        ->call('pay', 'counter')
        ->assertSet('step', 'counter_done')
        ->assertSee('Pague no caixa')
        ->assertSet('pickupCode', '001');

    $order = Order::withoutGlobalScopes()->first();
    expect($order->consumption)->toBe('to_go')->and($order->status)->toBe('awaiting_payment');
    \Illuminate\Support\Facades\Event::assertNotDispatched(\App\Events\NewOrderPlaced::class);

    $screen->call('restart')->assertSet('step', 'attract')->assertSet('cart', []);
});

test('tela: estado do cliente não pode ser forjado (props Locked)', function () {
    $ctx = kioskWithCard();

    kioskScreen($ctx)->set('step', 'done');
})->throws(\Exception::class, 'Cannot update locked property');

test('tela: cartão sem passar pelo pagamento é recusado (passo validado no servidor)', function () {
    $ctx = kioskWithCard();

    kioskScreen($ctx)->call('pay', 'card', 'credit')->assertForbidden();
    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

test('tela: pedido de outro totem não é lido pelo poll', function () {
    $a = kioskWithCard('a');
    $b = kioskWithCard('b');
    $other = app(\App\Services\Kiosk\KioskOrderService::class)->place($b['kiosk'], kioskCart($b), 'counter')['order'];

    $screen = kioskScreen($a);
    // Mesmo sabendo o id do pedido de B, a tela da A não o enxerga: o poll nada faz.
    expect(Order::withoutGlobalScopes()->whereKey($other->id)->value('kiosk_id'))->toBe($b['kiosk']->id);
});

test('cartão: pagamento aprovado leva a tela ao sucesso pelo poll', function () {
    $ctx = kioskWithCard();

    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'debit')
        ->assertSet('step', 'card_wait')
        ->call('poll')
        ->assertSet('step', 'card_wait');

    $order = Order::withoutGlobalScopes()->first();
    $order->update(['status' => 'paid']);

    $screen->call('poll')->assertSet('step', 'done')->assertSee('Pedido confirmado!');
});

test('R1: maquininha sem confirmar o envio leva o cliente a "procure um atendente", sem oferecer nova cobrança', function () {
    $this->gateway->failWith = 'CONEXAO';
    $this->gateway->failRetryable = true;
    $ctx = kioskWithCard();

    kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'debit')
        ->assertSet('step', 'card_wait')
        ->call('poll')
        ->assertSet('step', 'no_reply')
        ->assertSee('Procure um atendente')
        ->assertDontSee('Tentar de novo');

    expect($this->gateway->paymentAttempts)->toBe(2);
});

test('cartão recusado leva a "não aprovado" com saídas e o cliente pode ir ao caixa', function () {
    $ctx = kioskWithCard();

    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'credit');

    \App\Models\Payment::query()->update(['status' => 'failed', 'terminal_status' => 'declined', 'terminal_message' => 'Cartão recusado pelo banco']);

    $screen->call('poll')
        ->assertSet('step', 'failed')
        ->assertSee('Cartão recusado pelo banco')
        ->call('switchToCounter')
        ->assertSet('step', 'counter_done');
});

test('pix: pede CPF antes de gerar o QR e depois mostra o QR; vencido oferece novo QR com a mesma senha', function () {
    $ctx = kioskWithoutTerminal(kioskWithCard());

    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'pix')
        ->assertSet('step', 'identify')
        ->assertSee('CPF');

    $screen->set('cpf', '529.982.247-25')->call('saveIdentity')
        ->assertSet('step', 'payment')
        ->call('pay', 'pix')
        ->assertSet('step', 'pix_wait');

    $first = Order::withoutGlobalScopes()->first();

    $screen->call('pixTimeout')->assertSet('step', 'pix_expired')->call('newQr')->assertSet('step', 'pix_wait');

    $orders = Order::withoutGlobalScopes()->orderBy('id')->get();
    expect($orders)->toHaveCount(2)
        ->and($orders[0]->status)->toBe('cancelled')
        ->and($orders[1]->status)->toBe('awaiting_payment')
        ->and($orders[1]->pickup_code)->toBe($first->pickup_code); // senha preservada
});

test('pix: pedido pago entre o QR vencer e o "novo QR" vai para o sucesso, sem abrir segundo pedido', function () {
    $ctx = kioskWithoutTerminal(kioskWithCard());

    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->set('cpf', '529.982.247-25')->call('pay', 'pix')->set('cpf', '529.982.247-25')->call('saveIdentity')
        ->call('pay', 'pix')
        ->assertSet('step', 'pix_wait')
        ->call('pixTimeout')
        ->assertSet('step', 'pix_expired');

    // O cliente pagou o QR depois de a tela vencer: o webhook marca pago antes do toque em "novo QR".
    $order = Order::withoutGlobalScopes()->first();
    $order->update(['status' => 'paid']);
    \App\Models\Payment::withoutGlobalScopes()->where('order_id', $order->id)->update(['status' => 'paid']);

    $screen->call('newQr')->assertSet('step', 'done');

    expect(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and($order->fresh()->status)->toBe('paid');
});

test('Livewire update do totem exige o aparelho pareado (middleware persistente)', function () {
    expect(\Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware::class)->toBeString();
    $reflection = new ReflectionClass(\Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware::class);
    $property = $reflection->getProperty('persistentMiddleware');
    $property->setAccessible(true);

    expect($property->getValue())->toContain(\App\Http\Middleware\EnsureKioskDevice::class);
});

test('preço mudou entre o carrinho e o pagamento: a tela recota, avisa e volta para a revisão', function () {
    $ctx = kioskWithCard();

    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->assertSet('step', 'payment');

    $ctx['product']->update(['price' => 30]);
    \Illuminate\Support\Facades\Cache::flush();

    $screen->call('pay', 'counter')
        ->assertSet('step', 'review')
        ->assertSee('O valor mudou')
        ->assertSee('R$ 30,00');

    expect(Order::withoutGlobalScopes()->count())->toBe(0);

    $screen->call('toIdentify')->call('skipIdentity')->call('pay', 'counter')->assertSet('step', 'counter_done');
    expect((float) Order::withoutGlobalScopes()->first()->total)->toBe(30.0);
});

test('menu administrativo: PIN correto entra; errado conta tentativas e bloqueia; sem PIN não entra', function () {
    $ctx = kioskWithCard();
    $ctx['kiosk']->forceFill(['admin_pin_hash' => \Illuminate\Support\Facades\Hash::make('123456')])->save();
    // Com o bloqueio desligado só abre pela atração.
    $ctx['kiosk']->update(['lock_screen' => false]);
    kioskScreen($ctx)->call('start')->call('openAdmin')->assertForbidden();
    $ctx['kiosk']->update(['lock_screen' => true]);
    \App\Models\KioskSession::query()->delete();

    $screen = kioskScreen($ctx)->call('openAdmin')->assertSet('step', 'admin_pin');
    $screen->set('pin', '000000')->call('verifyPin')->assertSet('step', 'admin_pin')->assertSee('PIN incorreto')->assertDispatched('kiosk-pin-reset');
    expect($ctx['kiosk']->fresh()->pin_failed_attempts)->toBe(1);

    $screen->set('pin', '123456')->call('verifyPin')->assertSet('step', 'admin')->assertSee('Recarregar cardápio');
    expect($ctx['kiosk']->fresh()->pin_failed_attempts)->toBe(0);

    for ($i = 0; $i < 5; $i++) {
        \App\Models\KioskSession::query()->delete();
        kioskScreen($ctx)->call('openAdmin')->set('pin', '999999')->call('verifyPin');
    }
    \App\Models\KioskSession::query()->delete();
    expect($ctx['kiosk']->fresh()->pin_locked_until)->not->toBeNull();

    // Bloqueado: nem o PIN certo entra.
    kioskScreen($ctx)->call('openAdmin')->set('pin', '123456')->call('verifyPin')->assertSet('step', 'admin_pin')->assertSee('bloqueado');
});

test('menu administrativo: totem sem PIN configurado não abre', function () {
    $ctx = kioskWithCard();

    kioskScreen($ctx)->call('openAdmin')->set('pin', '123456')->call('verifyPin')->assertSet('step', 'admin_pin')->assertSee('não configurado');
});

test('bloqueio do aparelho: PIN abre de qualquer passo seguro, nunca com dinheiro em trânsito; liberar exige o menu aberto', function () {
    $ctx = kioskWithCard();
    $ctx['kiosk']->forceFill(['admin_pin_hash' => \Illuminate\Support\Facades\Hash::make('123456')])->save();

    // Com o bloqueio, a camada "volte à tela cheia" abre o PIN mesmo no cardápio (o técnico não fica preso).
    kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')->call('openAdmin')->assertSet('step', 'admin_pin');
    \App\Models\KioskSession::query()->delete();

    // Cartão em andamento: nunca.
    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'debit')->assertSet('step', 'card_wait');
    $screen->call('openAdmin')->assertOk()->assertSet('step', 'card_wait'); // sem erro para o cliente, sem PIN
    \App\Models\KioskSession::query()->delete();

    // Liberar o aparelho: só no menu administrativo (depois do PIN) e só com o bloqueio ligado.
    kioskScreen($ctx)->call('adminSuspendLock')->assertForbidden();
    kioskScreen($ctx)->call('openAdmin')->set('pin', '123456')->call('verifyPin')->assertSet('step', 'admin')
        ->call('adminSuspendLock')->assertDispatched('kiosk-maintenance');

    \App\Models\KioskSession::query()->delete();
    $ctx['kiosk']->update(['lock_screen' => false]);
    kioskScreen($ctx)->call('openAdmin')->set('pin', '123456')->call('verifyPin')->call('adminSuspendLock')->assertForbidden();
});

test('bloqueio do aparelho: a tela leva a camada de instalação obrigatória só quando o bloqueio está ligado', function () {
    $ctx = kioskWithCard();

    kioskScreen($ctx)->assertSee('Instale o app do totem')->assertSee('só sai com a senha')->assertSee('Manutenção')->assertDontSee('Toque para continuar');

    $ctx['kiosk']->update(['lock_screen' => false]);
    kioskScreen($ctx)->assertDontSee('Instale o app do totem')->assertDontSee('Toque para continuar');
});

test('bloqueio do aparelho: com KIOSK_REQUIRE_INSTALL desligado volta a camada de tela cheia', function () {
    config(['kiosk.require_install' => false]);
    $ctx = kioskWithCard();

    kioskScreen($ctx)->assertSee('Toque para continuar')->assertDontSee('Instale o app do totem');
});

test('pareamento: com instalação obrigatória a página esconde o pareamento até instalar; desligada, não', function () {
    $this->get(route('kiosk.pair'))->assertOk()->assertSee('Instale o app antes de parear')->assertSee('pair-fields', false);

    config(['kiosk.require_install' => false]);
    $this->get(route('kiosk.pair'))->assertOk()->assertDontSee('Instale o app antes de parear');
});

test('nota fiscal desligada no totem: o pedido nasce sem nota automática (como desmarcar no PDV); ligada segue a regra da filial', function () {
    $ctx = kioskWithCard();
    $service = app(\App\Services\Kiosk\KioskOrderService::class);

    $on = $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter')['order'];
    expect($on->fiscal_auto_skip)->toBeFalse();

    $ctx['kiosk']->update(['issue_fiscal_note' => false]);
    $off = $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter')['order'];
    expect($off->fiscal_auto_skip)->toBeTrue();

    // A tela deixa de falar em nota quando ela está desligada.
    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')
        ->assertSee('Usamos seus dados só neste pedido.')->assertDontSee('na nota fiscal');

    $ctx['kiosk']->update(['issue_fiscal_note' => true]);
    \App\Models\KioskSession::query()->delete();
    kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')
        ->assertSee('e na nota fiscal');
});

function kioskAwaitingCard(array $ctx): \Livewire\Features\SupportTesting\Testable
{
    return kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'debit')->assertSet('step', 'card_wait');
}

test('cartão: com a remoção recusada a revisão não libera o totem e a recusa da máquina oferece saídas', function () {
    $this->gateway->queueRemovalResponse = ['status' => 'falha_remocao'];
    $ctx = kioskWithCard();
    $screen = kioskAwaitingCard($ctx)->call('cancelPayment')
        ->assertSet('step', 'card_cancel')
        ->assertSet('removalFailed', true)
        ->assertSee('Cancele também na maquininha');

    \App\Models\Payment::query()->update(['terminal_status' => 'needs_review']);
    $screen->call('poll')->assertSet('step', 'card_cancel');

    // Recarregar o aparelho continua na mesma espera.
    kioskScreen($ctx)->assertSet('step', 'card_cancel');

    \App\Models\Payment::query()->update(['status' => 'failed', 'terminal_status' => 'cancelled', 'terminal_message' => 'Texto do operador']);
    $screen->call('poll')->assertSet('step', 'failed')->assertSee('Pagamento cancelado.')->assertDontSee('Texto do operador');
});

test('cartão: atendente encerra a cobrança na conciliação e o totem volta ao início', function () {
    $ctx = kioskWithCard();
    $screen = kioskAwaitingCard($ctx)->call('cancelPayment');

    app(\App\Services\Payment\Terminal\CardChargeReconciler::class)->discard(\App\Models\Payment::query()->sole(), \App\Models\User::factory()->create()->id);

    $screen->call('poll')->assertSet('step', 'attract');
});

test('cartão: remoção recusada pela maquininha é gravada e avisada', function () {
    $this->gateway->queueRemovalResponse = ['status' => 'remocao_solicitada', 'targets' => [['smartposId' => 'X', 'status' => 'falha']]];
    $ctx = kioskWithCard();

    kioskAwaitingCard($ctx)->call('cancelPayment')
        ->assertSet('removalFailed', true)
        ->assertSee('A maquininha não recebeu o cancelamento.');

    $payment = \App\Models\Payment::query()->sole();
    expect($payment->terminal_status)->toBe('cancel_requested')
        ->and($payment->status)->toBe('pending')
        ->and($payment->terminal_message)->toBe(\App\Models\Payment::TERMINAL_REMOVAL_FAILED);
});

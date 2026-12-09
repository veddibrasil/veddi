<?php

use App\Models\Kiosk;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Kiosk\KioskConfigPayload;
use App\Services\Payment\Terminal\CardTerminalPaymentResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(\App\Contracts\CardTerminalGatewayInterface::class, $this->gateway);
});

function pixAtPayment(array $ctx): \Livewire\Features\SupportTesting\Testable
{
    return kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity');
}

test('com maquininha o Pix vai para ela, sem pedir CPF, e a aprovação conclui o pedido', function () {
    $ctx = kioskWithCard();

    $screen = pixAtPayment($ctx)->call('pay', 'pix')
        ->assertSet('step', 'card_wait')
        ->assertSee('Pague o Pix na maquininha')
        ->assertDontSee('Aproxime, insira');

    $payment = Payment::query()->sole();
    expect($payment->payment_gateway)->toBe('connecttef')
        ->and($payment->card_type)->toBe('pix')
        ->and($this->gateway->payments)->toHaveCount(1)
        ->and($this->gateway->payments[0]['formaPagamento'])->toBe('pix')
        ->and($this->gateway->payments[0])->not->toHaveKey('parcelas')
        ->and(Order::withoutGlobalScopes()->sole()->payment_method)->toBe('pix');

    app(CardTerminalPaymentResolver::class)->approved([
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => $ctx['document'],
        'valorCentavos' => 2500,
        'formaPagamento' => 'pix',
    ]);

    $screen->call('poll')->assertSet('step', 'done');
    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid')
        ->and($payment->refresh()->terminal_status)->toBe('approved');
});

test('maquininha desligada do PDV, inativa ou sem vínculo: o Pix volta a ser o QR na tela', function (Closure $disconnect) {
    $ctx = kioskWithCard();
    $disconnect($ctx);
    $ctx['kiosk'] = $ctx['kiosk']->fresh();

    expect(app(KioskConfigPayload::class)->cardReady($ctx['kiosk']))->toBeFalse();

    pixAtPayment($ctx)->call('pay', 'pix')->assertSet('step', 'identify')->assertSet('needCpf', true);
})->with([
    'sem maquininha' => [fn (array $ctx) => $ctx['kiosk']->update(['payment_terminal_id' => null])],
    'inativa' => [fn (array $ctx) => $ctx['terminal']->update(['status' => 'inactive'])],
    'sem smartposId' => [fn (array $ctx) => $ctx['terminal']->update(['external_terminal_id' => null])],
    'sem módulo PDV' => [fn (array $ctx) => $ctx['company']->update(['pdv_module_enabled' => false])],
]);

test('com maquininha o Pix aparece mesmo sem telefone na filial', function () {
    $ctx = kioskWithCard();
    $ctx['branch']->update(['phone' => null]);

    expect(app(KioskConfigPayload::class)->availableMethods($ctx['kiosk'], $ctx['branch']->fresh()))->toContain(Kiosk::METHOD_PIX);
});

test('maquininha que recusa o envio: nunca há QR na tela, o Pix tenta de novo nela', function () {
    $this->gateway->failWith = 'SMARTPOS_INDISPONIVEL';
    $ctx = kioskWithCard();

    $screen = pixAtPayment($ctx)->call('pay', 'pix')->assertSet('step', 'card_wait')
        ->call('poll')->assertSet('step', 'failed')
        ->assertSee('Tente de novo ou pague no caixa.')
        ->call('payPixInstead')
        ->assertSet('step', 'card_wait')
        ->assertSet('needCpf', false);

    expect($this->gateway->paymentAttempts)->toBe(2)
        ->and(Payment::query()->where('payment_gateway', 'vindi')->count())->toBe(0);
});

test('maquininha com cobrança ainda aberta: o Pix é recusado com aviso, nunca vira QR na tela', function () {
    $ctx = kioskWithCard();
    pixAtPayment($ctx)->call('pay', 'card', 'debit')->assertSet('step', 'card_wait');
    // Cliente foi embora e a cobrança ficou para a conciliação.
    app(\App\Services\Kiosk\KioskSessionStore::class)->clear($ctx['kiosk']);

    pixAtPayment($ctx)->call('pay', 'pix')
        ->assertSet('step', 'payment')
        ->assertSet('error', 'Já existe uma cobrança aberta neste totem. Procure um atendente.');

    expect($this->gateway->payments)->toHaveCount(1)
        ->and(Payment::query()->where('payment_gateway', 'vindi')->count())->toBe(0)
        ->and(Order::withoutGlobalScopes()->count())->toBe(1);
});

test('Pix recusado na maquininha e troca para cartão: o pedido deixa de ser Pix', function () {
    $ctx = kioskWithCard();
    $screen = pixAtPayment($ctx)->call('pay', 'pix');

    Payment::query()->update(['status' => 'failed', 'terminal_status' => 'declined']);

    $screen->call('poll')->assertSet('step', 'failed')
        ->call('retryCard', 'credit')
        ->assertSet('step', 'card_wait')
        ->assertSet('paidVia', 'card')
        ->assertSee('Aproxime, insira');

    expect(Order::withoutGlobalScopes()->sole()->payment_method)->toBe('card')
        ->and(Payment::query()->latest('id')->first()->card_type)->toBe('credit');
});

test('desistir do Pix na maquininha pede para cancelar nela e avisa para não pagar', function () {
    $ctx = kioskWithCard();

    pixAtPayment($ctx)->call('pay', 'pix')->call('cancelPayment')
        ->assertSet('step', 'failed')
        ->assertSee('Não pague o Pix anterior.');

    expect($this->gateway->queueRemovals)->toBe(1);
});

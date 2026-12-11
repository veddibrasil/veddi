<?php

use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Pdv\Terminal;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Total do carrinho: R$ 8,00 (helpers em tests/Pest.php).

function pixSale()
{
    return Livewire::test(Terminal::class)
        ->call('addProduct', test()->ctx['product']->id)
        ->call('proceedToPayment');
}

function terminalWebhook(string $form, string $type = 'pagamento.aprovado'): Payment
{
    $payment = Payment::query()->where('payment_gateway', 'connecttef')->latest('id')->firstOrFail();

    $event = pdvWebhookEvent($type, [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => (int) round((float) $payment->amount * 100),
        'formaPagamento' => $form,
        'autorizacao' => ['codigo' => 'E2E1', 'numeroTransacao' => 'NSU-'.$payment->id, 'tipoPagamento' => $form],
        'resultadoSmartPOS' => ['mensagemOperador' => 'APROVADA'],
    ], 'evt_'.$type.'_'.$payment->id);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    return $payment->refresh();
}

beforeEach(function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $this->ctx = pdvIntegratedSetup();
    $this->actingAs($this->ctx['admin']);
});

test('um centavo de diferença não fecha a venda dividida', function () {
    pixSale()
        ->set('isSplitPayment', true)
        ->call('splitEqually', 3)
        ->set('splitPayments.0.amount', '2.66')
        ->set('splitPayments.1.amount', '2.66')
        ->set('splitPayments.2.amount', '2.67')
        ->assertSee('Falta R$ 0,01')
        ->call('processOrder')
        ->assertHasErrors('order')
        ->call('fillSplitRemaining', 1)
        ->assertSet('splitPayments.1.amount', '2.67')
        ->assertDontSee('Falta R$');

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

test('o que passou do total também é tirado de uma parte com um toque', function () {
    pixSale()
        ->set('isSplitPayment', true)
        ->call('splitEqually', 3)
        ->set('splitPayments.0.amount', '4')
        ->set('splitPayments.1.amount', '3')
        ->set('splitPayments.2.amount', '2')
        ->assertSee('Passou R$ 1,00')
        ->call('fillSplitRemaining', 0)
        ->assertSet('splitPayments.0.amount', '3.00');
});

test('desconto aplicado com a venda já dividida reajusta a parte automática e mantém a digitada', function () {
    $this->ctx['company']->update(['pdv_manual_discount_enabled' => true]);

    pixSale()
        ->set('isSplitPayment', true)
        ->set('splitPayments.0.amount', '5')
        ->assertSet('splitPayments.1.amount', '3.00')
        ->set('manualDiscountInput', '1')
        ->assertSet('splitPayments.0.amount', '5')
        ->assertSet('splitPayments.1.amount', '2.00')
        ->call('removeManualDiscount')
        ->assertSet('splitPayments.1.amount', '3.00');
});

test('Pix nasce na maquininha integrada, tanto na venda inteira quanto na parte dividida', function () {
    pixSale()
        ->set('paymentMethod', 'pix')
        ->assertSet('pixChannel', 'integrated')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    Http::assertSent(fn ($request) => $request['formaPagamento'] === 'pix');

    pixSale()->set('isSplitPayment', true)->assertSet('splitPayments.0.pix_channel', 'integrated');
});

test('"Já recebi o Pix" registra sem acionar a maquininha', function () {
    pixSale()->set('paymentMethod', 'pix')->set('pixChannel', 'manual')->call('processOrder')->assertHasNoErrors();

    Http::assertNothingSent();
    expect(Payment::query()->sole()->payment_gateway)->toBe('pix_manual');
});

test('Pix na maquininha envia formaPagamento pix, sem parcelas, e fecha na aprovação como Pix', function () {
    $component = pixSale()
        ->set('paymentMethod', 'pix')
        ->set('pixChannel', 'integrated')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'awaiting_terminal')
        ->assertSee('pagar o Pix na maquininha');

    Http::assertSent(fn ($request) => $request['formaPagamento'] === 'pix'
        && $request['valorCentavos'] === 800
        && ! isset($request['parcelas']));

    $payment = terminalWebhook('pix');

    expect($payment->status)->toBe('paid')
        ->and($payment->card_type)->toBe('pix')
        ->and($payment->terminal_status)->toBe('approved')
        ->and($payment->cardSummary())->toContain('PIX');

    $order = Order::withoutGlobalScopes()->sole();
    expect($order->status)->toBe('paid')
        ->and($order->payment_method)->toBe('pix')
        ->and((bool) $order->fiscal_auto_skip)->toBeFalse();

    $component->call('checkTerminalPayment')->assertSet('step', 'catalog');
});

test('cobrança de Pix aprovada como cartão (ou o contrário) vai para revisão e trava a nota automática', function () {
    pixSale()->set('paymentMethod', 'pix')->set('pixChannel', 'integrated')->call('processOrder');

    expect(terminalWebhook('credito')->terminal_status)->toBe('needs_review')
        ->and((bool) Order::withoutGlobalScopes()->sole()->fiscal_auto_skip)->toBeTrue();
});

test('divisão desigual com Pix e cartão na maquininha cobra um por vez e fecha sozinha', function () {
    $component = pixSale()
        ->set('isSplitPayment', true)
        ->set('confirmEachSplitCharge', false)
        ->set('splitPayments.0.method', 'pix')
        ->set('splitPayments.0.pix_channel', 'integrated')
        ->set('splitPayments.0.amount', '2.35')
        ->assertSet('splitPayments.1.amount', '5.65')
        ->assertSee('Cobrar R$ 8,00 em 2 cobranças')
        ->call('processOrder')
        ->assertHasNoErrors();

    Http::assertSent(fn ($request) => $request['formaPagamento'] === 'pix' && $request['valorCentavos'] === 235);

    terminalWebhook('pix');
    $component->call('checkTerminalPayment')->assertSet('step', 'awaiting_terminal');
    Http::assertSent(fn ($request) => $request['formaPagamento'] === 'credito' && $request['valorCentavos'] === 565);

    terminalWebhook('credito');
    $component->call('checkTerminalPayment')->assertHasNoErrors()->assertSet('step', 'catalog');

    $order = Order::withoutGlobalScopes()->sole();
    expect($order->status)->toBe('paid')
        ->and($order->payments()->orderBy('id')->pluck('card_type')->all())->toBe(['pix', 'credit']);
});

test('Pix recusado na maquininha pode ser refeito no cartão no mesmo pedido', function () {
    $component = pixSale()->set('paymentMethod', 'pix')->set('pixChannel', 'integrated')->call('processOrder');
    terminalWebhook('pix', 'pagamento.recusado');

    $component->call('checkTerminalPayment')
        ->assertSet('step', 'payment')
        ->assertSee('Pagamento recusado na maquininha')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    expect(Order::withoutGlobalScopes()->sole()->payment_method)->toBe('credit_card');
});

test('no fechamento de caixa e no Relatório PDV o Pix da maquininha entra como Pix', function () {
    pixSale()->set('paymentMethod', 'pix')->set('pixChannel', 'integrated')->call('processOrder');
    terminalWebhook('pix');

    $order = Order::withoutGlobalScopes()->sole();
    $order->forceFill(['pdv_cash_session_id' => $order->pdv_cash_session_id])->save();

    Livewire::test(\App\Livewire\Admin\Pdv\Report::class)
        ->assertViewHas('pixTotal', 8.0)
        ->assertViewHas('cardTotal', 0.0);

    $service = app(\App\Services\Pdv\CashClosingReportService::class);
    $totals = new ReflectionMethod($service, 'paymentTotals');
    $cards = new ReflectionMethod($service, 'cardTotals');

    expect($totals->invoke($service, (int) $order->pdv_cash_session_id))->toMatchArray(['pix' => 8.0, 'credit_card' => 0.0])
        ->and($cards->invoke($service, (int) $order->pdv_cash_session_id)['count'])->toBe(0);
});

test('NFC-e: Pix da maquininha sai como 17 integrado; Pix manual continua sem o grupo de cartão', function () {
    $service = new \App\Services\Fiscal\FocusNfeService('token', 'https://focus.test');
    $fields = new ReflectionMethod($service, 'nfceCardFields');
    $dto = (new ReflectionClass(\App\DTOs\FiscalNoteDTO::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(\App\DTOs\FiscalNoteDTO::class, 'model'))->setValue($dto, '65');

    expect($fields->invoke($service, $dto, '17', ['integrated' => true, 'authorization' => 'E2E1']))
        ->toBe(['tipo_integracao' => '1', 'numero_autorizacao' => 'E2E1'])
        ->and($fields->invoke($service, $dto, '17', null))->toBe([])
        ->and($fields->invoke($service, $dto, '17', ['integrated' => false]))->toBe([]);
});

test('parte já marcada como recebida não muda sozinha quando outra é digitada ou adicionada', function () {
    pixSale()
        ->set('isSplitPayment', true)
        ->set('splitPayments.0.paid', true)
        ->set('splitPayments.1.amount', '1')
        ->assertSet('splitPayments.0.amount', '4.00')
        ->assertSee('Falta R$ 3,00')
        ->call('addSplitPart')
        ->assertSet('splitPayments.0.amount', '4.00')
        ->assertSet('splitPayments.2.amount', '3.00');
});

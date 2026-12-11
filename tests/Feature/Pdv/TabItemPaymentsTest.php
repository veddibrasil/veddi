<?php

use App\Exceptions\PdvPaymentException;
use App\Jobs\ProcessCardTerminalEvent;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Order\OrderService;
use App\Services\Pdv\TabItemPaymentService;
use App\Services\Pdv\TabPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

require_once __DIR__.'/../../Fixtures/TabItemPaymentContext.php';

test('caixa escolhe produtos recebe pessoa e permanece na comanda com saldo atualizado', function () {
    $ctx = itemReceiptContext();
    $ctx['component']->call('openTabItemPayment', $ctx['order']->id)
        ->assertSee('Escolher produtos')
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->set('tabPayerName', 'Ana')
        ->set('tabPaymentMethod', 'cash')
        ->set('tabPaymentAmount', '0.01') // The server computes the selected products.
        ->call('receiveTabPayment')->assertHasNoErrors()
        ->assertSet('tabPaymentOrderId', $ctx['order']->id)
        ->assertSet('showTabPaymentModal', true)
        ->assertSee('A comanda permanece aberta.');

    $payment = Payment::where('order_id', $ctx['order']->id)->sole();
    expect((float) $payment->amount)->toBe(8.0)
        ->and($payment->tab_payer_name)->toBe('Ana')
        ->and($payment->tab_item_allocations[0]['base_cents'])->toBe(800)
        ->and($ctx['order']->fresh()->tabBalance())->toBe(8.0)
        ->and($ctx['order']->fresh()->is_open_tab)->toBeTrue();

    $ctx['component']->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->call('receiveTabPayment')->assertHasNoErrors();
    expect($ctx['order']->fresh()->tabBalance())->toBe(0.0);
    $ctx['component']->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->call('receiveTabPayment')->assertHasErrors('tab_payment');
    expect(Payment::where('order_id', $ctx['order']->id)->count())->toBe(2);
});

test('produto compartilhado entre tres pessoas conserva o ultimo centavo', function () {
    $ctx = itemReceiptContext(quantity: 1);
    $ctx['item']->update(['unit_price' => 10, 'subtotal' => 10]);
    $ctx['order']->update(['subtotal' => 10, 'total' => 10]);
    $service = app(TabPaymentService::class);
    $amounts = [];
    for ($i = 0; $i < 3; $i++) {
        $selection = itemReceiptSelection($ctx['item']->id, people: 3);
        $quote = app(TabItemPaymentService::class)->quote($ctx['order']->fresh(), $selection);
        $amount = array_sum(array_column($quote, 'amount_cents')) / 100;
        $amounts[] = $amount;
        $service->receiveManual($ctx['order'], 'cash', $amount, null, null, $ctx['session'], $ctx['admin'], $selection);
    }
    expect($amounts)->toBe([3.33, 3.33, 3.34])
        ->and($ctx['order']->fresh()->tabBalance())->toBe(0.0)
        ->and(app(TabItemPaymentService::class)->items($ctx['order'])->sum('remaining_cents'))->toBe(0);
});

test('rateia taxas descontos e credito por valor sem cobrar duas vezes', function () {
    $ctx = itemReceiptContext();
    $ctx['order']->update(['service_fee' => 1.60, 'manual_discount' => 2, 'total' => 15.60]);
    $service = app(TabPaymentService::class);
    $service->receiveManual($ctx['order'], 'cash', 3.60, null, null, $ctx['session'], $ctx['admin']);
    $selection = itemReceiptSelection($ctx['item']->id);
    $quote = app(TabItemPaymentService::class)->quote($ctx['order']->fresh(), $selection);
    expect(array_sum(array_column($quote, 'amount_cents')))->toBe(600);
    $service->receiveManual($ctx['order'], 'cash', 6, null, null, $ctx['session'], $ctx['admin'], $selection);
    expect(app(TabItemPaymentService::class)->items($ctx['order']->fresh())->sum('remaining_cents'))->toBe(600);
});

test('nao aceita produto de outra comanda nem valor divergente da selecao', function () {
    $ctx = itemReceiptContext();
    $ctx['component']->call('deselectOpenTab')->set('selectedTableId', $ctx['table']->id)
        ->set('openingNewTabForTable', true)->call('addProduct', $ctx['product']->id);
    $other = Order::withoutGlobalScopes()->whereKeyNot($ctx['order']->id)->sole();
    expect(fn () => app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 8, null, null, $ctx['session'], $ctx['admin'], itemReceiptSelection($other->items()->sole()->id),
    ))->toThrow(PdvPaymentException::class);
    expect(fn () => app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 7.99, null, null, $ctx['session'], $ctx['admin'], itemReceiptSelection($ctx['item']->id),
    ))->toThrow(PdvPaymentException::class);
    expect(Payment::count())->toBe(0);
});

test('recibo manual repetido nao recebe duas vezes e desfazer libera os produtos', function () {
    $ctx = itemReceiptContext();
    $service = app(TabPaymentService::class);
    $selection = itemReceiptSelection($ctx['item']->id);
    $first = $service->receiveManual($ctx['order'], 'cash', 8, null, null, $ctx['session'], $ctx['admin'], $selection, 'Ana', 'receipt-1');
    $second = $service->receiveManual($ctx['order'], 'cash', 8, null, null, $ctx['session'], $ctx['admin'], $selection, 'Ana', 'receipt-1');
    expect($second->id)->toBe($first->id)->and(Payment::count())->toBe(1);
    $service->voidManual($first, 'Cliente mudou a forma', $ctx['admin']);
    expect(app(TabItemPaymentService::class)->items($ctx['order']->fresh())->sum('remaining_cents'))->toBe(1600);
});

test('produto pago nao pode ser removido mas novo consumo pode ser adicionado', function () {
    $ctx = itemReceiptContext(quantity: 1);
    app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 8, null, null, $ctx['session'], $ctx['admin'], itemReceiptSelection($ctx['item']->id),
    );
    expect(fn () => app(OrderService::class)->removeItemFromOrder($ctx['order'], $ctx['item']))->toThrow(PdvPaymentException::class);
    $ctx['component']->call('addProduct', $ctx['product']->id)->assertHasNoErrors();
    expect($ctx['order']->fresh()->tabBalance())->toBe(8.0)
        ->and(app(TabItemPaymentService::class)->items($ctx['order']->fresh())->sum('remaining_cents'))->toBe(800);
    expect(fn () => app(OrderService::class)->updateOrderItemQuantity($ctx['order']->fresh(), $ctx['item']->fresh(), 0))->toThrow(PdvPaymentException::class);
});

test('quantidade nao pode apagar a parte paga mesmo quando outros produtos cobrem o saldo', function () {
    $ctx = itemReceiptContext();
    app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 16, null, null, $ctx['session'], $ctx['admin'], itemReceiptSelection($ctx['item']->id, 2),
    );
    expect(fn () => app(OrderService::class)->updateOrderItemQuantity($ctx['order'], $ctx['item'], 1))->toThrow(PdvPaymentException::class);
    expect($ctx['item']->fresh()->quantity)->toBe(2);
});

test('novo consumo nao pode reduzir a parte paga quando o preco do cadastro mudou', function () {
    $ctx = itemReceiptContext(quantity: 1);
    app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 8, null, null, $ctx['session'], $ctx['admin'], itemReceiptSelection($ctx['item']->id),
    );
    $ctx['product']->update(['price' => 1]);
    expect(fn () => app(OrderService::class)->addOrIncrementItem($ctx['order'], $ctx['product']->fresh()))
        ->toThrow(PdvPaymentException::class);
    expect($ctx['item']->fresh()->quantity)->toBe(1)
        ->and((float) $ctx['item']->fresh()->subtotal)->toBe(8.0)
        ->and($ctx['order']->fresh()->tabBalance())->toBe(0.0);
});

test('troca entre comandas da mesa limpa selecao sem mover consumo ou pagamentos', function () {
    $ctx = itemReceiptContext();
    $ctx['component']->call('deselectOpenTab')->set('selectedTableId', $ctx['table']->id)
        ->set('openingNewTabForTable', true)->call('addProduct', $ctx['product']->id);
    $other = Order::withoutGlobalScopes()->whereKeyNot($ctx['order']->id)->sole();
    $ctx['component']->call('openTabItemPayment', $ctx['order']->id)
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->call('switchTabPaymentOrder', $other->id)->assertHasNoErrors()
        ->assertSet('tabPaymentOrderId', $other->id)->assertSet('tabPaymentAmount', '0.00')
        ->assertSee('Comandas desta mesa');
    expect($ctx['order']->items()->sole()->id)->toBe($ctx['item']->id)
        ->and(Payment::count())->toBe(0);

    $table = openTable($ctx['company'], $ctx['branch'], 99);
    $other->update(['restaurant_table_id' => $table->id]);
    $ctx['component']->call('switchTabPaymentOrder', $ctx['order']->id)->assertHasErrors('tab_payment');
});

test('cobranca integrada reserva produtos persiste recibo e nao duplica envio', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = itemReceiptContext(integrated: true);
    $service = app(TabPaymentService::class);
    $selection = itemReceiptSelection($ctx['item']->id);
    $payment = $service->startTerminalCharge($ctx['order'], $ctx['terminal'], App\DTOs\CardPaymentDetails::pix(), 8,
        $ctx['session'], $ctx['admin'], $selection, 'Ana', 'terminal-receipt');
    $duplicate = $service->startTerminalCharge($ctx['order'], $ctx['terminal'], App\DTOs\CardPaymentDetails::pix(), 8,
        $ctx['session'], $ctx['admin'], $selection, 'Ana', 'terminal-receipt');
    expect($duplicate->id)->toBe($payment->id)
        ->and($payment->fresh()->tab_payer_name)->toBe('Ana')
        ->and(app(TabItemPaymentService::class)->reservedBase($ctx['order'])[$ctx['item']->id])->toBe(800);
    Http::assertSentCount(1);

    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.recusado', [
        'referencia' => $payment->terminal_charge_id, 'documentoCliente' => PDV_CT_DOC,
        'smartposId' => 'SP-1',
    ], 'item-declined')->id);
    expect($payment->fresh()->status)->toBe('failed')
        ->and(app(TabItemPaymentService::class)->reservedBase($ctx['order']))->toBe([])
        ->and($ctx['order']->fresh()->tabBalance())->toBe(16.0);
});

test('produto de outra empresa e caixa de outra filial sao recusados', function () {
    $ctx = itemReceiptContext();
    $foreign = itemReceiptContext();
    app()->instance('current.company', $ctx['company']);
    expect(fn () => app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 8, null, null, $ctx['session'], $ctx['admin'], itemReceiptSelection($foreign['item']->id),
    ))->toThrow(PdvPaymentException::class);
    expect(fn () => app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 8, null, null, $foreign['session'], $foreign['admin'], itemReceiptSelection($ctx['item']->id),
    ))->toThrow(PdvPaymentException::class);
    expect(Payment::count())->toBe(0);
});

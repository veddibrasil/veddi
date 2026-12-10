<?php

use App\DTOs\CardPaymentDetails;
use App\Exceptions\PdvPaymentException;
use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PdvCashSession;
use App\Services\Pdv\TabItemPaymentService;
use App\Services\Pdv\TableTerminalChargeService;
use App\Services\Refund\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

require_once __DIR__.'/../../Fixtures/TabItemPaymentContext.php';

function multiTabItemsContext(): array
{
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    config()->set('pdv.tab_payments.enabled', true);
    $ctx = pdvIntegratedSetup();
    $table = openTable($ctx['company'], $ctx['branch']);
    test()->actingAs($ctx['admin']);
    $component = Livewire::test(TabTerminal::class);
    for ($index = 0; $index < 3; $index++) {
        $component->set('selectedTableId', $table->id)->set('openingNewTabForTable', $index > 0)
            ->call('addProduct', $ctx['product']->id)->call('addProduct', $ctx['product']->id)
            ->call('deselectOpenTab');
    }
    $orders = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->orderBy('id')->get();
    $session = PdvCashSession::withoutGlobalScopes()->where('user_id', $ctx['admin']->id)->sole();
    $selections = $orders->take(2)->mapWithKeys(fn ($order) => [$order->id => itemReceiptSelection($order->items()->sole()->id)])->all();
    $component->call('proceedToCloseTableTabs', $table->id)->set('tablePaymentMode', 'items')->set('tableItemSelections', $selections);

    return $ctx + compact('table', 'component', 'orders', 'session', 'selections');
}

function approveMultiTabItems(Payment $charge, string $eventId = 'table_items_approved', ?int $cents = null): void
{
    $event = pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id, 'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => $cents ?? (int) round((float) $charge->amount * 100),
        'formaPagamento' => $charge->card_type === 'pix' ? 'pix' : ($charge->card_type === 'debit' ? 'debito' : 'credito'),
    ], $eventId);
    ProcessCardTerminalEvent::dispatchSync($event->id);
}

test('recebe produtos de duas comandas em dinheiro e preserva a terceira e o saldo de cada uma', function () {
    $ctx = multiTabItemsContext();
    $ctx['component']->assertSee('Todos serão recebidos em uma única cobrança')
        ->assertSet('tablePaymentAmount', '16.00')->set('tablePayerName', 'Ana')
        ->set('tablePaymentMethod', 'cash')->set('tablePaymentAmount', '0.01')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors()->assertSet('step', 'payment')
        ->assertSet('tablePaymentAmount', '0.00')->assertSet('tablePayerName', '');
    $payments = Payment::where('origin', 'pdv_tab')->orderBy('order_id')->get();
    expect($payments)->toHaveCount(2)
        ->and($payments->pluck('amount')->map(fn ($amount) => (float) $amount)->all())->toBe([8.0, 8.0])
        ->and($payments->pluck('tab_payer_name')->unique()->all())->toBe(['Ana'])
        ->and($payments->every(fn ($payment) => $payment->tab_item_allocations[0]['quantity'] === 1))->toBeTrue()
        ->and($ctx['orders']->map(fn ($order) => $order->fresh()->tabBalance())->all())->toBe([8.0, 8.0, 16.0]);
    Http::assertNothingSent();
});

test('uma transacao integrada reserva produtos de varias comandas e distribui uma vez apos aprovacao', function (string $method) {
    $ctx = multiTabItemsContext();
    $ctx['component']->set('tablePaymentMethod', $method)->set('tablePayerName', 'Bruno')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors()
        ->call('receiveCombinedTablePayment')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    expect((float) $charge->amount)->toBe(16.0)
        ->and(Payment::where('origin', 'pdv_tab')->count())->toBe(0)
        ->and(DB::table('pdv_table_charge_allocations')->where('charge_payment_id', $charge->id)->count())->toBe(2);
    foreach ($ctx['orders']->take(2) as $order) {
        expect(app(TabItemPaymentService::class)->reservedBase($order)[$order->items()->sole()->id])->toBe(800)
            ->and($order->tabPendingAmount())->toBe(8.0);
    }
    Http::assertSentCount(1);
    approveMultiTabItems($charge);
    approveMultiTabItems($charge, 'table_items_duplicate');
    $ctx['component']->call('pollCombinedTableCharge')->assertHasNoErrors()->assertSet('tablePaymentAmount', '0.00');
    expect($charge->fresh()->status)->toBe('allocated')
        ->and(Payment::where('origin', 'pdv_tab')->count())->toBe(2)
        ->and(Payment::where('origin', 'pdv_tab')->sum('amount'))->toEqual(16);
    foreach ($ctx['orders']->take(2) as $order) {
        $payment = $order->payments()->where('origin', 'pdv_tab')->sole();
        expect($payment->tab_payer_name)->toBe('Bruno')
            ->and($payment->tab_item_allocations[0]['item_id'])->toBe($order->items()->sole()->id)
            ->and(app(TabItemPaymentService::class)->reservedBase($order)[$order->items()->sole()->id])->toBe(800);
    }
})->with(['credit', 'debit', 'pix']);

test('recusa libera consumo e mantem selecao para repetir somente a cobranca atual', function () {
    $ctx = multiTabItemsContext();
    $ctx['component']->call('receiveCombinedTablePayment')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.recusado', [
        'referencia' => $charge->terminal_charge_id, 'documentoCliente' => PDV_CT_DOC,
    ], 'table_items_declined')->id);
    $ctx['component']->call('pollCombinedTableCharge')->assertHasErrors('order')->assertSet('tableItemSelections', $ctx['selections']);
    expect(app(TabItemPaymentService::class)->reservedBase($ctx['orders'][0]))->toBe([]);
    $ctx['component']->set('tablePaymentMethod', 'cash')->call('receiveCombinedTablePayment')->assertHasNoErrors();
    expect(Payment::where('origin', 'pdv_tab')->sum('amount'))->toEqual(16)
        ->and(Payment::where('origin', 'pdv_table')->count())->toBe(1);
});

test('estorno integral devolve saldo e libera produtos em todas as comandas selecionadas', function () {
    $ctx = multiTabItemsContext();
    $ctx['component']->call('receiveCombinedTablePayment')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    approveMultiTabItems($charge);
    Queue::fake();
    $refund = app(RefundService::class)->initiateRefund($ctx['orders'][0], $charge->fresh(), 16, 'admin', $ctx['admin']->id);
    app(RefundService::class)->markSucceeded($refund, ['external_status' => 'estornado']);
    app(RefundService::class)->markSucceeded($refund, ['external_status' => 'estornado']);
    foreach ($ctx['orders']->take(2) as $order) {
        expect(app(TabItemPaymentService::class)->reservedBase($order))->toBe([])
            ->and($order->fresh()->tabBalance())->toBe(16.0);
    }
});

test('quantidades compartilhadas entre comandas preservam todos os centavos e fecham somente as quitadas', function () {
    $ctx = multiTabItemsContext();
    foreach ($ctx['orders']->take(2) as $order) {
        $order->items()->sole()->update(['quantity' => 1, 'unit_price' => 10, 'subtotal' => 10]);
        $order->update(['subtotal' => 10, 'total' => 10]);
    }
    $selections = $ctx['orders']->take(2)->mapWithKeys(fn ($order) => [$order->id => itemReceiptSelection($order->items()->sole()->id, people: 3)])->all();
    $ctx['component']->call('proceedToCloseTableTabs', $ctx['table']->id)->set('tablePaymentMode', 'items')->set('tablePaymentMethod', 'cash');
    $amounts = [];
    for ($index = 0; $index < 3; $index++) {
        $ctx['component']->set('tableItemSelections', $selections);
        $amounts[] = $ctx['component']->get('tablePaymentAmount');
        $ctx['component']->call('receiveCombinedTablePayment')->assertHasNoErrors();
    }
    expect($amounts)->toBe(['6.66', '6.66', '6.68'])
        ->and($ctx['orders'][0]->fresh()->is_open_tab)->toBeFalse()
        ->and($ctx['orders'][1]->fresh()->is_open_tab)->toBeFalse()
        ->and($ctx['orders'][2]->fresh()->tabBalance())->toBe(16.0)
        ->and(Payment::where('origin', 'pdv_tab')->sum('amount'))->toEqual(20);
});

test('rejeita produto ou comanda de outro escopo e selecao vazia sem cobrar', function (string $invalid) {
    $ctx = multiTabItemsContext();
    $selections = $ctx['selections'];
    if ($invalid === 'order') {
        $foreignTable = openTable($ctx['company'], $ctx['branch'], 99);
        $foreign = $ctx['orders'][2];
        $foreign->update(['restaurant_table_id' => $foreignTable->id]);
        $selections[$foreign->id] = itemReceiptSelection($foreign->items()->sole()->id);
    } elseif ($invalid === 'item') {
        $selections[$ctx['orders'][0]->id] = itemReceiptSelection($ctx['orders'][2]->items()->sole()->id);
    } else {
        $selections = [];
    }
    $ctx['component']->set('tableItemSelections', $selections)->call('receiveCombinedTablePayment')->assertHasErrors('order');
    expect(Payment::count())->toBe(0);
    Http::assertNothingSent();
})->with(['order', 'item', 'empty']);

test('servico rejeita total forjado e desfaz as taxas sem gravar recebimentos', function () {
    $ctx = multiTabItemsContext();
    expect(fn () => app(TableTerminalChargeService::class)->receiveManual(
        $ctx['table']->id, $ctx['company']->id, $ctx['branch']->id, 0.01,
        $ctx['session'], $ctx['admin'], 2, 1, 'cash', null, $ctx['selections'],
    ))->toThrow(PdvPaymentException::class, 'O saldo mudou');
    expect(Payment::count())->toBe(0)
        ->and($ctx['orders'][0]->fresh()->service_fee)->toEqual(0);
});

test('reserva impede excluir produto de comanda diferente da dona da cobranca e sobrevive ao recarregamento', function () {
    $ctx = multiTabItemsContext();
    $ctx['component']->call('receiveCombinedTablePayment')->assertHasNoErrors();
    $second = $ctx['orders'][1];
    expect(fn () => app(TabItemPaymentService::class)->assertItemCanChange($second, $second->items()->sole(), null))
        ->toThrow(PdvPaymentException::class, 'parte paga ou em cobrança');
    Livewire::test(TabTerminal::class)->call('proceedToCloseTableTabs', $ctx['table']->id)
        ->assertSet('pendingTableChargeId', Payment::where('origin', 'pdv_table')->sole()->id);
});

test('divergencia no retorno reserva consumo para conciliacao sem criar parcelas pagas', function () {
    $ctx = multiTabItemsContext();
    $ctx['component']->call('receiveCombinedTablePayment')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    approveMultiTabItems($charge, cents: 1599);
    expect($charge->fresh()->status)->toBe('review')
        ->and(Payment::where('origin', 'pdv_tab')->count())->toBe(0)
        ->and(app(TabItemPaymentService::class)->reservedBase($ctx['orders'][1]))->not->toBe([]);
});

test('tentativa manual repetida e tentativa integrada repetida nao duplicam a mesma selecao compartilhada', function (bool $integrated) {
    $ctx = multiTabItemsContext();
    $service = app(TableTerminalChargeService::class);
    $receive = fn () => $integrated
        ? $service->start($ctx['table']->id, $ctx['company']->id, $ctx['branch']->id, $ctx['terminal'], new CardPaymentDetails('credit'),
            $ctx['session'], $ctx['admin'], 0, 0, requestedAmount: 16, itemSelections: $ctx['selections'], receiptToken: 'same-attempt')
        : $service->receiveManual($ctx['table']->id, $ctx['company']->id, $ctx['branch']->id, 16,
            $ctx['session'], $ctx['admin'], 0, 0, 'cash', itemSelections: $ctx['selections'], receiptToken: 'same-attempt');
    $receive();
    $receive();
    expect(Payment::count())->toBe($integrated ? 1 : 2);
    if ($integrated) {
        Http::assertSentCount(1);
    } else {
        expect(Payment::sum('amount'))->toEqual(16);
    }
})->with([false, true]);

test('preco da selecao inclui taxas uma vez e preserva desconto de cada comanda', function () {
    $ctx = multiTabItemsContext();
    $ctx['orders'][1]->update(['manual_discount' => 2, 'total' => 14]);
    $ctx['branch']->serviceCharge()->create(['company_id' => $ctx['company']->id, 'service_fee_enabled' => true, 'service_fee_type' => 'fixed', 'service_fee_value' => 2]);
    $ctx['component']->call('proceedToCloseTableTabs', $ctx['table']->id)->set('tablePaymentMode', 'items')
        ->set('tableItemSelections', $ctx['selections'])->assertSet('tablePaymentAmount', '16.00')
        ->set('tablePaymentMethod', 'cash')->call('receiveCombinedTablePayment')->assertHasNoErrors();
    expect($ctx['orders'][1]->fresh()->manual_discount)->toEqual(2)
        ->and($ctx['orders']->sum(fn ($order) => $order->fresh()->service_fee))->toEqual(2)
        ->and($ctx['orders'][0]->fresh()->tabBalance())->toBe(9.0)
        ->and($ctx['orders'][1]->fresh()->tabBalance())->toBe(7.0);
});

test('bloqueia saida com cobranca de produtos pendente', function () {
    $ctx = multiTabItemsContext();
    $ctx['component']->call('receiveCombinedTablePayment')->assertHasNoErrors()
        ->call('backToCatalog')->assertHasErrors('order')->assertSet('step', 'payment');
    expect(Payment::where('origin', 'pdv_table')->count())->toBe(1);
});

test('produtos de varias comandas aceitam Pix e cartao manual sem envio ao terminal', function (string $method) {
    $ctx = multiTabItemsContext();
    $ctx['component']->set('tablePaymentMethod', $method)->set('tablePaymentChannel', 'manual')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors();
    expect(Payment::where('origin', 'pdv_tab')->count())->toBe(2)
        ->and(Payment::where('origin', 'pdv_tab')->sum('amount'))->toEqual(16)
        ->and(Payment::where('origin', 'pdv_table')->exists())->toBeFalse();
    Http::assertNothingSent();
})->with(['pix', 'credit', 'debit']);

test('caixa fechado impede recebimento compartilhado mesmo com sessao antiga em memoria', function (bool $integrated) {
    $ctx = multiTabItemsContext();
    $ctx['session']->fresh()->update(['closed_at' => now()]);
    $service = app(TableTerminalChargeService::class);
    expect(fn () => $integrated
        ? $service->start($ctx['table']->id, $ctx['company']->id, $ctx['branch']->id, $ctx['terminal'], new CardPaymentDetails('credit'),
            $ctx['session'], $ctx['admin'], 0, 0, requestedAmount: 16, itemSelections: $ctx['selections'])
        : $service->receiveManual($ctx['table']->id, $ctx['company']->id, $ctx['branch']->id, 16,
            $ctx['session'], $ctx['admin'], 0, 0, 'cash', itemSelections: $ctx['selections']))
        ->toThrow(PdvPaymentException::class, 'Abra o caixa');
    expect(Payment::count())->toBe(0);
    Http::assertNothingSent();
})->with([false, true]);

test('resumo da mesa considera descontos no modo produtos antes do primeiro recebimento', function () {
    $ctx = multiTabItemsContext();
    $ctx['orders'][1]->update(['manual_discount' => 2, 'total' => 14]);
    $ctx['component']->call('proceedToCloseTableTabs', $ctx['table']->id)->set('tablePaymentMode', 'items');
    expect($ctx['component']->instance()->cartTotalAfterDiscount)->toBe(46.0);
});

test('paga somente as ultimas comandas e vincula a cobranca a uma comanda selecionada', function (bool $integrated) {
    $ctx = multiTabItemsContext();
    $selections = $ctx['orders']->skip(1)->mapWithKeys(fn ($order) => [
        $order->id => itemReceiptSelection($order->items()->sole()->id, quantity: 2),
    ])->all();
    $ctx['component']->set('tableItemSelections', $selections)->assertSet('tablePaymentAmount', '32.00')
        ->set('tablePaymentMethod', $integrated ? 'pix' : 'cash')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors();
    if ($integrated) {
        $charge = Payment::where('origin', 'pdv_table')->sole();
        expect($charge->order_id)->toBe($ctx['orders'][1]->id);
        approveMultiTabItems($charge);
        $ctx['component']->call('pollCombinedTableCharge')->assertHasNoErrors();
        Http::assertSentCount(1);
    }
    expect($ctx['orders']->map(fn ($order) => $order->fresh()->tabBalance())->all())->toBe([16.0, 0.0, 0.0])
        ->and($ctx['orders']->map(fn ($order) => $order->fresh()->is_open_tab)->all())->toBe([true, false, false])
        ->and(Payment::where('origin', 'pdv_tab')->pluck('order_id')->sort()->values()->all())
        ->toBe($ctx['orders']->skip(1)->pluck('id')->values()->all());
})->with([false, true]);

test('mesma tentativa nao pode mudar de manual para integrada ou de integrada para manual', function (bool $integratedFirst) {
    $ctx = multiTabItemsContext();
    $service = app(TableTerminalChargeService::class);
    $manual = fn () => $service->receiveManual($ctx['table']->id, $ctx['company']->id, $ctx['branch']->id, 16,
        $ctx['session'], $ctx['admin'], 0, 0, 'cash', itemSelections: $ctx['selections'], receiptToken: 'channel-attempt');
    $integrated = fn () => $service->start($ctx['table']->id, $ctx['company']->id, $ctx['branch']->id,
        $ctx['terminal'], new CardPaymentDetails('credit'), $ctx['session'], $ctx['admin'], 0, 0,
        requestedAmount: 16, itemSelections: $ctx['selections'], receiptToken: 'channel-attempt');
    ($integratedFirst ? $integrated : $manual)();
    expect($integratedFirst ? $manual : $integrated)->toThrow(PdvPaymentException::class, 'Esta tentativa');
    expect(Payment::count())->toBe($integratedFirst ? 1 : 2);
    Http::assertSentCount($integratedFirst ? 1 : 0);
})->with([false, true]);

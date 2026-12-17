<?php

use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\CompanyFiscalConfig;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

require_once __DIR__.'/../../Fixtures/TabItemPaymentContext.php';

test('fechamento oferece quitar produtos e valor em uma unica tela', function () {
    $ctx = itemReceiptContext();
    $component = $ctx['component'];
    $component->assertSee('Receber e fechar')->assertDontSee('Receber / escolher produtos')
        ->call('proceedToCloseTab', $ctx['order']->id)
        ->assertSet('step', 'payment')->assertSet('tabPaymentMode', 'all')
        ->assertSee('Quitar comanda')->assertSee('Escolher produtos')->assertSee('Informar valor')
        ->assertSee('Receber e fechar comanda');
    expect(substr_count($component->html(), 'role="dialog"'))->toBe(1);

    $component->set('tabPaymentMode', 'items')->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))->assertSee('Quantidade')
        ->assertSee('Receber e manter aberta');
    expect(substr_count($component->html(), 'role="dialog"'))->toBe(1);
});

test('recebe produtos permanece e fecha o restante sem sair do checkout nem duplicar pagamentos', function () {
    $ctx = itemReceiptContext();
    $component = $ctx['component']->call('proceedToCloseTab', $ctx['order']->id)
        ->set('tabPaymentMode', 'items')
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->call('confirmTabCheckout', true)->assertHasErrors('tab_payment');
    expect(Payment::count())->toBe(0);

    $component->call('confirmTabCheckout')->assertHasNoErrors()
        ->assertSet('step', 'payment')->assertSet('closingTabOrderId', $ctx['order']->id)
        ->assertSee('A comanda permanece aberta.')
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->call('confirmTabCheckout', true)->assertHasNoErrors()->assertSet('step', 'catalog');

    expect($ctx['order']->fresh()->is_open_tab)->toBeFalse()
        ->and($ctx['order']->fresh()->tabBalance())->toBe(0.0)
        ->and(Payment::where('order_id', $ctx['order']->id)->count())->toBe(2)
        ->and(Payment::sum('amount'))->toEqual(16)
        ->and(Payment::whereNotNull('tab_item_allocations')->count())->toBe(2);
});

test('saldo quitado conclui na mesma tela sem novo recebimento', function () {
    $ctx = itemReceiptContext(quantity: 1);
    $component = $ctx['component']->call('openTabItemPayment', $ctx['order']->id)
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->call('confirmTabCheckout')->assertHasNoErrors()
        ->assertSet('step', 'payment')->assertSee('Concluir comanda')
        ->call('reviewTabPaymentClose')->assertHasNoErrors()->assertSet('step', 'catalog');
    expect(Payment::count())->toBe(1)->and($ctx['order']->fresh()->is_open_tab)->toBeFalse();
});

test('mesa e comandas alternam no mesmo checkout com escopo correto e selecao limpa', function () {
    $ctx = itemReceiptContext();
    $component = $ctx['component']->call('deselectOpenTab')->set('selectedTableId', $ctx['table']->id)
        ->set('openingNewTabForTable', true)->call('addProduct', $ctx['product']->id);
    $other = Order::withoutGlobalScopes()->whereKeyNot($ctx['order']->id)->sole();
    $component->call('proceedToCloseTableTabs', $ctx['table']->id)
        ->assertSee('Mesa inteira')->call('switchTableCheckoutToTab', $ctx['order']->id)
        ->assertHasNoErrors()->assertSet('closingTableId', null)
        ->assertSet('closingTabOrderId', $ctx['order']->id)->assertSet('tabPaymentMode', 'items')
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->set('customerName', 'Cliente anterior')->set('fiscalDocument', '52998224725')
        ->call('switchTabPaymentOrder', $other->id)->assertHasNoErrors()
        ->assertSet('closingTabOrderId', $other->id)->assertSet('openTabOrderId', $other->id)
        ->assertSet('tabPaymentAmount', '0.00')->assertSet('customerName', '')->assertSet('fiscalDocument', '')
        ->call('switchTabCheckoutToTable')->assertHasNoErrors()
        ->assertSet('closingTableId', $ctx['table']->id)->assertSet('closingTabOrderId', null);
    expect(substr_count($component->html(), 'role="dialog"'))->toBe(1)
        ->and(Payment::count())->toBe(0);
});

test('previa por produto acompanha desconto e reabrir nao apaga desconto recebido', function () {
    $ctx = itemReceiptContext();
    $ctx['company']->update(['pdv_manual_discount_enabled' => true]);
    $component = Livewire::test(TabTerminal::class)->call('proceedToCloseTab', $ctx['order']->id)
        ->set('tabPaymentMode', 'items')->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->set('manualDiscountInput', '2')->assertSet('tabPaymentAmount', '7.00')
        ->call('confirmTabCheckout')->assertHasNoErrors()->call('backToCatalog')
        ->call('proceedToCloseTab', $ctx['order']->id)->set('tabPaymentMode', 'items')
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->assertSet('tabPaymentAmount', '7.00')->call('confirmTabCheckout', true)
        ->assertHasNoErrors()->assertSet('step', 'catalog');
    expect((float) $ctx['order']->fresh()->manual_discount)->toBe(2.0)
        ->and((float) $ctx['order']->fresh()->total)->toBe(14.0)
        ->and(Payment::sum('amount'))->toEqual(14)
        ->and($ctx['order']->fresh()->is_open_tab)->toBeFalse();
});

test('receber e fechar espera aprovacao integrada e impede sair durante a cobranca', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = itemReceiptContext(integrated: true, quantity: 1);
    $component = $ctx['component']->call('openTabItemPayment', $ctx['order']->id)
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->set('tabPaymentMethod', 'pix')->set('pixChannel', 'integrated')
        ->call('confirmTabCheckout', true)->assertHasNoErrors()
        ->assertSet('step', 'payment')->assertSet('tabCloseAfterTerminal', true)
        ->assertSee('Aguardando maquininha')->call('backToCatalog')->assertHasErrors('order')
        ->assertSet('step', 'payment');
    $payment = Payment::where('origin', 'pdv_tab')->sole();
    expect($ctx['order']->fresh()->is_open_tab)->toBeTrue();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $payment->terminal_charge_id, 'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800, 'formaPagamento' => 'pix',
    ], 'unified-approved')->id);
    $component->call('pollTabPayment')->assertSet('step', 'catalog');
    expect($ctx['order']->fresh()->is_open_tab)->toBeFalse()->and(Payment::count())->toBe(1);
    Http::assertSentCount(1);
});

test('recusa integrada preserva a tela e nao conclui a comanda', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = itemReceiptContext(integrated: true, quantity: 1);
    $component = $ctx['component']->call('openTabItemPayment', $ctx['order']->id)
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->set('tabPaymentMethod', 'pix')->set('pixChannel', 'integrated')
        ->call('confirmTabCheckout', true)->assertHasNoErrors();
    $payment = Payment::where('origin', 'pdv_tab')->sole();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.recusado', [
        'referencia' => $payment->terminal_charge_id, 'documentoCliente' => PDV_CT_DOC,
    ], 'unified-declined')->id);
    $component->call('pollTabPayment')->assertHasErrors('tab_payment')->assertSet('step', 'payment')
        ->assertSet('tabCloseAfterTerminal', false)->assertSet('tabPaymentMode', 'items');
    expect($ctx['order']->fresh()->is_open_tab)->toBeTrue()
        ->and($ctx['order']->fresh()->tabBalance())->toBe(8.0);
});

test('dados fiscais invalidos impedem receber e fechar antes de cobrar', function () {
    $ctx = itemReceiptContext(quantity: 1);
    $ctx['company']->update(['fiscal_notes_enabled' => true]);
    CompanyFiscalConfig::create(['company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'is_default' => true, 'enabled' => true, 'auto_issue_enabled' => false]);
    $component = Livewire::test(TabTerminal::class)->call('proceedToCloseTab', $ctx['order']->id)
        ->set('tabPaymentMode', 'items')->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->set('issueFiscalNote', true)->set('fiscalDocument', '123')
        ->call('confirmTabCheckout', true)->assertHasErrors('fiscalDocument')->assertSet('step', 'payment');
    expect(Payment::count())->toBe(0)->and($ctx['order']->fresh()->is_open_tab)->toBeTrue();
});

test('produto pago parcialmente na maquininha sobrevive a reabertura e saldo fecha em outra cobranca', function (string $method, string $type, string $providerMethod) {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = itemReceiptContext(integrated: true);
    $component = $ctx['component']->call('proceedToCloseTab', $ctx['order']->id)
        ->set('tabPaymentMode', 'items')->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->set('tabPaymentMethod', $method)->set('cardDetails.type', $type)
        ->set('cardChannel', 'integrated')->set('pixChannel', 'integrated')
        ->call('confirmTabCheckout')->assertHasNoErrors();
    $first = Payment::where('origin', 'pdv_tab')->sole();
    expect($first->amount)->toEqual(8)->and($first->status)->toBe('pending');
    $component->call('confirmTabCheckout')->assertHasErrors('tab_payment')
        ->call('switchTabCheckoutToTable')->assertHasErrors('tab_payment');
    Http::assertSentCount(1);
    $event = pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $first->terminal_charge_id, 'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800, 'formaPagamento' => $providerMethod,
    ], 'unified-first-part');
    ProcessCardTerminalEvent::dispatchSync($event->id);
    ProcessCardTerminalEvent::dispatchSync($event->id);
    $component->call('pollTabPayment')->assertSet('step', 'payment')->assertSet('tabItemSelections', fn ($items) => collect($items)->every(fn ($item) => ! $item['selected']));
    expect($ctx['order']->fresh()->is_open_tab)->toBeTrue()->and($ctx['order']->fresh()->tabBalance())->toBe(8.0);

    $restored = Livewire::test(TabTerminal::class)->call('proceedToCloseTab', $ctx['order']->id)
        ->set('tabPaymentMode', 'items')->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->set('tabPaymentMethod', 'pix')->set('pixChannel', 'integrated')
        ->call('confirmTabCheckout', true)->assertHasNoErrors();
    $second = Payment::where('origin', 'pdv_tab')->latest('id')->firstOrFail();
    expect($second->id)->not->toBe($first->id)->and($second->amount)->toEqual(8);
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $second->terminal_charge_id, 'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800, 'formaPagamento' => 'pix',
    ], 'unified-second-part')->id);
    $restored->call('pollTabPayment')->assertSet('step', 'catalog');
    expect($ctx['order']->fresh()->is_open_tab)->toBeFalse()
        ->and(Payment::where('status', 'paid')->sum('amount'))->toEqual(16)
        ->and(Payment::count())->toBe(2);
    Http::assertSentCount(2);
})->with([['pix', 'credit', 'pix'], ['credit_card', 'credit', 'credito'], ['credit_card', 'debit', 'debito']]);

test('comanda que a cozinha marcou como pronta continua recebendo e fecha', function (string $status) {
    $ctx = itemReceiptContext(quantity: 2);
    $ctx['order']->forceFill(['status' => $status])->save();

    $ctx['component']->call('proceedToCloseTab', $ctx['order']->id)
        ->set('tabPaymentMode', 'items')->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->call('confirmTabCheckout')->assertHasNoErrors()
        ->set('tabItemSelections', itemReceiptSelection($ctx['item']->id))
        ->call('confirmTabCheckout', true)->assertHasNoErrors()->assertSet('step', 'catalog');

    $order = $ctx['order']->fresh();
    expect($order->is_open_tab)->toBeFalse()
        ->and($order->status)->toBe('paid')
        ->and(Payment::where('order_id', $order->id)->count())->toBe(2);
})->with(['preparing', 'ready', 'delivered']);

test('comanda vazia marcada como pronta conclui sem pagamento', function () {
    $ctx = itemReceiptContext(quantity: 1);
    $ctx['component']->call('removeTabItem', $ctx['item']->id)->assertHasNoErrors();
    $ctx['order']->forceFill(['status' => 'ready'])->save();

    $ctx['component']->call('proceedToCloseTab', $ctx['order']->id)
        ->assertSee('Concluir comanda')
        ->call('reviewTabPaymentClose')->assertHasNoErrors()->assertSet('step', 'catalog');

    expect($ctx['order']->fresh()->is_open_tab)->toBeFalse()
        ->and($ctx['order']->fresh()->status)->toBe('paid')
        ->and(Payment::count())->toBe(0);
});

test('comanda cancelada nao recebe pagamento mesmo marcada como aberta', function () {
    $ctx = itemReceiptContext(quantity: 1);
    $ctx['order']->forceFill(['status' => 'cancelled'])->save();

    $ctx['component']->call('proceedToCloseTab', $ctx['order']->id)
        ->call('reviewTabPaymentClose');

    expect($ctx['order']->fresh()->is_open_tab)->toBeTrue()
        ->and(Payment::count())->toBe(0);
});

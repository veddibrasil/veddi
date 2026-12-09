<?php

use App\Events\NewOrderPlaced;
use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\Kiosk;
use App\Models\Payment;
use App\Services\Kiosk\KioskOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** PDV com caixa aberto (pdvContext) + um pedido do totem "pagar no caixa" aguardando. */
function kioskCounterContext(int $qty = 2): array
{
    $ctx = pdvContext();
    $ctx['company']->forceFill(['kiosk_module_enabled' => true])->save();
    $ctx['product']->forceFill(['available_in_totem' => true])->save();

    $kiosk = Kiosk::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Totem balcão',
    ])->fresh();

    $result = app(KioskOrderService::class)->place(
        $kiosk,
        ['k' => ['product_id' => $ctx['product']->id, 'qty' => $qty]],
        'counter',
        consumption: 'here',
        buyer: ['name' => 'Maria'],
    );

    return $ctx + ['kiosk' => $kiosk, 'order' => $result['order']];
}

test('comandas: pedido do totem aguardando aparece com a senha, junto das comandas', function () {
    $ctx = kioskCounterContext();
    $this->actingAs($ctx['admin']);

    Livewire::test(TabTerminal::class)
        ->assertSee('Totem — aguardando pagamento no caixa')
        ->assertSee('001')
        ->assertSee('R$ 16,00');
});

test('comandas: receber o pedido do totem em dinheiro paga, entra no caixa e libera a cozinha uma vez só', function () {
    Event::fake([NewOrderPlaced::class]);
    $ctx = kioskCounterContext();
    $order = $ctx['order'];
    $this->actingAs($ctx['admin']);

    Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $order->id)
        ->assertSet('step', 'payment')
        ->assertSee('Receber pedido do totem')
        ->assertDontSee('Consumo de funcionário')
        ->set('paymentMethod', 'cash')
        ->set('cashReceivedInput', '20.00')
        ->call('confirmCloseTab')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    $order->refresh();
    $cashSession = \App\Models\PdvCashSession::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->first();

    expect($order->status)->toBe('paid')
        ->and($order->payment_method)->toBe('cash')
        ->and((float) $order->total)->toBe(16.0)
        ->and((float) $order->cash_change)->toBe(4.0)
        ->and($order->pdv_cash_session_id)->toBe($cashSession->id)
        ->and($order->kiosk_released_at)->not->toBeNull()
        ->and(Payment::where('order_id', $order->id)->where('status', 'paid')->count())->toBe(1);

    Event::assertDispatchedTimes(NewOrderPlaced::class, 1);

    // Some da fila depois de recebido.
    Livewire::test(TabTerminal::class)->assertDontSee('Totem — aguardando pagamento no caixa');
});

test('comandas: pedido do totem não tem desconto manual e mantém o total do servidor', function () {
    $ctx = kioskCounterContext();
    $ctx['company']->forceFill(['pdv_manual_discount_enabled' => true])->save();
    $this->actingAs($ctx['admin']);

    Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $ctx['order']->id)
        ->assertDontSee('Desconto manual (opcional)')
        // Estado adulterado no cliente: o servidor zera o desconto do totem.
        ->set('manualDiscountInput', '5')
        ->set('paymentMethod', 'pix')
        ->call('confirmCloseTab')
        ->assertHasNoErrors();

    $order = $ctx['order']->fresh();
    expect((float) $order->total)->toBe(16.0)
        ->and((float) $order->manual_discount)->toBe(0.0)
        ->and($order->payment_method)->toBe('pix')
        ->and($order->status)->toBe('paid');
});

test('comandas: pedido do totem já recebido em outra tela não é cobrado de novo', function () {
    $ctx = kioskCounterContext();
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $ctx['order']->id)
        ->set('paymentMethod', 'cash');

    // Outro caixa recebe antes (ex.: Pedidos › Confirmar pagamento).
    app(\App\Services\Payment\PaymentOrchestrator::class)->confirmDeliveryPayment($ctx['order']->fresh(), 'cash');

    $component->call('confirmCloseTab')->assertHasErrors('order');

    expect(Payment::where('order_id', $ctx['order']->id)->count())->toBe(1);
});

test('comandas: garçom não vê nem recebe pedido do totem', function () {
    $ctx = kioskCounterContext();
    $waiter = makeWaiter($ctx['company'], $ctx['branch']);
    $this->actingAs($waiter);

    Livewire::test(TabTerminal::class)
        ->assertDontSee('Totem — aguardando pagamento no caixa')
        ->assertDontSee('001');
});

test('comandas: pedido do totem de outra filial/empresa não é recebido', function () {
    $ctx = kioskCounterContext();
    $other = kioskCounterContext();
    app()->instance('current.company', $ctx['company']);
    $this->actingAs($ctx['admin']);

    Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $other['order']->id)
        ->assertHasErrors('order')
        ->assertSet('step', 'catalog');
});

test('pedidos (kanban): pedido do totem não é recebido sem forma de pagamento nem liberação da cozinha', function () {
    $ctx = kioskCounterContext();
    $this->actingAs($ctx['admin']);

    Livewire::test(\App\Livewire\Admin\Orders\Index::class)
        ->call('confirmPayment', $ctx['order']->id);

    expect(Payment::where('order_id', $ctx['order']->id)->exists())->toBeFalse();
});

test('comandas: caixa fechado em outra aba impede receber o pedido do totem', function () {
    $ctx = kioskCounterContext();
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $ctx['order']->id)
        ->set('paymentMethod', 'cash');

    \App\Models\PdvCashSession::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->update(['closed_at' => now()]);

    $component->call('confirmCloseTab')->assertHasErrors('order');

    expect(Payment::where('order_id', $ctx['order']->id)->exists())->toBeFalse()
        ->and($ctx['order']->fresh()->status)->toBe('awaiting_payment');
});

test('comandas: receber o totem mantém o CPF que o cliente informou no pedido', function () {
    $ctx = kioskCounterContext();
    $ctx['order']->forceFill(['fiscal_recipient' => ['document' => '52998224725']])->save();
    $this->actingAs($ctx['admin']);

    Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $ctx['order']->id)
        ->set('paymentMethod', 'pix')
        ->call('confirmCloseTab')
        ->assertHasNoErrors();

    expect($ctx['order']->fresh()->fiscal_recipient['document'])->toBe('52998224725');
});

test('pedidos (kanban): totem a receber não avança de status sem ser recebido', function () {
    $ctx = kioskCounterContext();
    $this->actingAs($ctx['admin']);

    Livewire::test(\App\Livewire\Admin\Orders\Index::class)
        ->call('updateOrderStatus', $ctx['order']->id, 'preparing')
        ->assertHasErrors('orderAcceptance');

    expect($ctx['order']->fresh()->status)->toBe('awaiting_payment');
});

test('comandas: totem usa as formas de balcão, sem consumo de funcionário, e o card diz que foi recebido', function () {
    $ctx = kioskCounterContext();
    // Mesa/comanda só aceita Pix; balcão aceita dinheiro e Pix.
    $ctx['branch']->forceFill(['payment_methods' => ['pdv' => ['mesa' => ['pix'], 'balcao' => ['cash', 'pix', 'staff']]]])->save();
    $this->actingAs($ctx['admin']);

    Livewire::test(TabTerminal::class)
        ->call('proceedToCloseTab', $ctx['order']->id)
        ->assertSet('paymentMethod', 'cash')
        ->set('paymentMethod', 'cash')
        ->call('confirmCloseTab')
        ->assertHasNoErrors()
        ->assertSet('lastOrderWasKiosk', true)
        ->assertSee('Pedido do totem')
        ->assertSee('recebido');
});

test('seletor do PDV: avisa quantas senhas do totem esperam no caixa e some quando o pedido é recebido', function () {
    $ctx = kioskCounterContext();
    $this->actingAs($ctx['admin']);

    Livewire::test(\App\Livewire\Admin\Pdv\Selector::class)
        ->assertSee('1 senha do totem no caixa')
        ->assertSee('receber pedidos do totem');

    $ctx['order']->forceFill(['kiosk_released_at' => now(), 'status' => 'paid'])->save();

    Livewire::test(\App\Livewire\Admin\Pdv\Selector::class)->assertDontSee('senha do totem no caixa');
});

test('seletor do PDV: sem módulo Totem não mostra aviso nem conta pedidos', function () {
    $ctx = kioskCounterContext();
    $ctx['company']->forceFill(['kiosk_module_enabled' => false])->save();
    app()->instance('current.company', $ctx['company']->fresh());
    $this->actingAs($ctx['admin']);

    Livewire::test(\App\Livewire\Admin\Pdv\Selector::class)
        ->assertDontSee('senha do totem no caixa')
        ->assertDontSee('receber pedidos do totem');
});

test('menu lateral não tem mais o item "Totem — caixa"', function () {
    $ctx = kioskCounterContext();

    $this->actingAs($ctx['admin'])
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('>Pedidos<', false)
        ->assertDontSee('Totem — caixa');
});

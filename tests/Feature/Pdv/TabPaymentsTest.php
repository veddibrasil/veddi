<?php

use App\DTOs\CardPaymentDetails;
use App\Exceptions\PdvPaymentException;
use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\CardTerminalCustomer;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Models\PdvCashSession;
use App\Models\User;
use App\Services\Order\OrderCancellationPolicy;
use App\Services\Payment\Terminal\CardChargeReconciler;
use App\Services\Payment\Terminal\CardTerminalPaymentResolver;
use App\Services\Pdv\CashClosingReportService;
use App\Services\Pdv\TabPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function tabPaymentContext(float $total = 100): array
{
    $ctx = pdvContext();
    config()->set('pdv.tab_payments.enabled', true);

    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Mesa',
        'phone' => 'tab-payment-'.uniqid(),
    ]);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id,
        'customer_id' => $customer->id,
        'branch_id' => $ctx['branch']->id,
        'subtotal' => $total,
        'total' => $total,
        'fee' => 0,
        'net_value' => $total,
        'status' => 'pending',
        'payment_method' => 'split',
        'order_type' => 'pdv',
        'is_open_tab' => true,
        'table_label' => 'Mesa 1',
    ]);
    $session = PdvCashSession::withoutGlobalScopes()
        ->where('user_id', $ctx['admin']->id)->whereNull('closed_at')->firstOrFail();

    return [...$ctx, 'order' => $order, 'session' => $session];
}

test('recebe parte manual com caixa e operador sem fechar comanda', function () {
    $ctx = tabPaymentContext();

    $payment = app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 40, 50, null, $ctx['session'], $ctx['admin']
    );

    expect($payment->status)->toBe('paid')
        ->and($payment->pdv_cash_session_id)->toBe($ctx['session']->id)
        ->and($payment->received_by)->toBe($ctx['admin']->id)
        ->and($payment->origin)->toBe('pdv_tab')
        ->and($ctx['order']->fresh()->is_open_tab)->toBeTrue()
        ->and($ctx['order']->fresh()->tabPaidAmount())->toBe(40.0)
        ->and($ctx['order']->fresh()->tabBalance())->toBe(60.0);
});

test('modal de recebimento fecha sem cobrança pendente', function () {
    $ctx = pdvContext();
    config()->set('pdv.tab_payments.enabled', true);
    $table = openTable($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['admin']);
    $component = Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $ctx['product']->id);
    $order = Order::withoutGlobalScopes()->sole();

    $component->call('openTabPayment', $order->id)
        ->assertSet('showTabPaymentModal', true)
        ->call('closeTabPaymentModal')
        ->assertHasNoErrors()
        ->assertSet('showTabPaymentModal', false)
        ->assertSet('tabPaymentOrderId', null);
});

test('fechar comanda dividida cobra duas pessoas em sequência na maquininha', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    config()->set('pdv.tab_payments.enabled', true);
    $ctx = pdvIntegratedSetup();
    $table = openTable($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['admin']);
    $component = Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $ctx['product']->id)
        ->call('addProduct', $ctx['product']->id);
    $order = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->sole();

    $component->call('proceedToCloseTab', $order->id)
        ->set('isSplitPayment', true)
        ->set('tabPaymentMethod', 'pix')
        ->set('pixChannel', 'integrated')
        ->set('tabPaymentAmount', '8.00')
        ->assertSee('Uma pessoa por vez')
        ->call('confirmCloseTab')->assertHasNoErrors();
    $first = Payment::where('origin', 'pdv_tab')->sole();
    expect($first->amount)->toEqual(8)
        ->and($first->status)->toBe('pending')
        ->and($order->fresh()->is_open_tab)->toBeTrue();

    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $first->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'pix',
    ], 'evt_tab_split_first')->id);
    $component->call('pollTabPayment')->assertHasNoErrors();
    expect($component->get('tabPaymentAmount'))->toBe('8.00')
        ->and($order->fresh()->tabBalance())->toEqual(8);

    $component->set('tabPaymentMethod', 'credit_card')
        ->set('cardChannel', 'integrated')
        ->set('cardDetails.type', 'credit')
        ->call('confirmCloseTab')->assertHasNoErrors();
    $second = Payment::where('origin', 'pdv_tab')->latest('id')->firstOrFail();
    expect($second->id)->not->toBe($first->id)
        ->and($second->amount)->toEqual(8)
        ->and($second->status)->toBe('pending');
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.recusado', [
        'referencia' => $second->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'mensagem' => 'CARTAO RECUSADO',
    ], 'evt_tab_split_declined')->id);
    $component->call('pollTabPayment')->assertHasErrors('tab_payment')
        ->assertSee('Cobrança não concluída.')
        ->assertSee('não concluído');
    expect($order->fresh()->tabPaidAmount())->toEqual(8)
        ->and($component->get('tabPendingPaymentId'))->toBeNull();
    $component->call('confirmCloseTab')->assertHasNoErrors();
    $second = Payment::where('origin', 'pdv_tab')->latest('id')->firstOrFail();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $second->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'credito',
        'parcelas' => 1,
    ], 'evt_tab_split_second')->id);
    $component->call('pollTabPayment')->call('confirmCloseTab')->assertHasNoErrors();

    expect($order->fresh()->is_open_tab)->toBeFalse()
        ->and($order->fresh()->payment_method)->toBe('split')
        ->and($order->fresh()->tabPaidAmount())->toEqual(16)
        ->and(Payment::where('origin', 'pdv_tab')->where('order_id', $order->id)->where('status', 'paid')->count())->toBe(2)
        ->and(Payment::where('origin', 'pdv_tab')->where('order_id', $order->id)->where('status', 'failed')->count())->toBe(1);
});

test('recusa recebimento acima do disponível', function () {
    $ctx = tabPaymentContext();

    expect(fn () => app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'pix_manual', 100.01, null, null, $ctx['session'], $ctx['admin']
    ))->toThrow(PdvPaymentException::class, 'excede o saldo');

    expect(Payment::where('order_id', $ctx['order']->id)->count())->toBe(0);
});

test('desfaz manual somente pelo caixa que recebeu e mantém auditoria', function () {
    $ctx = tabPaymentContext();
    $service = app(TabPaymentService::class);
    $payment = $service->receiveManual($ctx['order'], 'pix_manual', 25, null, null, $ctx['session'], $ctx['admin']);

    $other = User::factory()->create();
    expect(fn () => $service->voidManual($payment, 'Erro', $other))
        ->toThrow(PdvPaymentException::class, 'Somente o caixa');

    $voided = $service->voidManual($payment, 'Cliente mudou a forma', $ctx['admin']);
    expect($voided->status)->toBe('cancelled')
        ->and($ctx['order']->fresh()->tabBalance())->toBe(100.0)
        ->and(\App\Models\PdvAuditLog::where('action', 'tab_payment_voided')->exists())->toBeTrue();
});

test('fecha saldo zero sem criar pagamento e fecha saldo restante com sessão atual', function () {
    $ctx = tabPaymentContext();
    $service = app(TabPaymentService::class);
    $service->receiveManual($ctx['order'], 'cash', 40, 40, null, $ctx['session'], $ctx['admin']);

    $closed = $service->close($ctx['order'], [[
        'method' => 'pix',
        'amount' => 60,
    ]], $ctx['session'], $ctx['admin']);

    expect($closed->is_open_tab)->toBeFalse()
        ->and($closed->status)->toBe('paid')
        ->and($closed->payments()->where('status', 'paid')->sum('amount'))->toEqual(100)
        ->and($closed->payments()->whereNull('pdv_cash_session_id')->exists())->toBeFalse();

    $zero = tabPaymentContext(30);
    $service->receiveManual($zero['order'], 'cash', 30, 30, null, $zero['session'], $zero['admin']);
    expect($service->close($zero['order'], [], $zero['session'], $zero['admin'])->is_open_tab)->toBeFalse()
        ->and($zero['order']->payments()->count())->toBe(1);
});

test('pagamento de comanda aberta entra no caixa que recebeu', function () {
    $ctx = tabPaymentContext();
    app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 35, 35, null, $ctx['session'], $ctx['admin']
    );

    $report = app(CashClosingReportService::class)->build($ctx['session']);
    expect($report['cash_sales'])->toBe(35.0)
        ->and($report['payments']['cash'])->toBe(35.0)
        ->and($report['orders_count'])->toBe(0);

    Payment::create([
        'order_id' => $ctx['order']->id, 'pdv_cash_session_id' => $ctx['session']->id,
        'payment_gateway' => 'connecttef', 'amount' => 10, 'status' => 'pending',
        'payment_token' => Str::random(20), 'terminal_charge_id' => (string) Str::uuid(),
        'terminal_status' => 'sent', 'origin' => 'pdv_tab',
    ]);
    expect(app(CashClosingReportService::class)->build($ctx['session'])['pending_terminal_count'])->toBe(1);
});

test('comanda com pagamento não pode ser cancelada nem usada como origem de união', function () {
    $ctx = tabPaymentContext();
    app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'card_machine', 20, null, new CardPaymentDetails('credit'), $ctx['session'], $ctx['admin']
    );

    expect(fn () => app(OrderCancellationPolicy::class)->authorizeAdminCancel($ctx['order']->fresh()))
        ->toThrow(RuntimeException::class, 'parte já paga');

    $target = $ctx['order']->replicate(['order_number']);
    $target->table_label = 'Mesa 2';
    $target->save();
    expect(fn () => app(\App\Services\Order\OrderService::class)->mergeOpenTabs($ctx['order']->fresh(), $target))
        ->toThrow(InvalidArgumentException::class, 'origem tem pagamento');
});

test('flag desligada mantém recebimento parcial indisponível', function () {
    $ctx = tabPaymentContext();
    config()->set('pdv.tab_payments.enabled', false);

    expect(fn () => app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 10, 10, null, $ctx['session'], $ctx['admin']
    ))->toThrow(PdvPaymentException::class, 'não está habilitado');
});

test('flag desligada ainda permite liquidar comanda que já tinha recebimento', function () {
    $ctx = tabPaymentContext();
    $service = app(TabPaymentService::class);
    $service->receiveManual($ctx['order'], 'cash', 40, 40, null, $ctx['session'], $ctx['admin']);
    config()->set('pdv.tab_payments.enabled', false);

    $closed = $service->close(
        $ctx['order'], [['method' => 'pix', 'amount' => 60]], $ctx['session'], $ctx['admin']
    );

    expect($closed->is_open_tab)->toBeFalse()
        ->and($closed->payments()->where('status', 'paid')->sum('amount'))->toEqual(100);
});

test('recusa sessão de outra empresa', function () {
    $ctx = tabPaymentContext();
    $other = tabPaymentContext();

    expect(fn () => app(TabPaymentService::class)->receiveManual(
        $ctx['order'], 'cash', 10, 10, null, $other['session'], $other['admin']
    ))->toThrow(PdvPaymentException::class, 'Abra o caixa desta filial');
});

test('aprovação integrada vira recebimento e mantém comanda aberta', function () {
    $ctx = tabPaymentContext();
    $customer = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'provider' => 'connecttef', 'document' => '12345678000199',
        'request_identifier' => 'tab-'.$ctx['company']->id, 'active' => true,
    ]);
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'card_terminal_customer_id' => $customer->id, 'name' => 'Caixa',
        'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'TAB-1',
        'identification_reference' => (string) Str::uuid(),
    ]);
    $payment = Payment::create([
        'order_id' => $ctx['order']->id, 'pdv_cash_session_id' => $ctx['session']->id, 'received_by' => $ctx['admin']->id,
        'payment_gateway' => 'connecttef', 'amount' => 40, 'status' => 'pending', 'payment_token' => Str::random(20),
        'integration_type' => 'integrated', 'payment_terminal_id' => $terminal->id, 'terminal_charge_id' => (string) Str::uuid(),
        'terminal_status' => 'sent', 'terminal_requested_at' => now(), 'card_type' => 'credit', 'installments' => 1, 'origin' => 'pdv_tab',
    ]);

    app(CardTerminalPaymentResolver::class)->approved([
        'referencia' => $payment->terminal_charge_id, 'documentoCliente' => '12345678000199',
        'valorCentavos' => 4000, 'formaPagamento' => 'credito', 'parcelas' => 1,
    ]);

    expect($payment->fresh()->status)->toBe('paid')
        ->and($payment->fresh()->terminal_status)->toBe('approved')
        ->and($ctx['order']->fresh()->is_open_tab)->toBeTrue()
        ->and($ctx['order']->fresh()->tabBalance())->toBe(60.0);
});

test('divergência integrada fica em conciliação e bloqueia fechamento', function () {
    $ctx = tabPaymentContext();
    $customer = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'provider' => 'connecttef', 'document' => '12345678000199',
        'request_identifier' => 'tab-'.$ctx['company']->id, 'active' => true,
    ]);
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'card_terminal_customer_id' => $customer->id, 'name' => 'Caixa',
        'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'TAB-2',
        'identification_reference' => (string) Str::uuid(),
    ]);
    $payment = Payment::create([
        'order_id' => $ctx['order']->id, 'payment_gateway' => 'connecttef', 'amount' => 40, 'status' => 'pending',
        'payment_token' => Str::random(20), 'integration_type' => 'integrated', 'payment_terminal_id' => $terminal->id,
        'terminal_charge_id' => (string) Str::uuid(), 'terminal_status' => 'sent', 'terminal_requested_at' => now(),
        'card_type' => 'credit', 'installments' => 1, 'origin' => 'pdv_tab',
    ]);

    app(CardTerminalPaymentResolver::class)->approved([
        'referencia' => $payment->terminal_charge_id, 'documentoCliente' => '12345678000199',
        'valorCentavos' => 4500, 'formaPagamento' => 'credito', 'parcelas' => 1,
    ]);

    expect($payment->fresh()->terminal_status)->toBe(Payment::TERMINAL_AMOUNT_MISMATCH)
        ->and(fn () => app(TabPaymentService::class)->close(
            $ctx['order'], [['method' => 'cash', 'amount' => 55]], $ctx['session'], $ctx['admin']
        ))->toThrow(PdvPaymentException::class, 'aguardando conciliação');
});

test('gerente resolve divergência sem encerrar ou cancelar a comanda', function () {
    $ctx = tabPaymentContext();
    $payment = Payment::create([
        'order_id' => $ctx['order']->id, 'payment_gateway' => 'connecttef', 'amount' => 45,
        'status' => 'paid', 'payment_token' => Str::random(20), 'terminal_charge_id' => (string) Str::uuid(),
        'terminal_status' => Payment::TERMINAL_AMOUNT_MISMATCH, 'paid_at' => now(), 'origin' => 'pdv_tab',
    ]);

    app(CardChargeReconciler::class)->releaseHeld($payment, $ctx['admin']->id);
    expect($payment->fresh()->terminal_status)->toBe('reviewed')
        ->and($ctx['order']->fresh()->is_open_tab)->toBeTrue()
        ->and($ctx['order']->fresh()->status)->toBe('pending');

    $other = Payment::create([
        'order_id' => $ctx['order']->id, 'payment_gateway' => 'connecttef', 'amount' => 20,
        'status' => 'paid', 'payment_token' => Str::random(20), 'terminal_charge_id' => (string) Str::uuid(),
        'terminal_status' => Payment::TERMINAL_AMOUNT_MISMATCH, 'paid_at' => now(), 'origin' => 'pdv_tab',
    ]);
    app(CardChargeReconciler::class)->cancelHeld($other, $ctx['admin']->id);

    expect($other->fresh()->status)->toBe('refunded')
        ->and($ctx['order']->fresh()->is_open_tab)->toBeTrue()
        ->and($ctx['order']->fresh()->status)->toBe('pending');
});

test('estorno de recebimento integrado devolve saldo sem encerrar comanda', function () {
    $ctx = tabPaymentContext();
    $payment = Payment::create([
        'order_id' => $ctx['order']->id, 'payment_gateway' => 'connecttef', 'amount' => 40,
        'status' => 'paid', 'payment_token' => Str::random(20), 'terminal_charge_id' => (string) Str::uuid(),
        'terminal_status' => 'approved', 'paid_at' => now(), 'origin' => 'pdv_tab',
    ]);

    app(\App\Contracts\RefundServiceInterface::class)
        ->recordOfflineRefund($ctx['order'], $payment, 'admin', $ctx['admin']->id, 'customer_request');

    expect($payment->fresh()->status)->toBe('refunded')
        ->and($ctx['order']->fresh()->is_open_tab)->toBeTrue()
        ->and($ctx['order']->fresh()->status)->toBe('pending')
        ->and($ctx['order']->fresh()->tabBalance())->toBe(100.0);
});

test('fechamento integrado aguarda aprovação e fecha automaticamente', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    config()->set('pdv.tab_payments.enabled', true);
    $ctx = pdvIntegratedSetup();
    $table = openTable($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $ctx['product']->id);
    $order = Order::withoutGlobalScopes()->firstOrFail();

    $component->call('proceedToCloseTab', $order->id)
        ->set('paymentMethod', 'credit_card')
        ->set('cardChannel', 'integrated')
        ->set('cardDetails.type', 'credit')
        ->call('confirmCloseTab')
        ->assertHasNoErrors()
        ->assertSet('tabCloseAfterTerminal', true)
        ->assertSet('showTabPaymentModal', true);

    $payment = Payment::where('order_id', $order->id)->sole();
    expect($order->fresh()->is_open_tab)->toBeTrue()
        ->and($payment->origin)->toBe('pdv_tab')
        ->and($payment->status)->toBe('pending');

    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'credito',
        'parcelas' => 1,
    ], 'evt_tab_close')->id);

    expect($payment->fresh()->status)->toBe('paid')
        ->and($payment->fresh()->terminal_status)->toBe('approved');

    $component->call('pollTabPayment')->assertHasNoErrors()->assertSet('tabCloseAfterTerminal', false);

    expect($order->fresh()->is_open_tab)->toBeFalse()
        ->and($order->fresh()->status)->toBe('paid');
    $component->assertSet('step', 'catalog')->assertSet('showTabPaymentModal', false);
});

test('mesa inteira distribui cobrança somente sobre saldos das comandas', function () {
    $ctx = pdvContext();
    config()->set('pdv.tab_payments.enabled', true);
    $table = openTable($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['admin']);

    Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $ctx['product']->id);
    $component = Livewire::test(TabTerminal::class)
        ->call('deselectOpenTab')
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $ctx['product']->id);

    $orders = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->orderBy('id')->get();
    $session = PdvCashSession::withoutGlobalScopes()->where('user_id', $ctx['admin']->id)->whereNull('closed_at')->firstOrFail();
    app(TabPaymentService::class)->receiveManual($orders[0], 'cash', 3, 3, null, $session, $ctx['admin']);

    $component->call('proceedToCloseTableTabs', $table->id)
        ->assertSet('tablePaymentAmount', '13.00')
        ->assertSet('splitPayments', [])
        ->set('tablePaymentMethod', 'cash')
        ->call('receiveCombinedTablePayment')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    expect($orders[0]->fresh()->payments()->where('status', 'paid')->sum('amount'))->toEqual(8)
        ->and($orders[1]->fresh()->payments()->where('status', 'paid')->sum('amount'))->toEqual(8)
        ->and(Order::withoutGlobalScopes()->whereIn('id', $orders->pluck('id'))->where('is_open_tab', true)->exists())->toBeFalse();
});

test('três comandas fecham juntas com uma quitada e duas com saldo', function () {
    $ctx = pdvContext();
    config()->set('pdv.tab_payments.enabled', true);
    $table = openTable($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(TabTerminal::class);
    for ($index = 0; $index < 3; $index++) {
        $component->set('selectedTableId', $table->id)
            ->set('openingNewTabForTable', $index > 0)
            ->call('addProduct', $ctx['product']->id)
            ->assertHasNoErrors()
            ->call('deselectOpenTab');
    }

    $orders = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->orderBy('id')->get();
    expect($orders)->toHaveCount(3);
    $session = PdvCashSession::withoutGlobalScopes()->where('user_id', $ctx['admin']->id)->whereNull('closed_at')->firstOrFail();
    $service = app(TabPaymentService::class);
    $service->receiveManual($orders[0], 'cash', 8, 8, null, $session, $ctx['admin']);
    $service->receiveManual($orders[1], 'pix_manual', 3, null, null, $session, $ctx['admin']);

    expect($orders->map(fn ($order) => $order->fresh()->tabBalance())->all())->toBe([0.0, 5.0, 8.0]);

    $component->call('proceedToCloseTableTabs', $table->id)
        ->assertSet('tablePaymentAmount', '13.00')
        ->assertSet('splitPayments', [])
        ->set('tablePaymentMethod', 'cash')
        ->call('receiveCombinedTablePayment')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    foreach ($orders as $order) {
        expect($order->fresh()->is_open_tab)->toBeFalse()
            ->and($order->fresh()->status)->toBe('paid')
            ->and((float) $order->payments()->where('status', 'paid')->sum('amount'))->toBe(8.0);
    }
    expect($orders[0]->payments()->count())->toBe(1)
        ->and($orders[1]->payments()->count())->toBe(2)
        ->and($orders[2]->payments()->count())->toBe(1);
});

test('mesa com três comandas exige recebimento por comanda para usar maquininha', function () {
    config()->set('pdv.tab_payments.enabled', true);
    $ctx = pdvIntegratedSetup();
    $table = openTable($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(TabTerminal::class);
    for ($index = 0; $index < 3; $index++) {
        $component->set('selectedTableId', $table->id)
            ->set('openingNewTabForTable', $index > 0)
            ->call('addProduct', $ctx['product']->id)
            ->call('deselectOpenTab');
    }

    $orders = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->get();
    $component->call('proceedToCloseTableTabs', $table->id)
        ->assertSet('cardChannel', 'manual')
        ->assertSet('pixChannel', 'manual')
        ->set('isSplitPayment', false)
        ->set('paymentMethod', 'pix')
        ->set('pixChannel', 'integrated')
        ->call('confirmCloseTableTabs')
        ->assertHasErrors(['order']);

    expect($orders->every(fn ($order) => $order->fresh()->is_open_tab))->toBeTrue()
        ->and(Payment::whereIn('order_id', $orders->pluck('id'))->exists())->toBeFalse();

    $component->set('pixChannel', 'manual')
        ->call('confirmCloseTableTabs')
        ->assertHasNoErrors();

    expect($orders->every(fn ($order) => ! $order->fresh()->is_open_tab))->toBeTrue()
        ->and(Payment::whereIn('order_id', $orders->pluck('id'))->where('status', 'paid')->count())->toBe(3);
});

test('três comandas da mesma mesa fecham em cobranças integradas separadas', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    config()->set('pdv.tab_payments.enabled', true);
    $ctx = pdvIntegratedSetup();
    $table = openTable($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(TabTerminal::class);
    for ($index = 0; $index < 3; $index++) {
        $component->set('selectedTableId', $table->id)
            ->set('openingNewTabForTable', $index > 0)
            ->call('addProduct', $ctx['product']->id)
            ->call('deselectOpenTab');
    }

    $orders = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->orderBy('id')->get();
    foreach ($orders as $index => $order) {
        $component->call('proceedToCloseTab', $order->id)
            ->set('paymentMethod', 'credit_card')
            ->set('cardChannel', 'integrated')
            ->set('cardDetails.type', 'credit')
            ->call('confirmCloseTab')
            ->assertHasNoErrors();

        $payment = Payment::where('order_id', $order->id)->sole();
        expect($payment->status)->toBe('pending')
            ->and($order->fresh()->is_open_tab)->toBeTrue();

        ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
            'referencia' => $payment->terminal_charge_id,
            'documentoCliente' => PDV_CT_DOC,
            'valorCentavos' => 800,
            'formaPagamento' => 'credito',
            'parcelas' => 1,
        ], 'evt_three_tabs_'.$index)->id);

        $component->call('pollTabPayment')->assertHasNoErrors();
        expect($order->fresh()->is_open_tab)->toBeFalse()
            ->and($payment->fresh()->status)->toBe('paid');
    }

    expect($orders->pluck('id')->unique())->toHaveCount(3)
        ->and(Payment::whereIn('order_id', $orders->pluck('id'))->distinct()->count('terminal_charge_id'))->toBe(3);
});

test('mesa com duas comandas fecha sem split quando só uma tem saldo', function () {
    $ctx = pdvContext();
    config()->set('pdv.tab_payments.enabled', true);
    $table = openTable($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(TabTerminal::class);
    for ($index = 0; $index < 2; $index++) {
        $component->set('selectedTableId', $table->id)
            ->set('openingNewTabForTable', $index > 0)
            ->call('addProduct', $ctx['product']->id)
            ->assertHasNoErrors()
            ->call('deselectOpenTab');
    }

    $orders = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->orderBy('id')->get();
    expect($orders)->toHaveCount(2);
    $session = PdvCashSession::withoutGlobalScopes()->where('user_id', $ctx['admin']->id)->whereNull('closed_at')->firstOrFail();
    app(TabPaymentService::class)->receiveManual($orders[0], 'cash', 8, 8, null, $session, $ctx['admin']);

    $component->call('proceedToCloseTableTabs', $table->id)
        ->assertSet('isSplitPayment', false)
        ->assertSet('cartTotalAfterDiscount', 8.0)
        ->call('confirmCloseTableTabs')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    expect($orders[0]->fresh()->is_open_tab)->toBeFalse()
        ->and($orders[1]->fresh()->is_open_tab)->toBeFalse()
        ->and($orders[0]->payments()->count())->toBe(1)
        ->and($orders[1]->payments()->where('status', 'paid')->sum('amount'))->toEqual(8);
});
